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

namespace mod_exelearning\local\migration;

use advanced_testcase;
use mod_exelearning\fixtures\interrupting_lock_factory;
use mod_exelearning\local\attempts;
use mod_exelearning\local\migration\grade\attempt_history_migrator;
use mod_exelearning\local\migration\grade\overall_grade_migrator;
use mod_exelearning\local\migration\target\activity_builder;
use mod_exelearning\local\track;
use mod_exelearning\tests\helper_trait;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/exelearning/lib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Tests for the attempt history migrator (DEC-194-01).
 *
 * mod_exescorm is not installed in CI. As in the grade migrator's tests, an assign
 * activity stands in for the source, which the migrator addresses by frankenstyle: it
 * gets a tracking table shaped like mod_exescorm's (same columns as its install.xml),
 * the final grades mod_exescorm would have published and the settings that travel in
 * the source row. The gradebook is compared before and after, and again after a
 * recalculation from the migrated history.
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_exelearning\local\migration\grade\attempt_history_migrator
 * @covers     \mod_exelearning\local\track
 */
final class attempt_history_migrator_test extends advanced_testcase {
    use helper_trait;

    /** mod_exescorm's "Grading method" values (EXESCORM_GRADE* in its locallib.php). */
    private const GRADESCOES = 0;
    /** Highest score among the SCOs of the attempt, its default. */
    private const GRADEHIGHEST = 1;

    /** @var \stdClass The course the source activity is in. */
    private \stdClass $course;

    /** @var int Instance id of the stand-in source activity. */
    private int $sourceid;

    /**
     * Creates the stand-in source's tracking table.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $table = new \xmldb_table('assign_scoes_track');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('assignid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('scoid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('attempt', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('element', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('value', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $DB->get_manager()->create_temp_table($table);
    }

    /**
     * Drops the tracking table.
     */
    protected function tearDown(): void {
        global $DB;
        $DB->get_manager()->drop_table(new \xmldb_table('assign_scoes_track'));
        parent::tearDown();
    }

    /**
     * Creates the course and the source activity.
     *
     * @param float $grademax The source's maximum grade.
     * @return \stdClass A student enrolled in the course.
     */
    private function create_source(float $grademax = 100.0): \stdClass {
        $this->course = $this->getDataGenerator()->create_course();
        $this->sourceid = (int) $this->getDataGenerator()->create_module(
            'assign',
            ['course' => $this->course->id, 'grade' => $grademax]
        )->id;
        return $this->getDataGenerator()->create_and_enrol($this->course, 'student');
    }

    /**
     * Records one SCORM attempt as mod_exescorm stores it: one row per CMI element.
     *
     * @param int $userid The learner.
     * @param int $attempt Attempt number.
     * @param string|null $score cmi.core.score.raw, or null when the attempt reported none.
     * @param string|null $status cmi.core.lesson_status, or null when it reported none.
     * @param int $time When the attempt was last written.
     * @param int $scoid The SCO the elements belong to.
     */
    private function track(int $userid, int $attempt, ?string $score, ?string $status, int $time = 1000, int $scoid = 7): void {
        global $DB;
        $elements = ['x.start.time' => (string) ($time - 60), 'cmi.core.score.raw' => $score, 'cmi.core.lesson_status' => $status];
        foreach ($elements as $element => $value) {
            if ($value !== null) {
                $DB->insert_record('assign_scoes_track', (object) [
                    'userid' => $userid, 'assignid' => $this->sourceid, 'scoid' => $scoid, 'attempt' => $attempt,
                    'element' => $element, 'value' => $value, 'timemodified' => $time,
                ]);
            }
        }
    }

    /**
     * Publishes final grades in the source's grade item, as the source module does.
     *
     * @param float[] $grades Final grade by user id.
     */
    private function source_grades(array $grades): void {
        $rows = [];
        foreach ($grades as $userid => $grade) {
            $rows[$userid] = (object) ['userid' => $userid, 'rawgrade' => $grade];
        }
        grade_update('mod/assign', $this->course->id, 'mod', 'assign', $this->sourceid, 0, $rows);
    }

