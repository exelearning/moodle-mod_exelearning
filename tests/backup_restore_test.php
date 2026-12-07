<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_exelearning;

use advanced_testcase;
use backup;
use backup_controller;
use restore_controller;
use restore_dbops;

defined('MOODLE_INTERNAL') || die();

global $CFG;
// Loaded for the EXELEARNING_COMPLETIONSTATUS_* constants used in the completion
// round-trip test.
require_once($CFG->dirroot . '/mod/exelearning/lib.php');

/**
 * Backup and restore roundtrip test for mod_exelearning.
 *
 * Verifies that a duplicated/restored activity keeps its instance config, the
 * registered grade items (by stable objectid) and — with user data — the students'
 * attempts.
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_exelearning_activity_task
 * @covers     \restore_exelearning_activity_task
 */
final class backup_restore_test extends advanced_testcase {
    /** @var string Id of the last backup made, which names its directory under tempdir. */
    private string $backupid = '';

    /**
     * Backs up a course and restores it into a fresh course.
     *
     * @param \stdClass $srccourse
     * @param bool $users Whether user data is included.
     * @return int The new course id.
     */
    protected function backup_and_restore(\stdClass $srccourse, bool $users = true): int {
        global $USER, $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $CFG->backup_file_logger_level = backup::LOG_NONE;

        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $srccourse->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($users);
        $backupid = $bc->get_backupid();
        $this->backupid = $backupid;
        $bc->execute_plan();
        $bc->destroy();

        $newcourseid = restore_dbops::create_new_course(
            $srccourse->fullname,
            $srccourse->shortname . '_restored',
            $srccourse->category
        );
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value($users);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return $newcourseid;
    }

    public function test_backup_restore_preserves_gradeitems_and_attempts(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()
            ->get_plugin_generator('mod_exelearning')
            ->create_instance(['course' => $course->id]);

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        // Source state: two registered grade items and a student attempt.
        $srcitems = $DB->get_records('exelearning_grade_item', ['exelearningid' => $instance->id, 'deleted' => 0]);
        $this->assertCount(2, $srcitems);
        $srcobjectids = array_values(array_map(fn($r) => $r->objectid, $srcitems));
        sort($srcobjectids);

        \mod_exelearning\local\attempts::record_item($instance->id, $student->id, 1, 0, 70.0, 100.0, 'completed', 'sx');
        \mod_exelearning\local\attempts::record_item($instance->id, $student->id, 1, 1, 80.0, 100.0, 'completed', 'sx');

        // Stamp a known contenthash on a source grade item: it backs the
        // stale-grades warning (DEC-12-01) and must round-trip through backup.
        $DB->set_field(
            'exelearning_grade_item',
            'contenthash',
            sha1('plan003-fixture'),
            ['exelearningid' => $instance->id, 'itemnumber' => 1]
        );

        // Roundtrip.
        $newcourseid = $this->backup_and_restore($course);

        // The restored course has exactly one exelearning instance.
        $restored = $DB->get_records('exelearning', ['course' => $newcourseid]);
        $this->assertCount(1, $restored);
        $restoredinstance = reset($restored);
        $this->assertNotSame((int) $instance->id, (int) $restoredinstance->id);

        // Its grade items survived with the same stable objectids.
        $restoreditems = $DB->get_records('exelearning_grade_item', [
            'exelearningid' => $restoredinstance->id, 'deleted' => 0,
        ]);
        $this->assertCount(2, $restoreditems);
        $restoredobjectids = array_values(array_map(fn($r) => $r->objectid, $restoreditems));
        sort($restoredobjectids);
        $this->assertSame($srcobjectids, $restoredobjectids);

        // The stamped contenthash round-tripped: the stale-grades warning
        // metadata (DEC-12-01) survives backup/restore instead of going NULL.
        $restoredrow = $DB->get_record('exelearning_grade_item', [
            'exelearningid' => $restoredinstance->id, 'itemnumber' => 1,
        ], '*', MUST_EXIST);
        $this->assertSame(sha1('plan003-fixture'), $restoredrow->contenthash);

        // The student's attempts came across with user data.
        $attempts = $DB->get_records('exelearning_attempt', [
            'exelearningid' => $restoredinstance->id, 'userid' => $student->id,
        ]);
        $this->assertCount(2, $attempts);
    }

