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

namespace mod_exelearning\local;

use advanced_testcase;
use mod_exelearning\grades\grade_sync;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/exelearning/lib.php');

/**
 * Existing activities receive the bundled runtime without replacing learner data.
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_exelearning\local\package_manager
 * @covers     \mod_exelearning\grades\grade_sync
 */
final class package_runtime_test extends advanced_testcase {
    /**
     * Creates an extracted activity, optionally simulating its previous runtime.
     *
     * @param bool $outdated Whether to replace the stored wrapper with old bytes.
     * @return array{0: \stdClass, 1: int} Activity and module context id.
     */
    private function create_activity(bool $outdated = true): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_exelearning');
        $instance = $generator->create_instance(['course' => $course->id]);
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $contextid = (int) \context_module::instance($cm->id)->id;
        if ($outdated) {
            $fs = get_file_storage();
            $file = $fs->get_file($contextid, 'mod_exelearning', 'content', $instance->revision, '/libs/', 'SCORM_API_wrapper.js');
            $record = [
                'contextid' => $contextid,
                'component' => 'mod_exelearning',
                'filearea' => 'content',
                'itemid' => $instance->revision,
                'filepath' => '/libs/',
                'filename' => 'SCORM_API_wrapper.js',
            ];
            $file->delete();
            $fs->create_file_from_string($record, '// Previous runtime.');
        }
        return [$instance, $contextid];
    }

    /**
     * A changed wrapper refreshes both files and bootstrap once, preserving grades and source.
     */
    public function test_refresh_rebuilds_revision_and_preserves_history(): void {
        global $CFG, $DB, $USER;
        [$instance, $contextid] = $this->create_activity();
        $staleviewer = clone $instance;
        $oldrevision = (int) $instance->revision;
        $sourcehash = package_manager::get_stored_package($contextid)->get_contenthash();
        attempts::record_item($instance->id, $USER->id, 1, 0, 75, 100, 'completed', 'existing');
        $history = $DB->get_records('exelearning_attempt', ['exelearningid' => $instance->id]);
        $itemfields = 'id, itemnumber, objectid, deleted';
        $items = $DB->get_records('exelearning_grade_item', ['exelearningid' => $instance->id], 'id', $itemfields);

        package_manager::refresh_runtime($contextid, $instance);

        $this->assertSame($oldrevision + 1, $instance->revision);
        $this->assertSame($instance->revision, (int) $DB->get_field('exelearning', 'revision', ['id' => $instance->id]));
        $fs = get_file_storage();
        foreach (['SCORM_API_wrapper.js', 'SCOFunctions.js'] as $name) {
            $file = $fs->get_file($contextid, 'mod_exelearning', 'content', $instance->revision, '/libs/', $name);
            $this->assertSame(sha1_file($CFG->dirroot . '/mod/exelearning/assets/scorm/' . $name), $file->get_contenthash());
        }
        $html = $fs->get_file($contextid, 'mod_exelearning', 'content', $instance->revision, '/', 'index.html')->get_content();
        $this->assertStringContainsString('ns.session.open({ ownsLifecycle: false })', $html);
        $this->assertFalse($fs->get_file($contextid, 'mod_exelearning', 'content', $oldrevision, '/', 'index.html'));
        $this->assertSame($sourcehash, package_manager::get_stored_package($contextid)->get_contenthash());
        $this->assertEquals($history, $DB->get_records('exelearning_attempt', ['exelearningid' => $instance->id]));
        $after = $DB->get_records('exelearning_grade_item', ['exelearningid' => $instance->id], 'id', $itemfields);
        $this->assertEquals($items, $after);
        $this->assertSame($instance->revision, (int) $DB->get_field('exelearning', 'gradesyncrev', ['id' => $instance->id]));

        // A request holding the old pointer must reuse the completed refresh.
        package_manager::refresh_runtime($contextid, $staleviewer);
        $this->assertSame($instance->revision, $staleviewer->revision);
        package_manager::refresh_runtime($contextid, $instance);
        $this->assertSame($oldrevision + 1, $instance->revision);
    }

    /**
     * A current extracted pair does not allocate or rewrite any revision.
     */
    public function test_current_pair_is_unchanged(): void {
        [$instance, $contextid] = $this->create_activity(false);
        $revision = (int) $instance->revision;
        $files = get_file_storage()->get_area_files($contextid, 'mod_exelearning', 'content', $revision, 'id', false);
        package_manager::refresh_runtime($contextid, $instance);
        $this->assertSame($revision, (int) $instance->revision);
        $this->assertSame(array_keys($files), array_keys(
            get_file_storage()->get_area_files($contextid, 'mod_exelearning', 'content', $revision, 'id', false)
        ));
    }

    /**
     * Programmatic uploads without extracted content keep the viewer's original self-heal path.
     */
    public function test_missing_content_keeps_revision_for_self_heal(): void {
        [$instance, $contextid] = $this->create_activity(false);
        $revision = (int) $instance->revision;
        get_file_storage()->delete_area_files($contextid, 'mod_exelearning', 'content');
        package_manager::refresh_runtime($contextid, $instance);
        $this->assertSame($revision, $instance->revision);
        $this->assertEmpty(get_file_storage()->get_area_files($contextid, 'mod_exelearning', 'content', false, 'id', false));
    }

    /**
     * An unavailable source leaves the existing extracted activity readable.
     */
    public function test_missing_source_keeps_existing_revision(): void {
        [$instance, $contextid] = $this->create_activity();
        $revision = (int) $instance->revision;
        get_file_storage()->delete_area_files($contextid, 'mod_exelearning', 'package');
        package_manager::refresh_runtime($contextid, $instance);
        $this->assertSame($revision, $instance->revision);
        $this->assertNotFalse(get_file_storage()->get_file($contextid, 'mod_exelearning', 'content', $revision, '/', 'index.html'));
    }

    /**
     * An active package writer blocks both a viewer refresh and a form save before either stages files.
     */
    public function test_form_save_and_refresh_wait_for_the_same_package_lock(): void {
        global $CFG, $DB;
        [$instance, $contextid] = $this->create_activity();
        // File locks are not reentrant, unlike some database-specific backends.
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $lock = package_manager::get_package_lock((int) $instance->id);
        $this->assertNotNull($lock);
        $revision = (int) $instance->revision;
        $update = clone $instance;
        $update->instance = $instance->id;
        $update->coursemodule = get_coursemodule_from_instance('exelearning', $instance->id)->id;
        try {
            package_manager::refresh_runtime($contextid, $instance);
            $this->assertSame($revision, (int) $instance->revision);
            try {
                exelearning_update_instance($update);
                $this->fail('A form save must not stage a revision while a package writer holds the lock');
            } catch (\moodle_exception $e) {
                $this->assertSame('locktimeout', $e->errorcode);
            }
            $this->assertSame($revision, (int) $DB->get_field('exelearning', 'revision', ['id' => $instance->id]));
        } finally {
            $lock->release();
        }
        $this->assertTrue(exelearning_update_instance($update));
        $this->assertSame($revision + 1, (int) $DB->get_field('exelearning', 'revision', ['id' => $instance->id]));
    }

    /**
     * Failed extraction preserves the old pointer and content instead of breaking the viewer.
     */
    public function test_invalid_source_keeps_existing_revision(): void {
        global $CFG, $DB;
        [$instance, $contextid] = $this->create_activity();
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $revision = (int) $instance->revision;
        $fs = get_file_storage();
        $oldhash = $fs->get_file($contextid, 'mod_exelearning', 'content', $revision, '/', 'index.html')->get_contenthash();
        $this->store_broken_package($contextid);

        package_manager::refresh_runtime($contextid, $instance);

        $this->assertDebuggingCalled();
        $this->assertSame($revision, $instance->revision);
        $this->assertSame($revision, (int) $DB->get_field('exelearning', 'revision', ['id' => $instance->id]));
        $file = $fs->get_file($contextid, 'mod_exelearning', 'content', $revision, '/', 'index.html');
        $this->assertSame($oldhash, $file->get_contenthash());
        $this->assertEmpty($fs->get_area_files($contextid, 'mod_exelearning', 'content', $revision + 1, 'id', false));

        // The same failed extraction through the form must release its package lock.
        $update = clone $instance;
        $update->instance = $instance->id;
        $update->coursemodule = get_coursemodule_from_instance('exelearning', $instance->id)->id;
        $update->package = file_get_unused_draft_itemid();
        try {
            exelearning_update_instance($update);
            $this->fail('The form must reject a source without index.html');
        } catch (\moodle_exception $e) {
            $this->assertSame('migrateextractfailed', $e->errorcode);
        }
        $lock = package_manager::get_package_lock((int) $instance->id);
        $this->assertNotNull($lock, 'The failed form save must release its lock');
        $lock->release();
    }

    /**
     * An activity whose stored package is over the limits is still viewed: it keeps the
     * content it has, and without any it shows none instead of failing.
     */
    public function test_view_works_with_an_oversized_package(): void {
        global $DB;
        [$instance, $contextid] = $this->create_activity();
        $revision = (int) $instance->revision;
        $this->store_broken_package($contextid, [
            'index.html' => '<html></html>',
            'zeros.bin' => str_repeat("\0", 11 * 1048576),
        ]);

        package_manager::refresh_runtime($contextid, $instance);

        $this->assertSame($revision, (int) $instance->revision);
        $this->assertDebuggingCalled();
        $fs = get_file_storage();
        $this->assertNotFalse($fs->get_file($contextid, 'mod_exelearning', 'content', $revision, '/', 'index.html'));

        $fs->delete_area_files($contextid, 'mod_exelearning', 'content');
        $DB->set_field('exelearning', 'gradesyncrev', 0, ['id' => $instance->id]);
        $instance->gradesyncrev = 0;
        $this->assertNull(package_manager::self_heal($contextid, $instance));
        $this->assertDebuggingCalled();
        $this->assertEmpty($fs->get_area_files($contextid, 'mod_exelearning', 'content', false, 'id', false));
    }

    /**
     * Replaces the stored ELPX with an archive that has content.xml but no index.html.
     *
     * @param int $contextid Module context id.
     * @param string[] $extra More entries for the archive, as name => content.
     */
    private function store_broken_package(int $contextid, array $extra = []): void {
        $fs = get_file_storage();
        $source = package_manager::get_stored_package($contextid);
        $record = [
            'contextid' => $contextid,
            'component' => 'mod_exelearning',
            'filearea' => 'package',
            'itemid' => $source->get_itemid(),
            'filepath' => '/',
            'filename' => $source->get_filename(),
        ];
        $source->delete();
        $stage = make_request_directory();
        $files = array_map(fn($content) => [$content], ['content.xml' => '<ode/>'] + $extra);
        get_file_packer('application/zip')->archive_to_pathname($files, $stage . '/broken.elpx');
        $fs->create_file_from_pathname($record, $stage . '/broken.elpx');
    }

    /**
     * A programmatic upload with no extracted content is extracted and scanned on view.
     */
    public function test_self_heal_extracts_missing_content(): void {
        global $DB;
        [$instance, $contextid] = $this->create_activity(false);
        $revision = (int) $instance->revision;
        get_file_storage()->delete_area_files($contextid, 'mod_exelearning', 'content');
        $DB->set_field('exelearning', 'gradesyncrev', 0, ['id' => $instance->id]);
        $instance->gradesyncrev = 0;

        $entry = package_manager::self_heal($contextid, $instance);

        $this->assertInstanceOf(\stored_file::class, $entry);
        $this->assertSame($revision, (int) $entry->get_itemid());
        $this->assertSame('index.html', $entry->get_filename());
        $this->assertSame(max($revision, 1), (int) $DB->get_field('exelearning', 'gradesyncrev', ['id' => $instance->id]));
    }

    /**
     * A programmatic upload, such as the Playground's, keeps revision 0. The view still
     * scans it once, whether its content is missing or already extracted.
     */
    public function test_self_heal_scans_a_revision_zero_upload(): void {
        global $DB;
        [$instance, $contextid] = $this->create_activity(false);
        $DB->update_record('exelearning', (object) ['id' => $instance->id, 'revision' => 0, 'gradesyncrev' => 0]);
        $instance->revision = 0;
        $instance->gradesyncrev = 0;
        get_file_storage()->delete_area_files($contextid, 'mod_exelearning', 'content');

        $this->assertSame(0, (int) package_manager::self_heal($contextid, $instance)->get_itemid());
        $this->assertSame(1, $this->marked($instance));

        $DB->set_field('exelearning', 'gradesyncrev', 0, ['id' => $instance->id]);
        $instance->gradesyncrev = 0;
        $this->assertSame(0, (int) package_manager::self_heal($contextid, $instance)->get_itemid());
        $this->assertSame(1, $this->marked($instance));
    }

    /**
     * Makes the next sync of an activity fail, and returns what repairs it.
     *
     * A duplicate grade item makes core refuse to delete the columns of an activity
     * whose grading is switched off: grade_update() returns GRADE_UPDATE_MULTIPLE.
     *
     * @param \stdClass $instance Activity row; its revision is left unmarked.
     * @return callable Removes the duplicate.
     */
    private function break_gradebook(\stdClass $instance): callable {
        global $DB;
        $items = $DB->get_records('grade_items', ['itemmodule' => 'exelearning', 'iteminstance' => $instance->id]);
        $this->assertNotEmpty($items);
        $duplicate = reset($items);
        unset($duplicate->id);
        $id = $DB->insert_record('grade_items', $duplicate);
        $DB->set_field('exelearning', 'gradeenabled', 0, ['id' => $instance->id]);
        $DB->set_field('exelearning', 'gradesyncrev', 0, ['id' => $instance->id]);
        $instance->gradesyncrev = 0;
        return fn() => $DB->delete_records('grade_items', ['id' => $id]);
    }

    /**
     * The revision mark of an activity.
     *
     * @param \stdClass $instance Activity row.
     * @return int Its gradesyncrev.
     */
    private function marked(\stdClass $instance): int {
        global $DB;
        return (int) $DB->get_field('exelearning', 'gradesyncrev', ['id' => $instance->id]);
    }

    /**
     * A sync that fails on view leaves the revision unmarked for the next view, and the
     * learner still gets the content.
     */
    public function test_self_heal_shows_content_when_the_sync_fails(): void {
        $this->preventResetByRollback();
        [$instance, $contextid] = $this->create_activity(false);
        $this->break_gradebook($instance);

        $entry = package_manager::self_heal($contextid, $instance);

        $this->assertInstanceOf(\stored_file::class, $entry);
        $this->assertSame(0, $this->marked($instance));
        $this->assertDebuggingCalledCount(2);
    }

    /**
     * After a failed sync, viewers do not take the package lock and repeat it on every
     * view: the next one tries again once the delay has passed, and a repaired
     * gradebook then gets its revision marked.
     */
    public function test_view_retries_a_failed_sync_only_after_a_delay(): void {
        $this->preventResetByRollback();
        [$instance, $contextid] = $this->create_activity(false);
        $repair = $this->break_gradebook($instance);
        package_manager::self_heal($contextid, $instance);
        $this->assertDebuggingCalledCount(2);
        $repair();

        $this->assertInstanceOf(\stored_file::class, package_manager::self_heal($contextid, $instance));
        $this->assertSame(0, $this->marked($instance));

        $failures = \cache::make('mod_exelearning', 'gradesyncretry');
        $failures->set($instance->id . '_' . $instance->revision, time() - grade_sync::RETRY_DELAY);
        package_manager::self_heal($contextid, $instance);
        $this->assertSame(max((int) $instance->revision, 1), $this->marked($instance));
    }

    /**
     * A save does not wait for the delay: the teacher who saves again retries at once.
     * A teacher is told that the package is saved but the columns are not; a student
     * whose view fails the sync is not.
     */
    public function test_failed_sync_of_a_live_package_warns_only_teachers(): void {
        $this->preventResetByRollback();
        [$instance, $contextid] = $this->create_activity(false);
        $repair = $this->break_gradebook($instance);

        $this->assertNull(grade_sync::sync_live($instance, $contextid));
        $this->assertDebuggingCalledCount(2);
        $notices = \core\notification::fetch();
        $this->assertCount(1, $notices);
        $this->assertSame(get_string('gradesyncfailed', 'mod_exelearning'), $notices[0]->get_message());

        $student = $this->getDataGenerator()->create_and_enrol(get_course($instance->course), 'student');
        $this->setUser($student);
        $this->assertNull(grade_sync::sync_live($instance, $contextid));
        $this->assertDebuggingCalledCount(2);
        $this->assertSame([], \core\notification::fetch());

        $repair();
        $this->setAdminUser();
        $this->assertNotNull(grade_sync::sync_live($instance, $contextid));
        $this->assertSame(max((int) $instance->revision, 1), $this->marked($instance));
        $this->assertSame([], \core\notification::fetch());
    }

    /**
     * Moodle rolls back every level of a transaction when one level does. Inside a
     * caller's transaction the failure is not swallowed, so the caller cannot go on
     * as if only the sync had failed.
     */
    public function test_failed_sync_inside_a_transaction_is_not_swallowed(): void {
        global $DB;
        $this->preventResetByRollback();
        [$instance, $contextid] = $this->create_activity(false);
        $this->break_gradebook($instance);

        $transaction = $DB->start_delegated_transaction();
        try {
            grade_sync::sync_live($instance, $contextid);
            $this->fail('The failure must reach the caller');
        } catch (\moodle_exception $error) {
            $this->assertSame('grade_update() returned ' . GRADE_UPDATE_MULTIPLE, $error->debuginfo);
        }
        $this->assertDebuggingCalled();
        $this->assertSame([], \core\notification::fetch());
        try {
            $transaction->allow_commit();
            $this->fail('A transaction one of whose levels rolled back cannot commit');
        } catch (\dml_transaction_exception $error) {
            $this->assertStringContainsString('lower level rollback', $error->debuginfo);
        } finally {
            $DB->force_transaction_rollback();
        }
        $this->assertSame(0, $this->marked($instance));
    }

    /**
     * A corrupt stored package returns null for the "no content" branch instead of throwing.
     */
    public function test_self_heal_corrupt_package_returns_null(): void {
        global $CFG;
        [$instance, $contextid] = $this->create_activity(false);
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        get_file_storage()->delete_area_files($contextid, 'mod_exelearning', 'content');
        $this->store_broken_package($contextid);

        $this->assertNull(package_manager::self_heal($contextid, $instance));
        $this->assertDebuggingCalled();
        $this->assertEmpty(get_file_storage()->get_area_files($contextid, 'mod_exelearning', 'content', false, 'id', false));
        $lock = package_manager::get_package_lock((int) $instance->id);
        $this->assertNotNull($lock, 'The failed self-heal must release its lock');
        $lock->release();
    }

    /**
     * A viewer never extracts while a package writer holds the lock.
     */
    public function test_self_heal_skips_extraction_while_lock_is_held(): void {
        global $CFG;
        [$instance, $contextid] = $this->create_activity(false);
        // File locks are not reentrant, unlike some database-specific backends.
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        get_file_storage()->delete_area_files($contextid, 'mod_exelearning', 'content');
        $lock = package_manager::get_package_lock((int) $instance->id);
        $this->assertNotNull($lock);
        try {
            $this->assertNull(package_manager::self_heal($contextid, $instance));
            $this->assertEmpty(get_file_storage()->get_area_files($contextid, 'mod_exelearning', 'content', false, 'id', false));
        } finally {
            $lock->release();
        }
        $this->assertNotNull(package_manager::self_heal($contextid, $instance));
    }
}
