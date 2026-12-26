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
use grade_item;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/exelearning/lib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Unit tests for mod_exelearning lib.php (instance lifecycle + grade items).
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::exelearning_add_instance
 * @covers     ::exelearning_update_instance
 * @covers     ::exelearning_delete_instance
 * @covers     ::exelearning_sync_grade_items
 * @covers     \mod_exelearning\grades\grade_sync
 * @covers     \mod_exelearning\grades\grade_item_manager
 * @covers     \mod_exelearning\grades\completion_validator
 * @covers     \mod_exelearning\local\package_manager
 * @covers     \mod_exelearning\local\scorm\idevice_patch
 * @covers     \mod_exelearning\local\urls
 */
final class lib_test extends advanced_testcase {
    /**
     * Helper: create a course + exelearning instance with the given overrides.
     *
     * @param array $record extra fields for the generator
     * @return \stdClass the exelearning instance row
     */
    protected function create_activity(array $record = []): \stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        /** @var \mod_exelearning_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_exelearning');

        return $generator->create_instance(array_merge(['course' => $course->id], $record));
    }

    /**
     * Adding an instance from the evaluable fixture detects 2 gradable iDevices.
     */
    public function test_add_instance_detects_gradeitems(): void {
        global $DB;

        $instance = $this->create_activity();

        // Two rows in exelearning_grade_item (trueorfalse + guess), none deleted.
        $rows = $DB->get_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        );
        $this->assertCount(2, $rows);

        $types = array_values(array_map(fn($r) => $r->idevicetype, $rows));
        sort($types);
        $this->assertSame(['guess', 'trueorfalse'], $types);

        // The mapped itemnumbers are 1 and 2.
        $itemnumbers = array_values(array_map(fn($r) => (int) $r->itemnumber, $rows));
        sort($itemnumbers);
        $this->assertSame([1, 2], $itemnumbers);

        // Default model is PERITEM: there is no overall (itemnumber=0) column
        // (DEC-25-01); only the per-iDevice columns 1 and 2 are present.
        $overall = grade_item::fetch([
            'itemtype'     => 'mod',
            'itemmodule'   => 'exelearning',
            'iteminstance' => $instance->id,
            'itemnumber'   => 0,
            'courseid'     => $instance->course,
        ]);
        $this->assertFalse($overall);