    /**
     * A backup with user data carries where each learner left off (DEC-193-01): after the
     * restore the learner reopens the same package page and continues the same attempt.
     * Without user data nothing of it is restored.
     */
    public function test_backup_restore_keeps_where_learners_left_off(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_exelearning')->create_instance([
            'course' => $course->id,
            'packagefilepath' => 'research/fixtures/elpx/multipage-gradable.elpx',
        ]);
        $instance = $DB->get_record('exelearning', ['id' => $instance->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('exelearning', $instance->id, $course->id, false, MUST_EXIST);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $suspend = 'exe12/1|idevice-tf-0001;7;1;1;80;50;0;100';
        \mod_exelearning\local\track::ingest($instance, $course, $cm, (int) $student->id, [
            'session' => 'visit1',
            'cmi' => [
                'cmi.core.score.raw' => '80',
                'cmi.core.score.max' => '100',
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.suspend_data' => $suspend,
            ],
        ], false);
        \mod_exelearning\local\resume::save_location(
            $instance,
            \context_module::instance($cm->id),
            (int) $student->id,
            'html/page-2.html'
        );

        $newcourseid = $this->backup_and_restore($course);

        $restored = $DB->get_record('exelearning', ['course' => $newcourseid], '*', MUST_EXIST);
        $restoredcm = get_coursemodule_from_instance('exelearning', $restored->id, $newcourseid, false, MUST_EXIST);
        $this->assertSame('html/page-2.html', \mod_exelearning\local\resume::location(
            $restored,
            \context_module::instance($restoredcm->id),
            (int) $student->id
        ));
        $open = \mod_exelearning\local\resume::open_attempt($restored, (int) $student->id);
        $this->assertNotNull($open);
        $this->assertSame('visit1', $open->sessiontoken);
        $this->assertSame($suspend, $open->cmi['cmi.suspend_data']);
        $this->assertEquals(80, $open->itemscores['idevice-tf-0001']['scorepct']);
    }

    /**
     * Where a learner left off is theirs. A backup without user data leaves it out, as
     * it leaves out their attempts.
     */
    public function test_backup_without_user_data_leaves_out_where_learners_left_off(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_exelearning')->create_instance([
            'course' => $course->id,
            'packagefilepath' => 'research/fixtures/elpx/multipage-gradable.elpx',
        ]);
        $instance = $DB->get_record('exelearning', ['id' => $instance->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('exelearning', $instance->id, $course->id, false, MUST_EXIST);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        \mod_exelearning\local\track::ingest($instance, $course, $cm, (int) $student->id, [
            'session' => 'visit1',
            'cmi' => [
                'cmi.core.score.raw' => '80',
                'cmi.core.score.max' => '100',
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.suspend_data' => 'exe12/1|idevice-tf-0001;7;1;1;80;50;0;100',
            ],
        ], false);
        \mod_exelearning\local\resume::save_location(
            $instance,
            \context_module::instance($cm->id),
            (int) $student->id,
            'html/page-2.html'
        );
        $this->assertSame(1, $DB->count_records('exelearning_resume', ['exelearningid' => $instance->id]));

        // Keep the backup's files after the restore, to read what it carried.
        $CFG->keeptempdirectoriesonbackup = true;
        $newcourseid = $this->backup_and_restore($course, false);

        // The backup itself carries nothing of the learner, whatever a restore would do with it.
        $xml = file_get_contents(
            make_backup_temp_directory($this->backupid) . "/activities/exelearning_{$cm->id}/exelearning.xml"
        );
        $this->assertStringContainsString('<resumes>', $xml);
        $this->assertStringNotContainsString('html/page-2.html', $xml);
        $this->assertStringNotContainsString('idevice-tf-0001;7', $xml);
        $restored = $DB->get_record('exelearning', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertSame(0, $DB->count_records('exelearning_resume', ['exelearningid' => $restored->id]));
        $this->assertSame(0, $DB->count_records('exelearning_attempt', ['exelearningid' => $restored->id]));
    }

    /**
     * A completion-only attempt (gradable=0, DEC-124-03) must stay completion-only
     * across a backup/restore.
     *
     * Exactly the defect the test below records for gradeenabled, one column later: a
     * field that carries meaning was missing from the backup element list, so the
     * restored row fell back to the install.xml default — here gradable=1. That silently
     * converts work done while the activity was NOT an assessment into gradable history,
     * which the next switch-on would publish as a mark. A backup/restore must not be able
     * to change the academic meaning of a learner's history.
     */
    public function test_backup_restore_preserves_gradable_off(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()
            ->get_plugin_generator('mod_exelearning')
            ->create_instance(['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        // One gradable attempt and one completion-only attempt, so the test proves the
        // value round-trips rather than that everything ends up with the same constant.
        \mod_exelearning\local\attempts::record_item(
            $instance->id,
            $student->id,
            1,
            0,
            70.0,
            100.0,
            'completed',
            'sgraded',
            true
        );
        \mod_exelearning\local\attempts::record_item(
            $instance->id,
            $student->id,
            2,
            0,
            95.0,
            100.0,
            'completed',
            'sungraded',
            false
        );

        $newcourseid = $this->backup_and_restore($course);

        $restored = $DB->get_records('exelearning', ['course' => $newcourseid]);
        $this->assertCount(1, $restored);
        $restoredinstance = reset($restored);

        $rows = $DB->get_records('exelearning_attempt', [
            'exelearningid' => $restoredinstance->id,
            'userid'        => $student->id,
        ], 'attempt ASC');
        $this->assertCount(2, $rows);
        $byattempt = [];
        foreach ($rows as $row) {
            $byattempt[(int) $row->attempt] = (int) $row->gradable;
        }
        $this->assertSame(1, $byattempt[1], 'The gradable attempt must stay gradable');
        $this->assertSame(0, $byattempt[2], 'The completion-only attempt must stay completion-only');
    }

    /**
     * A deliberately ungraded activity (gradeenabled=0, DEC-13-07) must stay
     * ungraded after a backup/restore. The master grading switch and the grade
     * category were missing from the backup field list, so the restored copy fell
     * back to the install.xml default (gradeenabled=1) and re-created gradebook
     * columns on first view (B4, DEC-34-01).
     */
    public function test_backup_restore_preserves_gradeenabled_off(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()
            ->get_plugin_generator('mod_exelearning')
            ->create_instance(['course' => $course->id, 'gradeenabled' => 0]);

        // An ungraded activity registers no grade items.
        $this->assertSame(0, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        ));

        $newcourseid = $this->backup_and_restore($course);

        $restored = $DB->get_record('exelearning', ['course' => $newcourseid], '*', MUST_EXIST);
        // The switch survives: the copy stays ungraded instead of silently
        // re-enabling grading from the install.xml default.
        $this->assertSame(0, (int) $restored->gradeenabled);
        $this->assertSame(0, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $restored->id, 'deleted' => 0]
        ));
    }

    /**
     * The custom completion rule config (completionstatusrequired, DEC-69-01) must
     * round-trip through backup/restore so the restored copy keeps the rule.
     */
    public function test_backup_restore_preserves_completionstatusrequired(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()
            ->get_plugin_generator('mod_exelearning')
            ->create_instance([
                'course' => $course->id,
                'completion' => COMPLETION_TRACKING_AUTOMATIC,
                'completionstatusrequired' => EXELEARNING_COMPLETIONSTATUS_PASSED,
            ]);

        $this->assertSame(
            EXELEARNING_COMPLETIONSTATUS_PASSED,
            (int) $DB->get_field('exelearning', 'completionstatusrequired', ['id' => $instance->id])
        );

        $newcourseid = $this->backup_and_restore($course);

        $restored = $DB->get_record('exelearning', ['course' => $newcourseid], '*', MUST_EXIST);
        // The rule's stored config came across instead of reverting to NULL.
        $this->assertSame(
            EXELEARNING_COMPLETIONSTATUS_PASSED,
            (int) $restored->completionstatusrequired
        );
    }
}