    /**
     * Migrates the source into a new activity: final grades, then history.
     *
     * @param array $settings Source settings: grademethod and whatgrade.
     * @param callable|null $before Called with the target once it has its grades and before its history.
     * @return array{0: \stdClass, 1: int} The target instance and the SCORM attempts migrated.
     */
    private function migrate(array $settings = [], ?callable $before = null): array {
        global $DB;
        $courseid = (int) $this->course->id;
        $source = $this->make_source_row($settings + [
            'course' => $courseid, 'instanceid' => $this->sourceid,
            'grademethod' => self::GRADEHIGHEST, 'whatgrade' => attempts::GRADE_HIGHEST,
        ]);
        $target = activity_builder::create_from_source($source, EXELEARNING_GRADEMODEL_OVERALL)->instance;
        overall_grade_migrator::migrate($courseid, 'mod_assign', $this->sourceid, $target);
        if ($before !== null) {
            $before($target);
        }
        $migrated = attempt_history_migrator::migrate($courseid, 'mod_assign', $source, $target);
        return [$DB->get_record('exelearning', ['id' => $target->id], '*', MUST_EXIST), $migrated];
    }

    /**
     * Reads a user's grade in the migrated activity.
     *
     * @param \stdClass $target The target instance.
     * @param int $userid The learner.
     * @return float|null
     */
    private function target_grade(\stdClass $target, int $userid): ?float {
        $grade = grade_get_grades($target->course, 'mod', 'exelearning', $target->id, [$userid])->items[0]->grades[$userid]->grade;
        return ($grade === null) ? null : (float) $grade;
    }

    /**
     * Every SCORM attempt that reported a score becomes an attempt of the new activity,
     * with its number, score, status and dates.
     */
    public function test_each_scored_attempt_becomes_an_attempt(): void {
        global $DB;
        $student = $this->create_source();
        $this->track((int) $student->id, 1, '40', 'failed', 1000);
        $this->track((int) $student->id, 2, '90', 'passed', 2000);
        $this->source_grades([$student->id => 90.0]);

        [$target, $migrated] = $this->migrate();

        $this->assertSame(2, $migrated);
        $rows = array_values($DB->get_records('exelearning_attempt', ['exelearningid' => $target->id], 'attempt'));
        $this->assertCount(2, $rows);
        $this->assertSame(
            [1, 0, (int) $student->id],
            [(int) $rows[0]->attempt, (int) $rows[0]->itemnumber, (int) $rows[0]->userid]
        );
        $this->assertEqualsWithDelta(40.0, (float) $rows[0]->rawscore, 0.001);
        $this->assertEqualsWithDelta(100.0, (float) $rows[0]->maxscore, 0.001);
        $this->assertEqualsWithDelta(0.4, (float) $rows[0]->scaledscore, 0.001);
        $this->assertSame('failed', $rows[0]->status);
        $this->assertSame(1, (int) $rows[0]->gradable);
        $this->assertSame([940, 1000], [(int) $rows[0]->timecreated, (int) $rows[0]->timemodified]);
        $this->assertSame([2, 'passed'], [(int) $rows[1]->attempt, $rows[1]->status]);
        $this->assertEqualsWithDelta(90.0, (float) $rows[1]->rawscore, 0.001);
        $this->assertSame(2, attempts::count_user_attempts((int) $target->id, (int) $student->id));
    }

    /**
     * The grading methods of the source: three scored attempts (40, 90 and 80) and the
     * final grade mod_exescorm publishes for each "Attempts grading" setting. Their
     * average is a whole number, which mod_exescorm publishes as it is.
     *
     * @return array[]
     */
    public static function grading_methods(): array {
        return [
            'highest attempt' => [attempts::GRADE_HIGHEST, 90.0],
            'average of attempts' => [attempts::GRADE_AVERAGE, 70.0],
            'first attempt' => [attempts::GRADE_FIRST, 40.0],
            'last attempt' => [attempts::GRADE_LAST, 80.0],
        ];
    }