        foreach ([1, 2] as $itemnumber) {
            $gi = grade_item::fetch([
                'itemtype'     => 'mod',
                'itemmodule'   => 'exelearning',
                'iteminstance' => $instance->id,
                'itemnumber'   => $itemnumber,
                'courseid'     => $instance->course,
            ]);
            $this->assertInstanceOf(
                grade_item::class,
                $gi,
                "grade_item itemnumber={$itemnumber} should exist in the default PERITEM model"
            );
        }
    }

    /**
     * Create-from-scratch (issue #13 #1, DEC-13-03): an instance can be added with
     * no uploaded package. It is created cleanly with no stored package, no
     * content and no grade items, ready to be authored in the embedded editor.
     */
    public function test_create_instance_without_package(): void {
        global $DB;

        $instance = $this->create_activity(['packagefilepath' => false]);

        $this->assertNotEmpty($instance->id);
        $this->assertSame(1, (int) $instance->revision);

        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $context = \context_module::instance($cm->id);

        // No package was stored and nothing was detected.
        $this->assertNull(exelearning_get_stored_package($context->id));
        $this->assertSame(0, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        ));

        // The package URL degrades to null so the editor opens a blank project.
        $this->assertNull(exelearning_get_package_url($instance, $context));
    }

    /**
     * exelearning_apply_instance_defaults(), shared by add and update, fills only
     * the settings the caller left unset and keeps every submitted value.
     *
     * @covers ::exelearning_apply_instance_defaults
     */
    public function test_apply_instance_defaults(): void {
        $data = (object) ['grademax' => 10, 'grademethod' => 1, 'completionstatusrequired' => 2];
        exelearning_apply_instance_defaults($data);

        // Submitted values survive.
        $this->assertSame(10, $data->grademax);
        $this->assertSame(1, $data->grademethod);
        $this->assertSame(2, $data->completionstatusrequired);

        // Unset ones get the defaults, including a null (disabled) completion rule.
        $this->assertSame(0, $data->grademin);
        $this->assertSame(0, $data->gradepass);
        $this->assertSame(EXELEARNING_GRADEMODEL_PERITEM, $data->grademodel);
        $this->assertSame(0, $data->maxattempt);
        $this->assertSame(\mod_exelearning\local\attempts::REVIEW_ALWAYS, $data->reviewmode);
        $this->assertSame(0, $data->teachermodevisible);
        $this->assertSame(0, $data->gradecat);

        $empty = new \stdClass();
        exelearning_apply_instance_defaults($empty);
        $this->assertSame(100, $empty->grademax);
        $this->assertSame(\mod_exelearning\local\attempts::GRADE_HIGHEST, $empty->grademethod);
        $this->assertTrue(property_exists($empty, 'completionstatusrequired'));
        $this->assertNull($empty->completionstatusrequired);
    }

    /**
     * A multi-page package registers one grade item per gradable iDevice, keyed by
     * the iDevice's stable objectid, even when those iDevices live on different
     * pages and share the same page-local DOM index (the RIE-007 / DEC-5-01 case).
     */
    public function test_multipage_detects_distinct_objectids_per_page(): void {
        global $DB;

        $instance = $this->create_activity(
            ['packagefilepath' => 'research/fixtures/elpx/multipage-gradable.elpx']
        );

        $rows = $DB->get_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0],
            'itemnumber ASC'
        );
        $this->assertCount(2, $rows);

        // Both gradable iDevices sit at page-local DOM index 2 on their respective
        // pages, yet they map to distinct objectids, distinct pages and stable,
        // sequential itemnumbers (1 and 2).
        $byitem = [];
        foreach ($rows as $r) {
            $byitem[(int) $r->itemnumber] = $r;
        }
        $this->assertSame([1, 2], array_keys($byitem));
        $this->assertSame('idevice-tf-0001', $byitem[1]->objectid);
        $this->assertSame('trueorfalse', $byitem[1]->idevicetype);
        $this->assertSame('idevice-guess-0002', $byitem[2]->objectid);
        $this->assertSame('guess', $byitem[2]->idevicetype);
        $this->assertNotEquals(
            $byitem[1]->pageid,
            $byitem[2]->pageid,
            'the two gradable iDevices must be attributed to different pages'
        );
    }

    /**
     * grademodel OVERALL: only itemnumber=0 is an active gradebook column.
     */
    public function test_grademodel_overall(): void {
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_OVERALL]);

        $overall = grade_item::fetch([
            'itemtype'     => 'mod',
            'itemmodule'   => 'exelearning',
            'iteminstance' => $instance->id,
            'itemnumber'   => 0,
            'courseid'     => $instance->course,
        ]);
        $this->assertInstanceOf(grade_item::class, $overall);

        foreach ([1, 2] as $itemnumber) {
            $gi = grade_item::fetch([
                'itemtype'     => 'mod',
                'itemmodule'   => 'exelearning',
                'iteminstance' => $instance->id,
                'itemnumber'   => $itemnumber,
                'courseid'     => $instance->course,
            ]);
            $this->assertFalse(
                $gi,
                "grade_item itemnumber={$itemnumber} must not exist in OVERALL model"
            );
        }
    }

    /**
     * grademodel PERITEM: no overall column (DEC-25-01), per-iDevice columns present.
     */
    public function test_grademodel_peritem(): void {
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);

        $overall = grade_item::fetch([
            'itemtype'     => 'mod',
            'itemmodule'   => 'exelearning',
            'iteminstance' => $instance->id,
            'itemnumber'   => 0,
            'courseid'     => $instance->course,
        ]);
        $this->assertFalse($overall);

        foreach ([1, 2] as $itemnumber) {
            $gi = grade_item::fetch([
                'itemtype'     => 'mod',
                'itemmodule'   => 'exelearning',
                'iteminstance' => $instance->id,
                'itemnumber'   => $itemnumber,
                'courseid'     => $instance->course,
            ]);
            $this->assertInstanceOf(
                grade_item::class,
                $gi,
                "grade_item itemnumber={$itemnumber} should exist in PERITEM model"
            );
        }
    }

    /**
     * Deleting an instance wipes all of its rows across the three tables.
     */
    public function test_delete_instance(): void {
        global $DB;

        $instance = $this->create_activity();

        // Seed an attempt to prove it gets cleaned too.
        $DB->insert_record('exelearning_attempt', (object) [
            'exelearningid' => $instance->id,
            'userid'        => 2,
            'attempt'       => 1,
            'itemnumber'    => 1,
            'rawscore'      => 50,
            'maxscore'      => 100,
            'scaledscore'   => 0.5,
            'status'        => 'completed',
            'sessiontoken'  => 'tok',
            'timecreated'   => time(),
            'timemodified'  => time(),
        ]);

        // And where a learner left off (DEC-193-01).
        $DB->insert_record('exelearning_resume', (object) [
            'exelearningid' => $instance->id,
            'userid'        => 2,
            'location'      => 'index.html',
            'timemodified'  => time(),
        ]);

        $this->assertTrue(exelearning_delete_instance($instance->id));

        $this->assertFalse($DB->record_exists('exelearning', ['id' => $instance->id]));
        $this->assertFalse($DB->record_exists('exelearning_resume', ['exelearningid' => $instance->id]));
        $this->assertSame(0, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id]
        ));
        $this->assertSame(0, $DB->count_records(
            'exelearning_attempt',
            ['exelearningid' => $instance->id]
        ));
    }

    /**
     * Self-heal: clearing grade items and re-syncing re-detects the two iDevices.
     */
    public function test_selfheal_extract_and_sync(): void {
        global $DB;

        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $contextid = \context_module::instance($cm->id)->id;

        // Wipe the mapping rows as if the activity lost its detection.
        $DB->delete_records('exelearning_grade_item', ['exelearningid' => $instance->id]);
        $this->assertSame(0, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id]
        ));

        // Re-run detection.
        exelearning_sync_grade_items($instance->id, $contextid);

        $rows = $DB->get_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        );
        $this->assertCount(2, $rows);
    }

    /**
     * Saving the settings form after an embedded-editor save must NOT destroy the
     * stored .elpx (B1, DEC-34-01). The editor stores the package at itemid=revision
     * (deleting itemid 0); a subsequent settings submit carries a non-empty but
     * file-less filemanager draft, which previously wiped every package itemid and
     * left the activity unrecoverable. The guard keeps the stored package and
     * re-extracts the content for the current revision.
     *
     * @covers ::exelearning_save_and_extract_package
     */
    public function test_settings_save_with_empty_draft_keeps_stored_package(): void {
        global $DB;

        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();

        // Simulate editor/save.php: copy the package to itemid=revision+1 and drop
        // the original (itemid 0), then bump the instance revision.
        $original = exelearning_get_stored_package($context->id);
        $this->assertNotNull($original);
        $editoritemid = (int) $instance->revision + 1;
        $fs->create_file_from_storedfile([
            'contextid' => $context->id,
            'component' => 'mod_exelearning',
            'filearea'  => 'package',
            'itemid'    => $editoritemid,
            'filepath'  => '/',
            'filename'  => $original->get_filename(),
        ], $original);
        $original->delete();
        $DB->set_field('exelearning', 'revision', $editoritemid, ['id' => $instance->id]);

        // Teacher opens "Edit settings" and saves without touching the package: the
        // submitted draft is allocated but empty.
        $emptydraft = file_get_unused_draft_itemid();
        $data = (object) [
            'coursemodule' => $cm->id,
            'package'      => $emptydraft,
            'revision'     => $editoritemid,
        ];
        exelearning_save_and_extract_package($data);

        // The editor-saved package survives the settings save.
        $surviving = exelearning_get_stored_package($context->id);
        $this->assertNotNull(
            $surviving,
            'Stored package was destroyed by an empty-draft settings save'
        );
        // The content for the current revision is (re-)extracted and servable.
        $mainfile = $fs->get_file(
            $context->id,
            'mod_exelearning',
            'content',
            $editoritemid,
            '/',
            'index.html'
        );
        $this->assertNotFalse(
            $mainfile,
            'Content was not extracted for the current revision'
        );
    }

    /**
     * Replacing the package with a corrupt upload via the settings form must NOT advance
     * the stored revision nor destroy the previously extracted content (issue 73). The
     * update extracts and validates the new revision BEFORE committing the pointer, so a
     * corrupt replacement throws and the activity keeps serving its last good content.
     *
     * @covers ::exelearning_update_instance
     */
    public function test_update_instance_corrupt_replacement_keeps_revision_and_content(): void {
        global $DB, $USER;

        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();

        // Baseline: revision 1, extracted and servable.
        $this->assertSame(1, (int) $DB->get_field('exelearning', 'revision', ['id' => $instance->id]));
        $this->assertNotFalse($fs->get_file($context->id, 'mod_exelearning', 'content', 1, '/', 'index.html'));

        // A filemanager draft carrying a corrupt (non-archive) "package".
        $usercontext = \context_user::instance($USER->id);
        $draftid = file_get_unused_draft_itemid();
        $fs->create_file_from_string([
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea'  => 'draft',
            'itemid'    => $draftid,
            'filepath'  => '/',
            'filename'  => 'broken.elpx',
        ], 'this is not a real zip archive');

        $data = (object) [
            'instance'     => $instance->id,
            'coursemodule' => $cm->id,
            'package'      => $draftid,
        ];
        try {
            exelearning_update_instance($data);
            $this->fail('A corrupt replacement must throw');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('migrateextractfailed', $e->errorcode);
        }
        $this->assertDebuggingCalled();

        // Stored pointer unchanged; previous content still servable.
        $this->assertSame(1, (int) $DB->get_field('exelearning', 'revision', ['id' => $instance->id]));
        $this->assertNotFalse($fs->get_file($context->id, 'mod_exelearning', 'content', 1, '/', 'index.html'));
    }

    /**
     * A valid replacement via the settings form advances the stored revision, serves the
     * new content and prunes the superseded content + package revisions (issue 73).
     *
     * @covers ::exelearning_update_instance
     */
    public function test_update_instance_valid_replacement_advances_and_prunes(): void {
        global $CFG, $DB, $USER;

        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();

        // A filemanager draft holding a valid replacement (the real fixture).
        $usercontext = \context_user::instance($USER->id);
        $draftid = file_get_unused_draft_itemid();
        $fs->create_file_from_pathname([
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea'  => 'draft',
            'itemid'    => $draftid,
            'filepath'  => '/',
            'filename'  => 'replacement.elpx',
        ], $CFG->dirroot . '/mod/exelearning/research/fixtures/corpus/valid/small-export.elpx');

        $data = (object) [
            'instance'     => $instance->id,
            'coursemodule' => $cm->id,
            'package'      => $draftid,
        ];
        exelearning_update_instance($data);

        // Pointer advanced; new content servable; previous revision pruned.
        $this->assertSame(2, (int) $DB->get_field('exelearning', 'revision', ['id' => $instance->id]));
        $this->assertNotFalse($fs->get_file($context->id, 'mod_exelearning', 'content', 2, '/', 'index.html'));
        $this->assertFalse($fs->get_file($context->id, 'mod_exelearning', 'content', 1, '/', 'index.html'));

        // Only the new package revision remains.
        $itemids = [];
        foreach ($fs->get_area_files($context->id, 'mod_exelearning', 'package', false, 'itemid', false) as $file) {
            $itemids[(int) $file->get_itemid()] = true;
        }
        $this->assertCount(1, $itemids);
    }

    /**
     * A grade item name is built from the activity name (up to char 255) plus the
     * author-controlled page title from content.xml plus the iDevice type, so it
     * can exceed the char(255) column. It must be clamped, not thrown as a
     * dml_write_exception that aborts add/update and white-screens the view.php
     * self-heal for students (B5, DEC-34-01).
     *
     * @covers \mod_exelearning\grades\grade_item_manager
     */
    public function test_long_grade_item_name_is_clamped(): void {
        global $DB;

        // A maximal (char 255) activity name guarantees the combined grade item
        // name overflows once the page title and iDevice type are appended.
        $instance = $this->create_activity(['name' => str_repeat('A', 255)]);

        $rows = $DB->get_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        );
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(
                255,
                \core_text::strlen($row->name),
                'grade item name must be clamped to the char(255) column width'
            );
        }
    }

    /**
     * The completion-by-grade validation stopgap (B7, DEC-34-01) clears core's
     * badcompletiongradeitemnumber error only for a real gradebook column and only
     * when "require passing grade" is off, never masking the legitimate
     * pass-grade-required check. Tested as a pure helper so the coverage does not
     * depend on constructing the whole moodleform_mod (which couples to core
     * availability/tags/completion form fields).
     *
     * @covers ::exelearning_relax_completion_grade_errors
     */
    public function test_relax_completion_grade_errors(): void {
        // PERITEM activity registers per-iDevice items 1 and 2, no overall.
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);
        $coreerror = ['completionpassgrade' => 'badcompletiongradeitemnumber'];

        // Registered per-iDevice item in PERITEM, require-pass off → error cleared.
        $out = exelearning_relax_completion_grade_errors(
            $coreerror,
            ['completiongradeitemnumber' => '1', 'completionpassgrade' => 0,
                'grademodel' => EXELEARNING_GRADEMODEL_PERITEM],
            $instance->id
        );
        $this->assertArrayNotHasKey('completionpassgrade', $out);

        // Unregistered itemnumber → error kept (not masked).
        $out = exelearning_relax_completion_grade_errors(
            $coreerror,
            ['completiongradeitemnumber' => '99', 'completionpassgrade' => 0,
                'grademodel' => EXELEARNING_GRADEMODEL_PERITEM],
            $instance->id
        );
        $this->assertArrayHasKey('completionpassgrade', $out);

        // Require-passing-grade on → never masked (deferred proper fix).
        $out = exelearning_relax_completion_grade_errors(
            $coreerror,
            ['completiongradeitemnumber' => '1', 'completionpassgrade' => 1,
                'grademodel' => EXELEARNING_GRADEMODEL_PERITEM],
            $instance->id
        );
        $this->assertArrayHasKey('completionpassgrade', $out);

        // A per-iDevice item is not a live column in OVERALL mode → error kept.
        $out = exelearning_relax_completion_grade_errors(
            $coreerror,
            ['completiongradeitemnumber' => '1', 'completionpassgrade' => 0,
                'grademodel' => EXELEARNING_GRADEMODEL_OVERALL],
            $instance->id
        );
        $this->assertArrayHasKey('completionpassgrade', $out);
    }

    /**
     * The serve-time guard patch (issue #13 / DEC-13-11) removes the
     * `body.exe-scorm` condition from the form/scrambled-list SAVE guard so they
     * save on `isScorm > 0` like every other gradable iDevice, leaves the
     * init-time guard (the `ldata.isScorm` variant) and unrelated files untouched,
     * and is idempotent.
     *
     * @covers \mod_exelearning\local\scorm\idevice_patch
     */
    public function test_patch_idevice_save_guards(): void {
        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $contextid = \context_module::instance($cm->id)->id;
        $revision = (int) $instance->revision;
        $fs = get_file_storage();

        $write = function (string $path, string $name, string $content)
 use ($fs, $contextid, $revision): void {
            $fs->create_file_from_string([
                'contextid' => $contextid,
                'component' => 'mod_exelearning',
                'filearea'  => 'content',
                'itemid'    => $revision,
                'filepath'  => $path,
                'filename'  => $name,
            ], $content);
        };
        $read = fn(string $path, string $name): string =>
            $fs->get_file($contextid, 'mod_exelearning', 'content', $revision, $path, $name)
            ->get_content();

        $formsave = "if (\$('body').hasClass('exe-scorm') && data.isScorm > 0) {";
        $forminit = "if (\$('body').hasClass('exe-scorm') && ldata.isScorm > 0) {";
        $scrsave  = "if (document.body.classList.contains('exe-scorm') && data.isScorm > 0) {";
        $write('/idevices/form/', 'form.js', "a;\n{$formsave}\n  send();\n}\n{$forminit}\n  label();\n}\n");
        $write('/idevices/scrambled-list/', 'scrambled-list.js', "b;\n{$scrsave}\n  send();\n  return;\n}\n");

        \mod_exelearning\local\scorm\idevice_patch::patch($contextid, $revision);

        $form = $read('/idevices/form/', 'form.js');
        $scr  = $read('/idevices/scrambled-list/', 'scrambled-list.js');
        // SAVE guard: the exe-scorm condition is gone, leaving the bare isScorm check.
        $this->assertStringContainsString('if (data.isScorm > 0) {', $form);
        $this->assertStringNotContainsString("hasClass('exe-scorm') && data.isScorm", $form);
        $this->assertStringNotContainsString("contains('exe-scorm') && data.isScorm", $scr);
        // INIT guard (ldata.isScorm) is left untouched.
        $this->assertStringContainsString($forminit, $form);

        // Idempotent: a second run is a no-op (the guard is already gone).
        \mod_exelearning\local\scorm\idevice_patch::patch($contextid, $revision);
        $this->assertStringContainsString('if (data.isScorm > 0) {', $read('/idevices/form/', 'form.js'));
    }

    /**
     * Future-proofing canary (issue #13 / DEC-13-11): after extracting a package
     * with many iDevice types, NO served iDevice JS may still gate its score-save
     * on `body.exe-scorm`. The patch strips the two known offenders (form,
     * scrambled-list); if a future eXeLearning release ships another iDevice with
     * the same coupling — or the patch stops matching — this test fails, telling
     * the maintainer to add that guard to \mod_exelearning\local\scorm\idevice_patch::patch().
     *
     * Coverage is limited to the iDevice types present in the fixture (superelpx,
     * ~30 of the 51 iDevices, including form + scrambled-list); the plugin only
     * ever sees the iDevices an uploaded package actually contains.
     */
    public function test_no_idevice_keeps_an_exe_scorm_save_guard(): void {
        $instance = $this->create_activity(
            ['packagefilepath' => 'research/fixtures/elpx/superelpx.elpx']
        );
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $contextid = \context_module::instance($cm->id)->id;
        $revision = (int) $instance->revision;
        $fs = get_file_storage();

        // The save-guard signature: `body.exe-scorm` AND the per-attempt
        // `data.isScorm` check in one condition. The init-time guards use
        // `ldata.isScorm` (not `data`), so they do not match and are left alone.
        $signature = '~(hasClass\(\'exe-scorm\'\)|contains\(\'exe-scorm\'\))\s*&&\s*data\.isScorm\s*>\s*0~';

        $offenders = [];
        $files = $fs->get_area_files(
            $contextid,
            'mod_exelearning',
            'content',
            $revision,
            'filepath, filename',
            false
        );
        foreach ($files as $file) {
            if ($file->is_directory()) {
                continue;
            }
            $full = $file->get_filepath() . $file->get_filename();
            if (!preg_match('~/idevices/.+\.js$~', $full)) {
                continue;
            }
            if (preg_match($signature, $file->get_content())) {
                $offenders[] = $full;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'An iDevice still gates its score-save on body.exe-scorm after extraction. '
                . 'Add its save guard to \mod_exelearning\local\scorm\idevice_patch::patch() '
                . '(issue #13 / DEC-13-11): ' . implode(', ', $offenders)
        );
    }

    /**
     * The first sync stores a contenthash for each gradable iDevice and reports
     * them all as "added" (a fresh activity has no prior state).
     */
    public function test_sync_persists_contenthash(): void {
        global $DB;

        $instance = $this->create_activity();

        $rows = $DB->get_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        );
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) $row->contenthash);
        }
    }

    /**
     * Re-syncing the same package reports no changes; a stored hash that no
     * longer matches the package (simulating an in-place options edit) is
     * reported as "changed" and the stored hash is refreshed (DEC-12-01).
     */
    public function test_sync_delta_detects_edited_options(): void {
        global $DB;

        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $contextid = \context_module::instance($cm->id)->id;

        // Re-syncing the unchanged package is a no-op delta.
        $delta = exelearning_sync_grade_items($instance->id, $contextid);
        $this->assertSame(
            ['added' => 0, 'removed' => 0, 'changed' => 0, 'capped' => 0, 'unusable' => 0, 'incomplete' => 0],
            $delta
        );

        // Simulate an in-place edit: one stored hash diverges from the package.
        $target = $DB->get_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0],
            'itemnumber ASC',
            '*',
            0,
            1
        );
        $target = reset($target);
        $original = $target->contenthash;
        $DB->set_field('exelearning_grade_item', 'contenthash', 'stalehash', ['id' => $target->id]);

        $delta = exelearning_sync_grade_items($instance->id, $contextid);
        $this->assertSame(1, $delta['changed']);
        $this->assertSame(0, $delta['added']);
        $this->assertSame(0, $delta['removed']);

        // The stored hash is refreshed back to the real content hash.
        $this->assertSame(
            $original,
            $DB->get_field('exelearning_grade_item', 'contenthash', ['id' => $target->id])
        );
    }

    /**
     * Builds an .elpx on disk with one block per iDevice; see titled_manifest().
     *
     * @param array $blocks List of [objectid, idevicetype, blockName or null to omit it, page name].
     * @return string Absolute path of the .elpx file.
     */
    protected function make_titled_package(array $blocks): string {
        return $this->make_package_from_xml($this->titled_manifest($blocks));
    }

    /**
     * Builds a content.xml with one block per iDevice. Each block goes on the page
     * named by its optional fourth element ('Page 1' by default); pages keep the
     * order in which they first appear, and there is always at least one page.
     *
     * @param array $blocks List of [objectid, idevicetype, blockName or null to omit it, page name].
     * @return string The content.xml document.
     */
    protected function titled_manifest(array $blocks): string {
        $pages = ['Page 1' => []];
        foreach ($blocks as $i => $block) {
            $pages[$block[3] ?? 'Page 1'][$i] = $block;
        }
        $nav = '';
        $n = 0;
        foreach ($pages as $pagename => $pageblocks) {
            if ($pageblocks === [] && $n > 0) {
                continue;
            }
            $pageid = 'page-' . (++$n);
            $structures = '';
            foreach ($pageblocks as $i => [$objectid, $type, $title]) {
                $structures .= '<odePagStructure><odePageId>' . $pageid . '</odePageId>'
                    . '<odeBlockId>block-' . $i . '</odeBlockId>'
                    . ($title === null ? '' : '<blockName>' . htmlspecialchars($title, ENT_XML1) . '</blockName>')
                    . '<odeComponents><odeComponent><odePageId>' . $pageid . '</odePageId>'
                    . '<odeBlockId>block-' . $i . '</odeBlockId>'
                    . '<odeIdeviceId>' . htmlspecialchars($objectid, ENT_XML1) . '</odeIdeviceId>'
                    . '<odeIdeviceTypeName>' . $type . '</odeIdeviceTypeName>'
                    . '<jsonProperties>{"isScorm":1}</jsonProperties>'
                    . '</odeComponent></odeComponents></odePagStructure>';
            }
            $nav .= '<odeNavStructure><odePageId>' . $pageid . '</odePageId>'
                . '<pageName>' . htmlspecialchars($pagename, ENT_XML1) . '</pageName>'
                . '<odePagStructures>' . $structures . '</odePagStructures></odeNavStructure>';
        }
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0"><odeNavStructures>'
            . $nav . '</odeNavStructures></ode>';
    }

    /**
     * Builds an .elpx on disk from a content.xml document.
     *
     * @param string $xml The content.xml document, well-formed or not.
     * @return string Absolute path of the .elpx file.
     */
    protected function make_package_from_xml(string $xml): string {
        $stage = make_request_directory();
        file_put_contents($stage . '/content.xml', $xml);
        file_put_contents($stage . '/index.html', '<html><body></body></html>');
        $path = make_request_directory() . '/titled.elpx';
        get_file_packer('application/zip')->archive_to_pathname(
            ['content.xml' => $stage . '/content.xml', 'index.html' => $stage . '/index.html'],
            $path
        );
        return $path;
    }

    /**
     * Returns the activity's per-iDevice gradebook column names keyed by itemnumber.
     *
     * @param \stdClass $instance The exelearning instance.
     * @return array itemnumber => grade item name.
     */
    protected function gradebook_column_names(\stdClass $instance): array {
        global $DB;
        return $DB->get_records_menu('grade_items', [
            'itemmodule' => 'exelearning',
            'iteminstance' => $instance->id,
        ], 'itemnumber ASC', 'itemnumber, itemname');
    }

    /**
     * Per-iDevice gradebook columns are named after the title the author gave each
     * iDevice, not its internal type (exelearning issue 2459). Columns that would
     * still share a label on the same page (same title, or no title and same type)
     * get their stable itemnumber, and an iDevice with no usable title falls back to
     * its translated type name.
     */
    public function test_grade_item_names_use_authored_idevice_titles(): void {
        $path = $this->make_titled_package([
            ['idevice-tf-1', 'trueorfalse', 'Verdadero o falso'],
            ['idevice-tf-2', 'trueorfalse', 'Actividad: crucigrama (conceptos & evidencias)'],
            ['idevice-guess-1', 'guess', 'Same title'],
            ['idevice-guess-2', 'guess', 'Same title'],
            ['idevice-form-1', 'form', null],
            ['idevice-form-2', 'form', '   '],
        ]);

        $instance = $this->create_activity([
            'name' => 'Unit',
            'packagefilepath' => $path,
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);

        $this->assertSame([
            1 => 'Unit · Page 1 · Verdadero o falso',
            2 => 'Unit · Page 1 · Actividad: crucigrama (conceptos & evidencias)',
            3 => 'Unit · Page 1 · #3 Same title',
            4 => 'Unit · Page 1 · #4 Same title',
            5 => 'Unit · Page 1 · #5 Form',
            6 => 'Unit · Page 1 · #6 Form',
        ], $this->gradebook_column_names($instance));
    }

    /**
     * Renaming an iDevice only renames its column: the itemnumber, the objectid
     * mapping and the Moodle grade item (with its grades) stay the same, and the
     * rename is not reported as a scoring change.
     */
    public function test_renaming_idevice_title_keeps_grade_item_identity(): void {
        global $DB;
        $instance = $this->create_activity([
            'name' => 'Unit',
            'packagefilepath' => $this->make_titled_package([
                ['idevice-tf-1', 'trueorfalse', 'First title'],
                ['idevice-guess-1', 'guess', 'Guess it'],
            ]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $before = $DB->get_records_menu('exelearning_grade_item', ['exelearningid' => $instance->id], '', 'objectid, itemnumber');
        $gradeitemids = $DB->get_records_menu('grade_items', [
            'itemmodule' => 'exelearning', 'iteminstance' => $instance->id,
        ], '', 'itemnumber, id');

        $delta = $this->resync_with_package($instance, [
            ['idevice-tf-1', 'trueorfalse', 'Renamed title'],
            ['idevice-guess-1', 'guess', 'Guess it'],
        ]);

        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 0, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 0], $delta);
        $this->assertEquals(
            $before,
            $DB->get_records_menu('exelearning_grade_item', ['exelearningid' => $instance->id], '', 'objectid, itemnumber')
        );
        $this->assertEquals($gradeitemids, $DB->get_records_menu('grade_items', [
            'itemmodule' => 'exelearning', 'iteminstance' => $instance->id,
        ], '', 'itemnumber, id'));
        $names = $this->gradebook_column_names($instance);
        $this->assertSame('Unit · Page 1 · Renamed title', $names[$before['idevice-tf-1']]);
        $this->assertSame('Unit · Page 1 · Guess it', $names[$before['idevice-guess-1']]);
    }

    /**
     * Replaces the activity's package with one built by make_titled_package() and re-syncs.
     *
     * @param \stdClass $instance The exelearning instance.
     * @param array $blocks Blocks for make_titled_package().
     * @return array The sync delta.
     */
    protected function resync_with_package(\stdClass $instance, array $blocks): array {
        return $this->resync_with_xml($instance, $this->titled_manifest($blocks));
    }

    /**
     * Replaces the activity's package with one whose content.xml is $xml and re-syncs.
     *
     * @param \stdClass $instance The exelearning instance.
     * @param string $xml The content.xml document, well-formed or not.
     * @return array The sync delta.
     */
    protected function resync_with_xml(\stdClass $instance, string $xml): array {
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'mod_exelearning', 'package');
        $fs->create_file_from_pathname([
            'contextid' => $context->id, 'component' => 'mod_exelearning', 'filearea' => 'package',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'titled.elpx',
        ], $this->make_package_from_xml($xml));
        return exelearning_sync_grade_items($instance->id, $context->id);
    }

    /**
     * Many columns can share a title and a page name that are much longer than the
     * column names, without the sync taking longer for it.
     */
    public function test_sync_with_a_very_long_title(): void {
        $instance = $this->create_activity(['name' => 'Unit', 'grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);
        $long = str_repeat('word ', 800000);
        $devices = implode('', array_map(fn($i) => "<odeIdeviceId>id-$i</odeIdeviceId><odeIdeviceTypeName>form</odeIdeviceTypeName>"
            . '<jsonProperties>{"isScorm":1}</jsonProperties>', range(1, 60)));
        $xml = "<ode><odeNavStructure><odePageId>p</odePageId><pageName>$long</pageName><odePagStructure>"
            . "<blockName>$long</blockName>$devices</odePagStructure></odeNavStructure></ode>";
        $start = getrusage()['ru_utime.tv_sec'];

        $delta = $this->resync_with_xml($instance, $xml);

        $this->assertLessThan(5, getrusage()['ru_utime.tv_sec'] - $start);
        $this->assertSame(60, $delta['added']);
        $names = array_unique($this->gradebook_column_names($instance));
        $this->assertSame([\core_text::substr('Unit · ' . $long, 0, 255)], array_values($names));
    }

    /**
     * An iDevice removed from the package loses its gradebook column and its row is
     * soft-deleted. When it comes back it reuses its row and itemnumber and counts as
     * changed (its old grades may no longer fit), and a new iDevice counts as added.
     */
    public function test_sync_removes_and_restores_idevices(): void {
        global $DB;
        $kept = ['idevice-tf-1', 'trueorfalse', 'Kept'];
        $dropped = ['idevice-guess-1', 'guess', 'Dropped'];
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([$kept, $dropped]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $itemnumbers = $DB->get_records_menu(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id],
            '',
            'objectid, itemnumber'
        );
        $row = fn(string $objectid): \stdClass => $DB->get_record(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'objectid' => $objectid],
            'deleted, itemnumber',
            MUST_EXIST
        );

        $delta = $this->resync_with_package($instance, [$kept]);

        $this->assertSame(['added' => 0, 'removed' => 1, 'changed' => 0, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 0], $delta);
        $this->assertSame(1, (int) $row('idevice-guess-1')->deleted);
        $this->assertSame(0, (int) $row('idevice-tf-1')->deleted);
        $this->assertSame([(int) $itemnumbers['idevice-tf-1']], array_keys($this->gradebook_column_names($instance)));

        $delta = $this->resync_with_package($instance, [$kept, $dropped, ['idevice-form-1', 'form', 'New']]);

        $this->assertSame(['added' => 1, 'removed' => 0, 'changed' => 1, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 0], $delta);
        $this->assertSame(0, (int) $row('idevice-guess-1')->deleted);
        $this->assertSame((int) $itemnumbers['idevice-guess-1'], (int) $row('idevice-guess-1')->itemnumber);
        $this->assertCount(3, $this->gradebook_column_names($instance));
    }

    /**
     * A package that no longer has any gradable iDevice removes every per-iDevice
     * column, like any other removal: the rows are soft-deleted, not dropped.
     */
    public function test_sync_removes_every_column_when_no_idevice_is_gradable(): void {
        global $DB;
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([
                ['idevice-tf-1', 'trueorfalse', 'First'],
                ['idevice-guess-1', 'guess', 'Second'],
            ]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $this->assertCount(2, $this->gradebook_column_names($instance));

        $delta = $this->resync_with_package($instance, []);

        $this->assertSame(['added' => 0, 'removed' => 2, 'changed' => 0, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 0], $delta);
        $this->assertSame([], $this->gradebook_column_names($instance));
        $this->assertSame(2, $DB->count_records('exelearning_grade_item', ['exelearningid' => $instance->id, 'deleted' => 1]));
    }

    /**
     * A package whose content.xml cannot be read says nothing about its iDevices:
     * the sync keeps the existing columns instead of removing them.
     */
    public function test_sync_keeps_columns_when_the_package_cannot_be_read(): void {
        global $DB;
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([['idevice-tf-1', 'trueorfalse', 'First']]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $context = \context_module::instance(get_coursemodule_from_instance('exelearning', $instance->id)->id);
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'mod_exelearning', 'package');
        $fs->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_exelearning', 'filearea' => 'package',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'corrupt.elpx',
        ], 'not a zip archive');

        $delta = exelearning_sync_grade_items($instance->id, $context->id);
        // Moodle's zip packer reports the unreadable archive.
        $this->assertDebuggingCalled();

        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 0, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 1], $delta);
        $this->assertCount(1, $this->gradebook_column_names($instance));
        $this->assertSame(0, $DB->count_records('exelearning_grade_item', ['exelearningid' => $instance->id, 'deleted' => 1]));
    }

    /**
     * Two iDevices that share an id, on the same page or on different pages, cannot
     * be told apart: the tracker keys every score by the id, so one column would get
     * whichever score the browser reported last. Neither is registered, the delta
     * counts both as unusable, and the iDevices after them are still registered.
     */
    public function test_sync_does_not_register_a_repeated_idevice_id(): void {
        global $DB;
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([
                ['idevice-dup', 'trueorfalse', 'First'],
                ['idevice-dup', 'guess', 'Repeat', 'Page 2'],
                ['idevice-after', 'form', 'After'],
            ]),
            'name' => 'Unit',
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $this->assertDebuggingCalled();

        $this->assertSame(['idevice-after' => 'form'], $DB->get_records_menu(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id],
            'itemnumber ASC',
            'objectid, idevicetype'
        ));
        $this->assertSame(['Unit · Page 1 · After'], array_values($this->gradebook_column_names($instance)));

        $delta = $this->resync_with_package($instance, [
            ['idevice-dup', 'guess', 'Repeat'],
            ['idevice-dup', 'trueorfalse', 'First'],
            ['idevice-after', 'form', 'After'],
        ]);
        $this->assertDebuggingCalled();
        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 0, 'capped' => 0, 'unusable' => 2,
            'incomplete' => 0], $delta);
    }

    /**
     * A registered iDevice whose id becomes repeated loses its column like a removed
     * one, whatever the order of the repeats, and gets it back with the same
     * itemnumber once the id is unique again.
     */
    public function test_sync_removes_an_id_once_it_is_repeated_and_restores_it(): void {
        global $DB;
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([
                ['idevice-x', 'trueorfalse', 'X'],
                ['idevice-y', 'guess', 'Y'],
            ]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $itemnumber = (int) $DB->get_field('exelearning_grade_item', 'itemnumber', [
            'exelearningid' => $instance->id, 'objectid' => 'idevice-x',
        ], MUST_EXIST);

        foreach ([['guess', 'trueorfalse'], ['trueorfalse', 'guess']] as $i => [$first, $second]) {
            $delta = $this->resync_with_package($instance, [
                ['idevice-x', $first, 'X'],
                ['idevice-y', 'guess', 'Y'],
                ['idevice-x', $second, 'X again'],
            ]);
            $this->assertDebuggingCalled();
            $this->assertSame(['added' => 0, 'removed' => $i === 0 ? 1 : 0, 'changed' => 0, 'capped' => 0,
                'unusable' => 2, 'incomplete' => 0], $delta);
            $this->assertArrayNotHasKey($itemnumber, $this->gradebook_column_names($instance));
        }

        $delta = $this->resync_with_package($instance, [
            ['idevice-x', 'trueorfalse', 'X'],
            ['idevice-y', 'guess', 'Y'],
        ]);
        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 1, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 0], $delta);
        $this->assertArrayHasKey($itemnumber, $this->gradebook_column_names($instance));
        $this->assertSame(1, $DB->count_records('exelearning_grade_item', ['exelearningid' => $instance->id,
            'objectid' => 'idevice-x', 'deleted' => 0]));
    }

    /**
     * An id longer than the objectid column, or one with spaces or non-ASCII
     * characters, cannot identify a column on every database. A shortened id would
     * never match the id the tracker sends, and two ids that only differ after the
     * limit would become one. Such iDevices are not registered; an id of exactly
     * 191 characters still is.
     */
    public function test_sync_does_not_register_unusable_idevice_ids(): void {
        global $DB;
        $prefix = str_repeat('a', 191);
        $longest = str_repeat('b', 191);
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([['idevice-ok', 'guess', 'Ok']]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);

        $delta = $this->resync_with_package($instance, [
            [$prefix . '1', 'trueorfalse', 'Long 1'],
            [$prefix . '2', 'guess', 'Long 2'],
            ['idévice-1', 'form', 'Accent'],
            ['idevice 2', 'form', 'Space'],
            ['日本-3', 'form', 'Multibyte'],
            ['idevice-twice', 'form', 'Twice'],
            ['idevice-twice', 'form', 'Twice again'],
            [$longest, 'trueorfalse', 'Longest'],
            ['idevice-ok', 'guess', 'Ok'],
        ]);
        $this->assertDebuggingCalled();

        // Five ids that cannot be registered, and two iDevices sharing one.
        $this->assertSame(7, $delta['unusable']);
        $this->assertSame(['idevice-ok', $longest], $DB->get_fieldset_select(
            'exelearning_grade_item',
            'objectid',
            'exelearningid = ? ORDER BY itemnumber',
            [$instance->id]
        ));
        $this->assertCount(2, $this->gradebook_column_names($instance));
    }

    /**
     * An id that the identity rule would refuse today (here, a space and an accent)
     * but that already has a row keeps its column: the tracker sends that exact id
     * and it still matches. Only new ids of that kind are refused. Two such columns
     * stay two: neither is taken for an id the other shares.
     */
    public function test_sync_keeps_a_column_registered_before_the_identity_rule(): void {
        global $DB;
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([['idevice-ok', 'trueorfalse', 'Ok']]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        foreach (['idevice ñ1' => 5, 'idevice ñ2' => 6] as $objectid => $itemnumber) {
            $DB->insert_record('exelearning_grade_item', (object) [
                'exelearningid' => $instance->id, 'itemnumber' => $itemnumber, 'objectid' => $objectid,
                'idevicetype' => 'form', 'name' => 'Legacy ' . $itemnumber, 'grademax' => 100, 'grademin' => 0,
                'deleted' => 0, 'timecreated' => time(), 'timemodified' => time(),
            ]);
        }

        $delta = $this->resync_with_package($instance, [
            ['idevice-ok', 'trueorfalse', 'Ok'],
            ['idevice ñ1', 'form', 'Legacy 5'],
            ['idevice ñ2', 'form', 'Legacy 6'],
        ]);

        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 0, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 0], $delta);
        $deleted = $DB->get_fieldset_select(
            'exelearning_grade_item',
            'deleted',
            'exelearningid = ? AND itemnumber IN (5, 6) ORDER BY itemnumber',
            [$instance->id]
        );
        $this->assertSame([0, 0], array_map('intval', $deleted));
        $this->assertSame([1, 5, 6], array_keys($this->gradebook_column_names($instance)));
    }

    /**
     * On PostgreSQL, rows written before the identity rule may hold two ids that only
     * differ in case. Once the package keeps one of them, that one keeps its own row
     * and column, and the other is removed, instead of one taking over the other's
     * row and colliding with the unique index.
     */
    public function test_sync_prefers_the_row_with_the_exact_id(): void {
        global $DB;
        if ($DB->get_dbfamily() === 'mysql') {
            $this->markTestSkipped('MySQL and MariaDB cannot store two ids that only differ in case.');
        }
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([['idevice-ABC', 'trueorfalse', 'Upper']]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $DB->insert_record('exelearning_grade_item', (object) [
            'exelearningid' => $instance->id, 'itemnumber' => 2, 'objectid' => 'idevice-abc',
            'idevicetype' => 'trueorfalse', 'name' => 'Lower', 'grademax' => 100, 'grademin' => 0,
            'deleted' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);

        $delta = $this->resync_with_package($instance, [['idevice-abc', 'trueorfalse', 'Lower']]);

        $this->assertSame(1, $delta['removed']);
        $this->assertSame(
            ['idevice-ABC' => '1', 'idevice-abc' => '0'],
            $DB->get_records_menu('exelearning_grade_item', ['exelearningid' => $instance->id], 'itemnumber', 'objectid, deleted')
        );
        $this->assertSame([2], array_keys($this->gradebook_column_names($instance)));
    }

    /**
     * MySQL and MariaDB compare ids without case in the unique index, PostgreSQL
     * does not. Ids that only differ in case are one identity on both: within a
     * package they are repeated ids, and across packages the stored row is reused
     * (same itemnumber) and takes the new spelling, which the tracker will send.
     */
    public function test_sync_treats_ids_differing_only_in_case_as_one_identity(): void {
        global $DB;
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([
                ['idevice-ABC', 'trueorfalse', 'Upper'],
                ['idevice-Case', 'guess', 'Mixed'],
                ['idevice-case', 'guess', 'Lower'],
            ]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $this->assertDebuggingCalled();
        $before = $DB->get_records('exelearning_grade_item', ['exelearningid' => $instance->id], 'itemnumber');
        $this->assertSame(['idevice-ABC'], array_column($before, 'objectid'));

        $delta = $this->resync_with_package($instance, [['idevice-abc', 'trueorfalse', 'Upper']]);

        $this->assertSame(0, $delta['added'] + $delta['removed'] + $delta['unusable']);
        $after = $DB->get_records('exelearning_grade_item', ['exelearningid' => $instance->id], 'itemnumber');
        $this->assertSame(array_keys($before), array_keys($after));
        $this->assertSame('idevice-abc', reset($after)->objectid);
        $this->assertSame(reset($before)->itemnumber, reset($after)->itemnumber);
    }

    /**
     * A row stored before the identity rule may hold an id that the database
     * compares more loosely than the rule: MySQL and MariaDB ignore accents, and a
     * PAD SPACE collation (utf8mb4_unicode_ci, say) ignores trailing spaces. The sync
     * asks the database before inserting, so such a collision skips the new iDevice
     * instead of failing; PostgreSQL, which compares exactly, registers it.
     */
    public function test_sync_asks_the_database_before_inserting_an_id(): void {
        global $DB;
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([['idevice-kept', 'trueorfalse', 'Kept']]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        foreach (['idévice-legacy' => 7, 'idevice-pad ' => 8] as $objectid => $itemnumber) {
            $DB->insert_record('exelearning_grade_item', (object) [
                'exelearningid' => $instance->id, 'itemnumber' => $itemnumber, 'objectid' => $objectid,
                'idevicetype' => 'form', 'name' => 'Legacy', 'grademax' => 100, 'grademin' => 0,
                'deleted' => 1, 'timecreated' => time(), 'timemodified' => time(),
            ]);
        }
        // The database's own comparison, which PHP's does not reproduce.
        $clashes = count(array_filter(['idevice-legacy', 'idevice-pad'], fn($objectid) => $DB->record_exists(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'objectid' => $objectid]
        )));
        if ($DB->get_dbfamily() === 'mysql') {
            $this->assertGreaterThanOrEqual(1, $clashes, 'MySQL and MariaDB compare ids without accents');
        } else {
            $this->assertSame(0, $clashes);
        }

        $delta = $this->resync_with_package($instance, [
            ['idevice-kept', 'trueorfalse', 'Kept'],
            ['idevice-legacy', 'form', 'Legacy'],
            ['idevice-pad', 'form', 'Padded'],
            ['idevice-after', 'guess', 'After'],
        ]);

        if ($clashes > 0) {
            $this->assertDebuggingCalled();
        }
        $this->assertSame(3 - $clashes, $delta['added']);
        $this->assertSame($clashes, $delta['unusable']);
        $this->assertTrue($DB->record_exists('exelearning_grade_item', [
            'exelearningid' => $instance->id, 'objectid' => 'idevice-after', 'deleted' => 0,
        ]));
        $this->assertSame(6 - $clashes, $DB->count_records('exelearning_grade_item', [
            'exelearningid' => $instance->id,
        ]));
    }

    /**
     * Scores reach the column of the id they are reported under, exactly: numeric
     * looking ids keep their own columns, and an id that was too long to register is
     * not credited to anything, not even to a column whose id is its prefix.
     */
    public function test_tracked_scores_follow_the_exact_registered_id(): void {
        global $DB;
        $long = str_repeat('l', 200);
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([
                ['12345', 'trueorfalse', 'Number'],
                ['012345', 'guess', 'Padded'],
                ['1e3', 'form', 'Exponent'],
                [$long, 'form', 'Too long'],
                [substr($long, 0, 191), 'guess', 'Prefix'],
            ]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $this->assertDebuggingCalled();
        $items = $DB->get_records_menu('exelearning_grade_item', ['exelearningid' => $instance->id], '', 'objectid, itemnumber');
        $this->assertCount(4, $items);
        $cm = get_coursemodule_from_instance('exelearning', $instance->id, 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $instance->course], '*', MUST_EXIST);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $result = \mod_exelearning\local\track::ingest($instance, $course, $cm, $student->id, [
            'session' => 'ids',
            // The overall is recomputed from the registered ids only: (80 + 40 + 20) / 3.
            'cmi' => ['cmi.core.score.raw' => '46.67', 'cmi.core.lesson_status' => 'completed'],
            'itemscores' => [
                '12345' => ['scorepct' => 80, 'weighted' => 25],
                '012345' => ['scorepct' => 40, 'weighted' => 25],
                '1e3' => ['scorepct' => 20, 'weighted' => 25],
                $long => ['scorepct' => 100, 'weighted' => 25],
            ],
        ], false);
        $this->assertTrue($result['ok']);

        $grades = grade_get_grades($instance->course, 'mod', 'exelearning', $instance->id, $student->id);
        $grade = function (string $objectid) use ($grades, $items, $student): ?float {
            $value = $grades->items[$items[$objectid]]->grades[$student->id]->grade ?? null;
            return $value === null ? null : (float) $value;
        };
        $this->assertEqualsWithDelta(80.0, $grade('12345'), 0.001);
        $this->assertEqualsWithDelta(40.0, $grade('012345'), 0.001);
        $this->assertEqualsWithDelta(20.0, $grade('1e3'), 0.001);
        $this->assertNull($grade(substr($long, 0, 191)));
        $this->assertSame(3, $DB->count_records_select(
            'exelearning_attempt',
            'exelearningid = ? AND userid = ? AND itemnumber > 0',
            [$instance->id, $student->id]
        ));
    }

    /**
     * A content.xml that is not well-formed goes through the legacy token scan,
     * which can miss iDevices: what it finds is registered, but no column is
     * removed on its strength, and the delta reports the reading as incomplete.
     */
    public function test_sync_keeps_columns_when_content_xml_is_malformed(): void {
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([
                ['idevice-tf-1', 'trueorfalse', 'First'],
                ['idevice-guess-1', 'guess', 'Second'],
            ]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);

        $xml = $this->titled_manifest([
            ['idevice-tf-1', 'trueorfalse', 'First'],
            ['idevice-new-1', 'form', 'New'],
        ]) . '<unclosed>';
        $delta = $this->resync_with_xml($instance, $xml);
        $this->assertDebuggingCalled();

        $this->assertSame(['added' => 1, 'removed' => 0, 'changed' => 1, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 1], $delta);
        $this->assertCount(3, $this->gradebook_column_names($instance));
    }

    /**
     * A content.xml that cannot be a manifest (rejected for declaring entities,
     * with no page, or broken without starting as an ODE manifest) gives no reading
     * at all: nothing is added from its raw text and nothing is removed.
     *
     * @dataProvider unusable_manifest_provider
     * @param string $xml The content.xml document.
     */
    public function test_sync_ignores_a_manifest_it_cannot_trust(string $xml): void {
        global $DB;
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([['idevice-tf-1', 'trueorfalse', 'First']]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);

        $delta = $this->resync_with_xml($instance, $xml);
        $this->assertDebuggingCalled();

        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 0, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 1], $delta);
        $this->assertCount(1, $this->gradebook_column_names($instance));
        $this->assertSame(['idevice-tf-1'], $DB->get_fieldset_select(
            'exelearning_grade_item',
            'objectid',
            'exelearningid = ? AND deleted = 0',
            [$instance->id]
        ));
    }

    /**
     * Manifests that sync must not read.
     *
     * @return array
     */
    public static function unusable_manifest_provider(): array {
        $entities = '<?xml version="1.0"?><!DOCTYPE ode [<!ENTITY x "y">]>'
            . '<ode><odeNavStructures><odeNavStructure><odePageId>page-1</odePageId>'
            . '<odeIdeviceId>idevice-new-1</odeIdeviceId><odeIdeviceTypeName>form</odeIdeviceTypeName>'
            . '<jsonProperties>{"isScorm":1}</jsonProperties></odeNavStructure></odeNavStructures></ode>';
        return [
            'internal entities' => [$entities],
            'no page' => ['<ode/>'],
            'not an ode root' => ['<html><odePageId>page-1</odePageId></html>'],
            'page id outside the navigation structure' => [
                '<ode><odeProperties><odePageId>page-1</odePageId></odeProperties></ode>',
            ],
            'broken, with an internal subset' => [str_replace('</ode>', '', $entities)],
            'broken, not an ode root' => ['<html><odeNavStructure><odePageId>page-1</odePageId>'
                . '<odeIdeviceId>idevice-new-1</odeIdeviceId><odeIdeviceTypeName>form</odeIdeviceTypeName>'
                . '<jsonProperties>{"isScorm":1}</jsonProperties></odeNavStructure>'],
        ];
    }

    /**
     * When the package cannot be read, the grading model still decides which
     * columns the kept rows have: switching to OVERALL hides them, and switching
     * back to PER-ITEM restores them under their stored names.
     */
    public function test_grading_model_applies_to_kept_columns_when_detection_fails(): void {
        global $DB;
        $instance = $this->create_activity([
            'name' => 'Unit',
            'packagefilepath' => $this->make_titled_package([
                ['idevice-tf-1', 'trueorfalse', 'First'],
                ['idevice-guess-1', 'guess', 'Second'],
            ]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $names = $this->gradebook_column_names($instance);

        $this->resync_with_xml($instance, '<ode/>');
        $this->assertDebuggingCalled();
        $DB->set_field('exelearning', 'grademodel', EXELEARNING_GRADEMODEL_OVERALL, ['id' => $instance->id]);
        exelearning_sync_grade_items($instance->id);
        $this->assertDebuggingCalled();
        $this->assertSame([0 => 'Unit'], $this->gradebook_column_names($instance));

        $DB->set_field('exelearning', 'grademodel', EXELEARNING_GRADEMODEL_PERITEM, ['id' => $instance->id]);
        exelearning_sync_grade_items($instance->id);
        $this->assertDebuggingCalled();
        $this->assertSame($names, $this->gradebook_column_names($instance));
    }

    /**
     * A duplicate gradebook item makes core return GRADE_UPDATE_MULTIPLE without throwing.
     */
    public function test_failed_grade_update_leaves_revision_unmarked(): void {
        global $DB;
        $this->preventResetByRollback();
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package([['first', 'trueorfalse', 'First']]),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $conditions = ['itemmodule' => 'exelearning', 'iteminstance' => $instance->id, 'itemnumber' => 1];
        $duplicate = $DB->get_record('grade_items', $conditions, '*', MUST_EXIST);
        unset($duplicate->id);
        $DB->insert_record('grade_items', $duplicate);
        $DB->set_field('exelearning', 'gradesyncrev', 0, ['id' => $instance->id]);
        $DB->set_field('exelearning', 'gradeenabled', 0, ['id' => $instance->id]);

        try {
            exelearning_sync_grade_items($instance->id);
            $this->fail('A failed deletion must abort the sync');
        } catch (\moodle_exception $error) {
            // A moodle_exception, so core add_moduleinfo() undoes a half-created activity.
            $this->assertSame('grade_update() returned ' . GRADE_UPDATE_MULTIPLE, $error->debuginfo);
        }
        $this->assertDebuggingCalled('Found more than one grade item');
        $this->assertSame(0, (int) $DB->get_field('exelearning', 'gradesyncrev', ['id' => $instance->id]));
        $this->assertSame(0, (int) $DB->get_field('exelearning_grade_item', 'deleted', ['exelearningid' => $instance->id]));
    }

    /**
     * An ungraded activity is marked as scanned too, so the view.php self-heal does
     * not take the package lock and run a sync on every visit.
     */
    public function test_sync_marks_an_ungraded_activity_as_scanned(): void {
        global $DB;
        $instance = $this->create_activity(['gradeenabled' => 0]);

        $this->assertSame(
            max((int) $instance->revision, 1),
            (int) $DB->get_field('exelearning', 'gradesyncrev', ['id' => $instance->id])
        );
        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 0, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 0], exelearning_sync_grade_items($instance->id));
    }

    /**
     * A revision whose package is not stored yet is left unmarked, so a later view or
     * save syncs it once the file is there.
     */
    public function test_sync_leaves_a_revision_without_package_unscanned(): void {
        global $DB;
        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        get_file_storage()->delete_area_files(\context_module::instance($cm->id)->id, 'mod_exelearning', 'package');
        $DB->set_field('exelearning', 'gradesyncrev', 0, ['id' => $instance->id]);

        exelearning_sync_grade_items($instance->id);

        $this->assertSame(0, (int) $DB->get_field('exelearning', 'gradesyncrev', ['id' => $instance->id]));
    }

    /**
     * A page id longer than its column is cut to the column width instead of making
     * the sync fail.
     */
    public function test_sync_clamps_an_overlong_page_id(): void {
        global $DB;
        $page = 'q' . str_repeat('p', 299);
        $xml = str_replace('page-1', $page, $this->titled_manifest([['idevice-tf-1', 'trueorfalse', 'Long page']]));

        $instance = $this->create_activity([
            'packagefilepath' => $this->make_package_from_xml($xml),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);

        $this->assertSame(
            [substr($page, 0, 191)],
            $DB->get_fieldset_select('exelearning_grade_item', 'pageid', 'exelearningid = ?', [$instance->id])
        );
    }

    /**
     * Syncing the same package again changes nothing: no delta, the same grade item
     * rows and the same gradebook columns.
     */
    public function test_repeated_sync_changes_nothing(): void {
        global $DB;
        $blocks = [
            ['idevice-tf-1', 'trueorfalse', 'Same'],
            ['idevice-guess-1', 'guess', 'Same'],
            ['idevice-form-1', 'form', null, 'Page 2'],
        ];
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package($blocks),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $snapshot = fn(): array => [
            $DB->get_records(
                'exelearning_grade_item',
                ['exelearningid' => $instance->id],
                'itemnumber',
                'id, itemnumber, objectid, pageid, idevicetype, name, deleted, contenthash'
            ),
            $DB->get_records(
                'grade_items',
                ['itemmodule' => 'exelearning', 'iteminstance' => $instance->id],
                'itemnumber',
                'id, itemnumber, itemname, hidden, grademax, grademin, categoryid'
            ),
        ];
        $before = $snapshot();

        $delta = $this->resync_with_package($instance, $blocks);

        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 0, 'capped' => 0, 'unusable' => 0,
            'incomplete' => 0], $delta);
        $this->assertEquals($before, $snapshot());
    }

    /**
     * Learners' attempts survive a package that drops every gradable iDevice: the
     * columns go, the attempt history stays, and the teacher is warned with a link
     * to the attempts report. The iDevices come back with their itemnumbers.
     */
    public function test_attempts_survive_removing_every_gradable_idevice(): void {
        global $DB;
        $blocks = [
            ['idevice-tf-1', 'trueorfalse', 'First'],
            ['idevice-guess-1', 'guess', 'Second'],
        ];
        $instance = $this->create_activity([
            'packagefilepath' => $this->make_titled_package($blocks),
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
        ]);
        $items = $DB->get_records_menu('exelearning_grade_item', ['exelearningid' => $instance->id], '', 'objectid, itemnumber');
        $cm = get_coursemodule_from_instance('exelearning', $instance->id, 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $instance->course], '*', MUST_EXIST);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        \mod_exelearning\local\track::ingest($instance, $course, $cm, $student->id, [
            'session' => 'before',
            'cmi' => ['cmi.core.score.raw' => '60', 'cmi.core.lesson_status' => 'completed'],
            'itemscores' => [
                'idevice-tf-1' => ['scorepct' => 100, 'weighted' => 50],
                'idevice-guess-1' => ['scorepct' => 20, 'weighted' => 50],
            ],
        ], false);
        $attempts = $DB->get_records('exelearning_attempt', ['exelearningid' => $instance->id], 'id');
        $this->assertCount(3, $attempts);

        $delta = $this->resync_with_package($instance, []);
        \core\notification::fetch();
        exelearning_warn_if_grades_stale($instance->id, $delta, $cm->id);
        $notices = \core\notification::fetch();

        $this->assertSame(2, $delta['removed']);
        $this->assertSame([], $this->gradebook_column_names($instance));
        $this->assertEquals($attempts, $DB->get_records('exelearning_attempt', ['exelearningid' => $instance->id], 'id'));
        $this->assertCount(1, $notices);
        $report = new \moodle_url('/mod/exelearning/report.php', ['id' => $cm->id]);
        $this->assertSame(
            get_string('gradesetchangedwarning', 'mod_exelearning') . ' '
                . \html_writer::link($report, get_string('attemptsreport', 'mod_exelearning')),
            $notices[0]->get_message()
        );

        $delta = $this->resync_with_package($instance, $blocks);
        $this->assertSame(2, $delta['changed']);
        $this->assertSame(array_map('intval', array_values($items)), array_keys($this->gradebook_column_names($instance)));
    }

    /**
     * The overall column of an OVERALL activity is named after the activity without
     * its markup and carries the activity's grade to pass.
     */
    public function test_overall_column_name_and_grade_to_pass(): void {
        global $DB;
        $instance = $this->create_activity([
            'name' => '<b>Unit</b> <script>alert(1)</script>one',
            'grademodel' => EXELEARNING_GRADEMODEL_OVERALL,
            'gradepass' => 40,
        ]);

        $overall = $DB->get_record('grade_items', [
            'itemmodule' => 'exelearning', 'iteminstance' => $instance->id, 'itemnumber' => 0,
        ], '*', MUST_EXIST);
        $this->assertSame('Unit alert(1)one', $overall->itemname);
        $this->assertEqualsWithDelta(40.0, (float) $overall->gradepass, 0.0001);
    }

    /**
     * Teacher notices for an unreliable reading: one for an incomplete content.xml
     * and one counting the iDevices with unusable ids; nothing otherwise.
     */
    public function test_warn_about_detection(): void {
        $this->create_activity();
        $warn = function (array $delta): array {
            \core\notification::fetch();
            \mod_exelearning\grades\grade_sync::warn_about_detection($delta);
            return array_map(fn($n) => $n->get_message(), \core\notification::fetch());
        };

        $this->assertSame([], $warn(['unusable' => 0, 'incomplete' => 0]));
        $this->assertSame([get_string('gradesyncincomplete', 'mod_exelearning')], $warn(['incomplete' => 1]));
        $this->assertSame([get_string('gradeitemidsunusable', 'mod_exelearning', 3)], $warn(['unusable' => 3]));
    }

    /**
     * Two activities built from the same package (so with the same iDevice ids)
     * each get their own grade item rows. Syncing a changed package into one,
     * moving its items to a grade category, or switching its grading off leaves
     * the other untouched: its grade item rows, gradebook columns and category,
     * and its scan marker.
     */
    public function test_grade_item_changes_stay_within_their_activity(): void {
        global $DB;
        $first = $this->create_activity();
        $second = $this->getDataGenerator()->get_plugin_generator('mod_exelearning')
            ->create_instance(['course' => $first->course]);
        $category = $this->getDataGenerator()->create_grade_category(['courseid' => $first->course]);
        $DB->set_field('exelearning', 'gradesyncrev', 99, ['id' => $second->id]);
        $columns = fn(\stdClass $instance): array => $DB->get_records('grade_items', [
            'itemmodule' => 'exelearning', 'iteminstance' => $instance->id,
        ], 'itemnumber', 'itemnumber, itemname, categoryid');
        $snapshot = fn(): array => [
            $DB->get_records('exelearning_grade_item', ['exelearningid' => $second->id], 'id'),
            $columns($second),
            $DB->get_field('exelearning', 'gradesyncrev', ['id' => $second->id]),
        ];
        $before = $snapshot();
        $this->assertCount(2, $before[0]);
        $this->assertCount(2, $before[1]);

        $this->resync_with_package($first, [['idevice-other', 'trueorfalse', 'Only in the first']]);
        $first->gradecat = $category->id;
        \mod_exelearning\grades\grade_item_manager::apply_category($first);
        $this->assertSame([(int) $category->id], array_map('intval', array_unique(array_column($columns($first), 'categoryid'))));
        \mod_exelearning\grades\grade_item_manager::remove_all($first);

        $this->assertEquals($before, $snapshot());
    }

    /**
     * Each sync records max(revision, 1) as the scanned revision, which the view.php
     * self-heal compares to decide whether to rescan the package; a programmatic
     * upload with revision 0 still counts as scanned.
     */
    public function test_sync_records_the_scanned_revision(): void {
        global $DB;
        $instance = $this->create_activity();

        foreach ([0 => 1, 1 => 1, 7 => 7] as $revision => $expected) {
            $DB->update_record('exelearning', (object) [
                'id' => $instance->id, 'revision' => $revision, 'gradesyncrev' => 0,
            ]);
            exelearning_sync_grade_items($instance->id);
            $this->assertSame(
                $expected,
                (int) $DB->get_field('exelearning', 'gradesyncrev', ['id' => $instance->id]),
                "revision $revision"
            );
        }
    }

    /**
     * activity_has_attempts() reflects the presence of attempt rows.
     */
    public function test_activity_has_attempts(): void {
        global $DB;

        $instance = $this->create_activity();

        $this->assertFalse(
            \mod_exelearning\local\attempts::activity_has_attempts($instance->id)
        );

        $DB->insert_record('exelearning_attempt', (object) [
            'exelearningid' => $instance->id,
            'userid'        => 2,
            'attempt'       => 1,
            'itemnumber'    => 1,
            'rawscore'      => 50,
            'maxscore'      => 100,
            'scaledscore'   => 0.5,
            'status'        => 'completed',
            'sessiontoken'  => 'tok',
            'timecreated'   => time(),
            'timemodified'  => time(),
        ]);

        $this->assertTrue(
            \mod_exelearning\local\attempts::activity_has_attempts($instance->id)
        );
    }

    /**
     * The stale-grades warning is queued only when the gradable set changed AND
     * attempts exist; otherwise nothing is shown.
     */
    public function test_warn_if_grades_stale(): void {
        global $DB;

        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);

        $nochange = ['added' => 0, 'removed' => 0, 'changed' => 0];
        $changed  = ['added' => 0, 'removed' => 0, 'changed' => 1];

        // No attempts yet: even a real change is silent.
        \core\notification::fetch();
        exelearning_warn_if_grades_stale($instance->id, $changed, $cm->id);
        $this->assertCount(0, \core\notification::fetch());

        // With an attempt present, a change warns; no change stays silent.
        $DB->insert_record('exelearning_attempt', (object) [
            'exelearningid' => $instance->id,
            'userid'        => 2,
            'attempt'       => 1,
            'itemnumber'    => 1,
            'rawscore'      => 50,
            'maxscore'      => 100,
            'scaledscore'   => 0.5,
            'status'        => 'completed',
            'sessiontoken'  => 'tok',
            'timecreated'   => time(),
            'timemodified'  => time(),
        ]);

        \core\notification::fetch();
        exelearning_warn_if_grades_stale($instance->id, $nochange, $cm->id);
        $this->assertCount(0, \core\notification::fetch());

        exelearning_warn_if_grades_stale($instance->id, $changed, $cm->id);
        $this->assertCount(1, \core\notification::fetch());
    }

    /**
     * The grade-item cap warning is queued only when sync dropped iDevices over the
     * gradeitems::MAX_ITEMNUMBER cap; a zero "capped" count stays silent.
     */
    public function test_warn_if_grade_items_capped(): void {
        $this->create_activity();

        // No overflow: silent.
        \core\notification::fetch();
        exelearning_warn_if_grade_items_capped(['capped' => 0, 'unusable' => 0, 'incomplete' => 0]);
        $this->assertCount(0, \core\notification::fetch());

        // Overflow: exactly one warning.
        \core\notification::fetch();
        exelearning_warn_if_grade_items_capped(['capped' => 3, 'unusable' => 0, 'incomplete' => 0]);
        $this->assertCount(1, \core\notification::fetch());
    }

    /**
     * sync() reports the number of gradable iDevices it could not register because
     * the package exceeds gradeitems::MAX_ITEMNUMBER, and registers none beyond the cap.
     */
    public function test_sync_caps_grade_items(): void {
        global $DB;

        $instance = $this->create_activity();
        $max = \mod_exelearning\grades\gradeitems::MAX_ITEMNUMBER;

        // Drop the registered fixture iDevices so they re-detect as new on the next
        // sync, and seed a filler row at the cap so MAX(itemnumber) == MAX_ITEMNUMBER.
        $DB->delete_records('exelearning_grade_item', ['exelearningid' => $instance->id]);
        $DB->insert_record('exelearning_grade_item', (object) [
            'exelearningid' => $instance->id,
            'itemnumber'    => $max,
            'objectid'      => 'filler-cap',
            'pageid'        => null,
            'idevicetype'   => 'filler',
            'name'          => 'filler',
            'grademax'      => 100,
            'grademin'      => 0,
            'deleted'       => 0,
            'contenthash'   => null,
            'timecreated'   => time(),
            'timemodified'  => time(),
        ]);

        $delta = exelearning_sync_grade_items($instance->id);

        // The cap emits a developer-level debugging() once; acknowledge it.
        $this->assertDebuggingCalled();
        // The default fixture has exactly two gradable iDevices, both pushed over the
        // cap by the filler, so the dropped count is deterministic.
        $this->assertSame(2, $delta['capped']);
        // No grade item is registered beyond the cap.
        $this->assertSame(0, $DB->count_records_select(
            'exelearning_grade_item',
            'exelearningid = ? AND itemnumber > ?',
            [$instance->id, $max]
        ));
    }

    /**
     * Gradebook deep-link (issue #13 #4, DEC-13-02): \mod_exelearning\local\urls::grade_item_view_url()
     * maps an itemnumber to its iDevice objectid so grade.php can forward the click
     * straight to that iDevice; itemnumber 0 and unknown numbers fall back to the
     * activity front page.
     */
    public function test_grade_item_view_url_deeplinks_by_itemnumber(): void {
        global $DB;

        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);

        // The overall grade (itemnumber 0) links to the front page, no deep link.
        $overall = \mod_exelearning\local\urls::grade_item_view_url($instance, (int) $cm->id, 0);
        $this->assertArrayNotHasKey('idevice', $overall->params());
        $this->assertSame((string) $cm->id, (string) $overall->params()['id']);

        // A per-iDevice grade item carries that iDevice's stable objectid.
        $objectid = $DB->get_field('exelearning_grade_item', 'objectid', [
            'exelearningid' => $instance->id,
            'itemnumber'    => 1,
            'deleted'       => 0,
        ]);
        $this->assertNotEmpty($objectid);
        $deeplink = \mod_exelearning\local\urls::grade_item_view_url($instance, (int) $cm->id, 1);
        $this->assertSame($objectid, $deeplink->params()['idevice']);

        // An unknown itemnumber degrades gracefully to the front page.
        $unknown = \mod_exelearning\local\urls::grade_item_view_url($instance, (int) $cm->id, 99);
        $this->assertArrayNotHasKey('idevice', $unknown->params());
    }

    /**
     * Builds a stored ZIP file from a map of [entry name => content].
     *
     * @param array $entries Map of in-archive path => file content.
     * @param string $filename Stored file name (extension drives the upload type).
     * @return \stored_file
     */
    protected function make_zip_storedfile(array $entries, string $filename = 'pkg.zip'): \stored_file {
        $stage = make_request_directory();
        $paths = [];
        foreach ($entries as $name => $content) {
            $full = $stage . '/' . $name;
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0777, true);
            }
            file_put_contents($full, $content);
            $paths[$name] = $full;
        }
        $packer = get_file_packer('application/zip');
        $zip = make_request_directory() . '/' . $filename;
        $packer->archive_to_pathname($paths, $zip);

        $context = \context_system::instance();
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'mod_exelearning', 'packagetest');
        return $fs->create_file_from_pathname(
            [
                'contextid' => $context->id,
                'component' => 'mod_exelearning',
                'filearea'  => 'packagetest',
                'itemid'    => 0,
                'filepath'  => '/',
                'filename'  => $filename,
            ],
            $zip
        );
    }

    /**
     * exelearning_package_has_content_xml() recognises a real package and rejects a
     * plain .zip that does not contain content.xml (issue #13, DEC-16-01).
     */
    public function test_package_has_content_xml(): void {
        $this->resetAfterTest();

        $valid = $this->make_zip_storedfile(['content.xml' => '<ode/>', 'index.html' => '<html></html>']);
        $this->assertTrue(exelearning_package_has_content_xml($valid));

        $invalid = $this->make_zip_storedfile(['index.html' => '<html></html>', 'photo.txt' => 'x']);
        $this->assertFalse(exelearning_package_has_content_xml($invalid));
    }

    /**
     * A .zip package that contains content.xml is extracted and its gradable
     * iDevices detected exactly like an .elpx (issue #13, DEC-16-01).
     */
    public function test_zip_package_detected_like_elpx(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $contentxml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">' . "\n"
            . '<odeNavStructure>' . "\n"
            . '<odePageId>p1</odePageId><pageName>Page</pageName>' . "\n"
            . '<odePageId>p1</odePageId>' . "\n"
            . '<odeIdeviceId>idevice-tf-zip</odeIdeviceId>' . "\n"
            . '<odeIdeviceTypeName>trueorfalse</odeIdeviceTypeName>' . "\n"
            . '<jsonProperties>{"isScorm":1}</jsonProperties>' . "\n"
            . '</odeNavStructure>' . "\n</ode>\n";
        $stage = make_request_directory();
        file_put_contents($stage . '/content.xml', $contentxml);
        file_put_contents($stage . '/index.html', '<html><body>x</body></html>');
        $packer = get_file_packer('application/zip');
        $zip = make_request_directory() . '/pkg.zip';
        $packer->archive_to_pathname(
            ['content.xml' => $stage . '/content.xml', 'index.html' => $stage . '/index.html'],
            $zip
        );

        $course = $this->getDataGenerator()->create_course();
        /** @var \mod_exelearning_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_exelearning');
        $instance = $generator->create_instance(['course' => $course->id, 'packagefilepath' => $zip]);

        $rows = $DB->get_records('exelearning_grade_item', ['exelearningid' => $instance->id, 'deleted' => 0]);
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $this->assertSame('trueorfalse', $row->idevicetype);
        $this->assertSame('idevice-tf-zip', $row->objectid);
    }

    /**
     * Master grading switch off (DEC-13-07): no grade items are registered even when
     * the package has gradable iDevices, and no overall grade item exists.
     */
    public function test_gradeenabled_off_creates_no_grade_items(): void {
        global $DB;

        $instance = $this->create_activity(['gradeenabled' => 0]);

        $this->assertSame(0, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        ));
        $overall = grade_item::fetch([
            'itemtype'     => 'mod',
            'itemmodule'   => 'exelearning',
            'iteminstance' => $instance->id,
            'itemnumber'   => 0,
            'courseid'     => $instance->course,
        ]);
        $this->assertFalse($overall);
    }

    /**
     * Toggling grading off on an activity that already has grade items soft-deletes
     * them (deleted=1, columns removed) while preserving attempt history (DEC-13-07).
     */
    public function test_gradeenabled_toggle_off_softdeletes_and_preserves_attempts(): void {
        global $DB;

        $instance = $this->create_activity();
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $contextid = \context_module::instance($cm->id)->id;
        $this->assertSame(2, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        ));

        // Seed an attempt to prove it survives the switch-off.
        $DB->insert_record('exelearning_attempt', (object) [
            'exelearningid' => $instance->id,
            'userid'        => 2,
            'attempt'       => 1,
            'itemnumber'    => 1,
            'rawscore'      => 50,
            'maxscore'      => 100,
            'scaledscore'   => 0.5,
            'status'        => 'completed',
            'sessiontoken'  => 'tok',
            'timecreated'   => time(),
            'timemodified'  => time(),
        ]);

        // Disable grading and re-sync.
        $DB->set_field('exelearning', 'gradeenabled', 0, ['id' => $instance->id]);
        exelearning_sync_grade_items($instance->id, $contextid);

        $this->assertSame(0, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        ));
        $this->assertGreaterThan(0, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 1]
        ));
        $this->assertSame(1, $DB->count_records(
            'exelearning_attempt',
            ['exelearningid' => $instance->id]
        ));
    }

    /**
     * The gradebook "grade analysis" destination is role-based (issue #13 #4,
     * DEC-13-06): a teacher/grader lands on the attempts report; a student is
     * deep-linked to the specific iDevice in the content.
     */
    public function test_grade_analysis_url_role_based(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        /** @var \mod_exelearning_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_exelearning');
        $instance = $generator->create_instance(['course' => $course->id]);
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $context = \context_module::instance($cm->id);

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        // Teacher (has viewreport) -> attempts report. Without a userid the report
        // carries no user filter.
        $this->setUser($teacher);
        $teacherurl = exelearning_grade_analysis_url($instance, (int) $cm->id, 1, $context);
        $this->assertStringContainsString('/mod/exelearning/report.php', $teacherurl->out(false));
        $this->assertArrayNotHasKey('userid', $teacherurl->params());

        // With a userid (forwarded by the gradebook "grade analysis" link), the
        // teacher is deep-linked to that student's attempts (DEC-13-06).
        $teacheruseridurl = exelearning_grade_analysis_url($instance, (int) $cm->id, 1, $context, (int) $student->id);
        $this->assertStringContainsString('/mod/exelearning/report.php', $teacheruseridurl->out(false));
        $this->assertEquals($student->id, $teacheruseridurl->params()['userid']);

        // Student -> the iDevice in the content (userid is ignored for students).
        $this->setUser($student);
        $studenturl = exelearning_grade_analysis_url($instance, (int) $cm->id, 1, $context, (int) $student->id);
        $this->assertStringContainsString('/mod/exelearning/view.php', $studenturl->out(false));
        $this->assertArrayNotHasKey('userid', $studenturl->params());
        $objectid = $DB->get_field('exelearning_grade_item', 'objectid', [
            'exelearningid' => $instance->id,
            'itemnumber'    => 1,
            'deleted'       => 0,
        ]);
        $this->assertSame($objectid, $studenturl->params()['idevice']);
    }
}