    /**
     * mod_exescorm publishes an average rounded to a whole number. The attempts then
     * give another grade, however close: recalculating from them would move it, here
     * from the 50 that passes to 49.99667. The grade is kept as one attempt instead.
     */
    public function test_average_the_source_rounded_is_kept_as_one_attempt_however_close(): void {
        global $DB;
        $student = $this->create_source();
        foreach ([1 => '33.33', 2 => '33.33', 3 => '83.33'] as $attempt => $score) {
            $this->track((int) $student->id, $attempt, $score, 'completed', 1000 * $attempt);
        }
        $this->source_grades([$student->id => 50.0]);

        [$target, $migrated] = $this->migrate(['whatgrade' => attempts::GRADE_AVERAGE]);

        $this->assertSame(0, $migrated);
        $rows = $DB->get_records('exelearning_attempt', ['exelearningid' => $target->id, 'userid' => $student->id]);
        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(50.0, (float) reset($rows)->rawscore, 0.000001);
        exelearning_update_grades($target, 0);
        $this->assertEqualsWithDelta(50.0, $this->target_grade($target, (int) $student->id), 0.000001);
    }

    /**
     * An attempt holds its score with five decimals, and so does the gradebook. A
     * history that gives the copied grade as exactly as an attempt can hold it is kept:
     * the one attempt that would replace it could not be closer.
     */
    public function test_history_is_kept_when_no_attempt_could_hold_the_grade_closer(): void {
        $student = $this->create_source();
        $this->track((int) $student->id, 1, '33.3333333', 'completed');
        $this->source_grades([$student->id => 33.33333]);

        [$target, $migrated] = $this->migrate();

        $this->assertSame(1, $migrated);
        exelearning_update_grades($target, 0);
        $this->assertEqualsWithDelta(33.333, $this->target_grade($target, (int) $student->id), 0.000001);
    }

    /**
     * The gradebook is the same before and after, and it stays the same when the new
     * activity recalculates the grade from the migrated history: the activity takes the
     * source's "Attempts grading" setting.
     *
     * @dataProvider grading_methods
     * @param int $whatgrade The source's "Attempts grading" setting.
     * @param float $finalgrade The grade the source published.
     */
    public function test_gradebook_is_the_same_before_and_after(int $whatgrade, float $finalgrade): void {
        $student = $this->create_source();
        foreach ([1 => '40', 2 => '90', 3 => '80'] as $attempt => $score) {
            $this->track((int) $student->id, $attempt, $score, 'completed', 1000 * $attempt);
        }
        $this->source_grades([$student->id => $finalgrade]);

        [$target, $migrated] = $this->migrate(['whatgrade' => $whatgrade]);

        $this->assertSame(3, $migrated);
        $this->assertSame($whatgrade, (int) $target->grademethod);
        $this->assertEqualsWithDelta($finalgrade, $this->target_grade($target, (int) $student->id), 0.001);

        exelearning_update_grades($target, 0);
        $this->assertEqualsWithDelta($finalgrade, $this->target_grade($target, (int) $student->id), 0.001);
    }

    /**
     * Scores are put on the new activity's scale exactly as the final grade is.
     */
    public function test_scores_are_rescaled_like_the_final_grade(): void {
        global $DB;
        // The source was graded out of 50.
        $student = $this->create_source(50.0);
        $this->track((int) $student->id, 1, '40', 'completed');
        $this->source_grades([$student->id => 40.0]);

        [$target] = $this->migrate();

        $row = $DB->get_record('exelearning_attempt', ['exelearningid' => $target->id], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(80.0, (float) $row->rawscore, 0.001);
        $this->assertEqualsWithDelta(0.8, (float) $row->scaledscore, 0.001);
        exelearning_update_grades($target, 0);
        $this->assertEqualsWithDelta(80.0, $this->target_grade($target, (int) $student->id), 0.001);
    }

    /**
     * An attempt that never reported a score is not an attempt in the new activity,
     * where an attempt starts when the learner answers. The others keep their number.
     */
    public function test_attempt_without_a_score_is_not_migrated(): void {
        global $DB;
        $student = $this->create_source();
        $this->track((int) $student->id, 1, null, 'incomplete');
        $this->track((int) $student->id, 2, '70', 'completed');
        $this->source_grades([$student->id => 70.0]);

        [$target, $migrated] = $this->migrate();

        $this->assertSame(1, $migrated);
        $this->assertSame('2', (string) $DB->get_field('exelearning_attempt', 'attempt', ['exelearningid' => $target->id]));
    }

    /**
     * A status the new activity does not use (browsed, not attempted) becomes incomplete.
     */
    public function test_unknown_status_becomes_incomplete(): void {
        global $DB;
        $student = $this->create_source();
        $this->track((int) $student->id, 1, '0', 'browsed');
        $this->source_grades([$student->id => 0.0]);

        [$target] = $this->migrate();

        $this->assertSame('incomplete', $DB->get_field('exelearning_attempt', 'status', ['exelearningid' => $target->id]));
    }

    /**
     * The history is migrated only when it reproduces the learner's final grade. A grade
     * the teacher overrode in the gradebook is kept: that learner's SCORM attempts are
     * left behind and the grade becomes the one attempt they start with. No visit can
     * continue it and it does not complete the activity. The others are unaffected.
     */
    public function test_history_that_does_not_reproduce_the_grade_becomes_one_attempt_with_the_grade(): void {
        global $DB;
        $overridden = $this->create_source();
        $regular = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->track((int) $overridden->id, 1, '60', 'completed');
        $this->track((int) $regular->id, 1, '75', 'completed');
        $this->source_grades([$overridden->id => 100.0, $regular->id => 75.0]);
        $start = time();

        [$target, $migrated] = $this->migrate();

        $this->assertSame(1, $migrated);
        $of = ['exelearningid' => $target->id];
        $kept = array_values($DB->get_records('exelearning_attempt', $of + ['userid' => $overridden->id]));
        $this->assertCount(1, $kept);
        $this->assertSame([1, 0, 1], [(int) $kept[0]->attempt, (int) $kept[0]->itemnumber, (int) $kept[0]->gradable]);
        $this->assertEqualsWithDelta(100.0, (float) $kept[0]->rawscore, 0.001);
        $this->assertEqualsWithDelta(100.0, (float) $kept[0]->maxscore, 0.001);
        $this->assertEqualsWithDelta(1.0, (float) $kept[0]->scaledscore, 0.001);
        $this->assertSame('incomplete', $kept[0]->status);
        $this->assertNull($kept[0]->sessiontoken);
        $this->assertGreaterThanOrEqual($start, (int) $kept[0]->timecreated);
        $this->assertSame((int) $kept[0]->timecreated, (int) $kept[0]->timemodified);
        $this->assertSame(1, $DB->count_records('exelearning_attempt', $of + ['userid' => $regular->id]));

        foreach ([false, true] as $recalculated) {
            if ($recalculated) {
                exelearning_update_grades($target, 0);
            }
            $this->assertEqualsWithDelta(100.0, $this->target_grade($target, (int) $overridden->id), 0.001);
            $this->assertEqualsWithDelta(75.0, $this->target_grade($target, (int) $regular->id), 0.001);
        }
    }

    /**
     * What a later attempt of 20 leaves of a copied 100 that was kept as one attempt,
     * for each "Attempts grading" setting.
     *
     * @return array[]
     */
    public static function later_attempt_after_a_kept_grade(): array {
        return [
            'highest attempt' => [attempts::GRADE_HIGHEST, 100.0],
            'average of attempts' => [attempts::GRADE_AVERAGE, 60.0],
            'first attempt' => [attempts::GRADE_FIRST, 100.0],
            'last attempt' => [attempts::GRADE_LAST, 20.0],
        ];
    }

    /**
     * What that attempt is for: the learner's next attempt is numbered after it and
     * graded together with it, as the activity's grading setting says. Without it the
     * new attempt would be the only one, and its 20 would replace the 100 that was
     * copied whatever the setting.
     *
     * @dataProvider later_attempt_after_a_kept_grade
     * @param int $whatgrade The source's "Attempts grading" setting.
     * @param float $expected The learner's grade after the later attempt.
     */
    public function test_a_later_attempt_is_graded_together_with_the_kept_grade(int $whatgrade, float $expected): void {
        $student = $this->create_source();
        $this->track((int) $student->id, 1, '60', 'completed');
        $this->source_grades([$student->id => 100.0]);
        [$target] = $this->migrate(['whatgrade' => $whatgrade]);

        $number = attempts::resolve_attempt_number((int) $target->id, (int) $student->id, 'a-new-visit');
        attempts::record_item((int) $target->id, (int) $student->id, $number, 0, 20.0, 100.0, 'failed', 'a-new-visit');
        exelearning_update_grades($target, (int) $student->id);

        $this->assertSame(2, $number);
        $this->assertEqualsWithDelta($expected, $this->target_grade($target, (int) $student->id), 0.001);
    }

    /**
     * A grade with no SCORM attempt behind it, given in the gradebook, is kept the same
     * way. A learner without a grade gets nothing.
     */
    public function test_grade_without_attempts_in_the_source_becomes_one_attempt(): void {
        global $DB;
        $graded = $this->create_source();
        $regular = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $ungraded = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->track((int) $regular->id, 1, '75', 'completed');
        $this->source_grades([$graded->id => 55.0, $regular->id => 75.0]);

        [$target, $migrated] = $this->migrate();

        $this->assertSame(1, $migrated);
        $of = ['exelearningid' => $target->id];
        $kept = $DB->get_record('exelearning_attempt', $of + ['userid' => $graded->id], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(55.0, (float) $kept->rawscore, 0.001);
        $this->assertSame(1, $DB->count_records('exelearning_attempt', $of + ['userid' => $regular->id]));
        $this->assertSame(0, $DB->count_records('exelearning_attempt', $of + ['userid' => $ungraded->id]));
    }

    /**
     * The new activity can be opened while it is being migrated. A learner who answered
     * in it by then already has an attempt there: it is left as it is and their SCORM
     * attempts stay behind, while the other learners get their history.
     */
    public function test_learner_who_already_answered_in_the_new_activity_is_left_alone(): void {
        global $DB;
        $early = $this->create_source();
        $regular = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->track((int) $early->id, 1, '50', 'passed');
        $this->track((int) $regular->id, 1, '70', 'passed');
        $this->source_grades([$early->id => 50.0, $regular->id => 70.0]);

        [$target, $migrated] = $this->migrate([], function (\stdClass $target) use ($early): void {
            global $DB;
            $DB->insert_record('exelearning_attempt', (object) [
                'exelearningid' => $target->id, 'userid' => $early->id, 'attempt' => 1, 'itemnumber' => 0,
                'rawscore' => 50, 'maxscore' => 100, 'scaledscore' => 0.5, 'status' => 'incomplete', 'gradable' => 1,
                'sessiontoken' => 'live', 'timecreated' => 5000, 'timemodified' => 5000,
            ]);
        });

        $this->assertSame(1, $migrated);
        $of = ['exelearningid' => $target->id];
        $own = $DB->get_records('exelearning_attempt', $of + ['userid' => $early->id]);
        $this->assertSame(['live'], array_column($own, 'sessiontoken'));
        $this->assertSame(1, $DB->count_records('exelearning_attempt', $of + ['userid' => $regular->id]));
    }

    /**
     * The new activity is hidden while it is migrated, but a user who sees hidden
     * activities can answer in it. A commit that lands as the migration reaches that
     * learner is kept, as if it had come first, and the migration goes on: without the
     * learner's tracking lock the history was inserted on top of it, and the duplicate
     * attempt number failed the migration, which deleted the activity and the commit.
     */
    public function test_commit_landing_as_the_history_is_migrated_is_kept(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/exelearning/tests/fixtures/interrupting_lock_factory.php');
        $early = $this->create_source();
        $regular = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->track((int) $early->id, 1, '50', 'passed');
        $this->track((int) $regular->id, 1, '70', 'passed');
        $this->source_grades([$early->id => 50.0, $regular->id => 70.0]);
        $landed = [];

        [$target, $migrated] = $this->migrate([], function (\stdClass $target) use ($early, &$landed): void {
            global $CFG;
            $CFG->lock_factory = '\\mod_exelearning\\fixtures\\interrupting_lock_factory';
            interrupting_lock_factory::$first = function (string $resource) use ($target, $early, &$landed): void {
                global $DB;
                $landed[] = $resource;
                $DB->insert_record('exelearning_attempt', (object) [
                    'exelearningid' => $target->id, 'userid' => $early->id, 'attempt' => 1, 'itemnumber' => 0,
                    'rawscore' => 30, 'maxscore' => 100, 'scaledscore' => 0.3, 'status' => 'incomplete', 'gradable' => 1,
                    'sessiontoken' => 'live', 'timecreated' => 5000, 'timemodified' => 5000,
                ]);
            };
        });

        $this->assertSame(['ingest_' . $target->id . '_' . $early->id], $landed);
        $this->assertSame(1, $migrated);
        $of = ['exelearningid' => $target->id];
        $own = $DB->get_records('exelearning_attempt', $of + ['userid' => $early->id]);
        $this->assertSame(['live'], array_column($own, 'sessiontoken'));
        $this->assertSame(1, $DB->count_records('exelearning_attempt', $of + ['userid' => $regular->id]));
    }

    /**
     * The new activity is hidden while it is migrated, but a user who sees hidden
     * activities can open it. Until it is published their commits record nothing: one
     * recorded before the grades are copied would be left under the source's grade with
     * an attempt that does not give it, and their history skipped. Once published, the
     * next commit is numbered after the history and graded together with it.
     */
    public function test_commit_waits_until_the_new_activity_is_published(): void {
        global $DB;
        $early = $this->create_source();
        $this->track((int) $early->id, 1, '50', 'passed');
        $this->source_grades([$early->id => 50.0]);
        $courseid = (int) $this->course->id;
        $source = $this->make_source_row([
            'course' => $courseid, 'instanceid' => $this->sourceid,
            'grademethod' => self::GRADEHIGHEST, 'whatgrade' => attempts::GRADE_HIGHEST,
        ]);
        $created = activity_builder::create_from_source($source, EXELEARNING_GRADEMODEL_OVERALL);
        $target = $created->instance;
        $commit = fn() => track::ingest(
            $DB->get_record('exelearning', ['id' => $target->id], '*', MUST_EXIST),
            $this->course,
            $created->cm,
            (int) $early->id,
            ['session' => 'live', 'cmi' => [
                'cmi.core.score.raw' => '30', 'cmi.core.score.max' => '100', 'cmi.core.lesson_status' => 'completed',
            ]],
            false
        );
        $of = ['exelearningid' => $target->id, 'userid' => $early->id];

        $this->assertSame(['ok' => false, 'error' => 'migrating'], $commit());
        overall_grade_migrator::migrate($courseid, 'mod_assign', $this->sourceid, $target);
        $this->assertSame(['ok' => false, 'error' => 'migrating'], $commit());
        $this->assertSame(0, $DB->count_records('exelearning_attempt', $of));
        $this->assertSame(1, attempt_history_migrator::migrate($courseid, 'mod_assign', $source, $target));

        // What publish() does, in its transaction.
        $DB->set_field('exelearning', 'migrating', 0, ['id' => $target->id]);
        $result = $commit();

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['attempt']);
        $this->assertEqualsWithDelta(50.0, $this->target_grade($target, (int) $early->id), 0.001);
    }

    /**
     * A migrated attempt has no session token: no visit continues it, even the one
     * kept as the copied grade, which never finished. Deleting it follows the rules of
     * any other attempt, with no session to revoke, and the learner's grade is
     * recalculated from what is left.
     */
    public function test_migrated_attempt_is_not_continued_and_is_deleted_like_any_other(): void {
        global $DB;
        $student = $this->create_source();
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->track((int) $student->id, 1, '60', 'completed');
        $this->track((int) $other->id, 1, '40', 'failed', 1000);
        $this->track((int) $other->id, 2, '80', 'passed', 2000);
        $this->source_grades([$student->id => 100.0, $other->id => 80.0]);
        [$target] = $this->migrate();

        $this->assertSame('incomplete', $DB->get_field('exelearning_attempt', 'status', [
            'exelearningid' => $target->id, 'userid' => $student->id,
        ]));
        $this->assertNull(\mod_exelearning\local\resume::open_attempt($target, (int) $student->id));
        $this->assertNull(\mod_exelearning\local\resume::open_attempt($target, (int) $other->id));

        attempts::delete_attempt($target, (int) $other->id, 2);

        $this->assertSame(0, $DB->count_records_select(
            'exelearning_resume',
            'exelearningid = ? AND ' . $DB->sql_isnotempty('exelearning_resume', 'revokedtokens', true, true),
            [$target->id]
        ));
        $this->assertEqualsWithDelta(40.0, $this->target_grade($target, (int) $other->id), 0.001);
        $this->assertEqualsWithDelta(100.0, $this->target_grade($target, (int) $student->id), 0.001);
    }

    /**
     * With "Learning objects" grading the source grades an attempt by whether its SCO
     * was completed, out of a maximum of 1.
     */
    public function test_learning_objects_grading_counts_completion(): void {
        global $DB;
        $student = $this->create_source(1.0);
        $this->track((int) $student->id, 1, null, 'incomplete', 1000);
        $this->track((int) $student->id, 2, '35', 'completed', 2000);
        $this->source_grades([$student->id => 1.0]);

        [$target, $migrated] = $this->migrate(['grademethod' => self::GRADESCOES]);

        $this->assertSame(2, $migrated);
        $scores = $DB->get_records_menu('exelearning_attempt', ['exelearningid' => $target->id], 'attempt', 'attempt, rawscore');
        $this->assertEqualsWithDelta(0.0, (float) $scores[1], 0.001);
        $this->assertEqualsWithDelta(100.0, (float) $scores[2], 0.001);
        exelearning_update_grades($target, 0);
        $this->assertEqualsWithDelta(100.0, $this->target_grade($target, (int) $student->id), 0.001);
    }

    /**
     * A package with several SCOs is not something eXeLearning exports: its attempts
     * cannot be told apart from one overall score, so only the final grade is kept, as
     * one attempt.
     */
    public function test_source_with_several_scos_keeps_the_final_grade_as_one_attempt(): void {
        global $DB;
        $student = $this->create_source();
        $this->track((int) $student->id, 1, '80', 'completed', 1000, 7);
        $this->track((int) $student->id, 1, '60', 'completed', 1000, 8);
        $this->source_grades([$student->id => 80.0]);

        [$target, $migrated] = $this->migrate();

        $this->assertSame(0, $migrated);
        $kept = $DB->get_record('exelearning_attempt', ['exelearningid' => $target->id], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(80.0, (float) $kept->rawscore, 0.001);
        $this->assertEqualsWithDelta(80.0, $this->target_grade($target, (int) $student->id), 0.001);
    }

    /**
     * What the history is for: the learner's next attempt in the new activity is numbered
     * after the migrated ones and graded together with them. Without the history that
     * attempt would be the only one, and its 20 would replace the 90 that was copied.
     */
    public function test_a_later_attempt_is_graded_together_with_the_migrated_ones(): void {
        $student = $this->create_source();
        $this->track((int) $student->id, 1, '40', 'failed', 1000);
        $this->track((int) $student->id, 2, '90', 'passed', 2000);
        $this->source_grades([$student->id => 90.0]);
        [$target] = $this->migrate();

        $number = attempts::resolve_attempt_number((int) $target->id, (int) $student->id, 'a-new-visit');
        attempts::record_item((int) $target->id, (int) $student->id, $number, 0, 20.0, 100.0, 'failed', 'a-new-visit');
        exelearning_update_grades($target, (int) $student->id);

        $this->assertEqualsWithDelta(90.0, $this->target_grade($target, (int) $student->id), 0.001);
        $this->assertSame(3, $number);
    }

    /**
     * The settings recorded with the real tracks, and how many attempts each learner has
     * afterwards. Two learners keep their grade as one attempt, without their history:
     * mod_exescorm rounds an average to a whole number (learner2: 33, not 33.33), and
     * takes "last attempt" from the last one completed or passed (learner3's last
     * attempt was only opened, and failed).
     *
     * @return array[]
     */
    public static function recorded_configurations(): array {
        $everyone = ['learner1' => 2, 'learner2' => 3, 'learner3' => 2];
        return [
            'highest attempt' => ['highest', $everyone],
            'average of attempts' => ['average', ['learner2' => 1] + $everyone],
            'first attempt' => ['first', $everyone],
            'last attempt' => ['last', ['learner3' => 1] + $everyone],
            'learning objects' => ['objects', $everyone],
        ];
    }

    /**
     * Tracks that mod_exescorm stored for a real eXeLearning SCORM export, and the final
     * grades it published for them under each grading setting: the migrated activity has
     * those same grades, and still has them after recalculating from the history.
     *
     * @dataProvider recorded_configurations
     * @param string $configuration Name of the recorded configuration.
     * @param int[] $attempts Attempts each learner has in the new activity.
     */
    public function test_recorded_tracks_give_the_grades_mod_exescorm_published(string $configuration, array $attempts): void {
        global $CFG, $DB;
        $recorded = json_decode(
            file_get_contents($CFG->dirroot . '/mod/exelearning/tests/fixtures/migration/exescorm-attempts.json'),
            true
        );
        $settings = $recorded['configurations'][$configuration];
        $learners = ['learner1' => $this->create_source($settings['grademax'])];
        $learners['learner2'] = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $learners['learner3'] = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        foreach ($recorded['tracks'] as $track) {
            $DB->insert_record('assign_scoes_track', (object) [
                'userid' => $learners[$track['user']]->id, 'assignid' => $this->sourceid, 'scoid' => 2,
                'attempt' => $track['attempt'], 'element' => $track['element'], 'value' => $track['value'],
                'timemodified' => $track['timemodified'],
            ]);
        }
        $published = [];
        foreach ($settings['finalgrades'] as $name => $grade) {
            $published[$learners[$name]->id] = $grade;
        }
        $this->source_grades($published);

        [$target] = $this->migrate(['grademethod' => $settings['grademethod'], 'whatgrade' => $settings['whatgrade']]);

        foreach ([false, true] as $recalculated) {
            if ($recalculated) {
                exelearning_update_grades($target, 0);
            }
            foreach ($learners as $name => $learner) {
                $this->assertEqualsWithDelta(
                    $settings['finalgrades'][$name] / $settings['grademax'] * 100,
                    $this->target_grade($target, (int) $learner->id),
                    0.001,
                    $name . ($recalculated ? ' after recalculating' : '')
                );
            }
        }
        foreach ($learners as $name => $learner) {
            $this->assertSame(
                $attempts[$name],
                attempts::count_user_attempts((int) $target->id, (int) $learner->id),
                $name
            );
        }
    }

    /**
     * A source whose plugin keeps no SCORM tracking table has no history to migrate: the
     * grade that was copied is kept as one attempt.
     */
    public function test_source_without_a_tracking_table_keeps_the_grade_as_one_attempt(): void {
        global $DB;
        $student = $this->create_source();
        $this->source_grades([$student->id => 65.0]);
        $courseid = (int) $this->course->id;
        $source = $this->make_source_row(['course' => $courseid, 'instanceid' => $this->sourceid]);
        $target = activity_builder::create_from_source($source, EXELEARNING_GRADEMODEL_OVERALL)->instance;
        overall_grade_migrator::migrate($courseid, 'mod_assign', $this->sourceid, $target);

        $this->assertSame(0, attempt_history_migrator::migrate($courseid, 'mod_page', $source, $target));
        $kept = $DB->get_record('exelearning_attempt', ['exelearningid' => $target->id], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(65.0, (float) $kept->rawscore, 0.001);
    }

    /**
     * Without a grade copied there is nothing to keep.
     */
    public function test_activity_without_copied_grades_gets_no_attempt(): void {
        global $DB;
        $student = $this->create_source();
        $this->track((int) $student->id, 1, '60', 'completed');

        [$target, $migrated] = $this->migrate();

        $this->assertSame(0, $migrated);
        $this->assertSame(0, $DB->count_records('exelearning_attempt', ['exelearningid' => $target->id]));
    }
}
