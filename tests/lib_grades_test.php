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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/exelearning/lib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Tests for lib.php grade helpers.
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::exelearning_relax_completion_grade_errors
 * @covers     ::exelearning_apply_grade_category
 * @covers     \mod_exelearning\grades\grade_sync
 * @covers     \mod_exelearning\grades\grade_item_manager
 * @covers     \mod_exelearning\grades\completion_validator
 */
final class lib_grades_test extends advanced_testcase {
    /**
     * \mod_exelearning\grades\grade_item_manager::format_name() composes "name · [page ·] type" and clamps
     * the result to the 255-char column width.
     */
    public function test_grade_item_name_format_and_clamp(): void {
        $instance = (object) ['name' => 'My Activity'];

        // With a page name: "name · page · type".
        $withpage = (object) ['idevicetype' => 'trueorfalse', 'pagename' => 'Page 1'];
        $this->assertSame(
            'My Activity · Page 1 · True or false',
            \mod_exelearning\grades\grade_item_manager::format_name($instance, $withpage)
        );

        // Without a page name: "name · type".
        $nopage = (object) ['idevicetype' => 'guess', 'pagename' => ''];
        $this->assertSame('My Activity · Guess', \mod_exelearning\grades\grade_item_manager::format_name($instance, $nopage));

        // An over-long composed name is clamped to 255 characters.
        $long = (object) ['name' => str_repeat('x', 300)];
        $clamped = \mod_exelearning\grades\grade_item_manager::format_name(
            $long,
            (object) ['idevicetype' => 't', 'pagename' => '']
        );
        $this->assertSame(255, \core_text::strlen($clamped));
    }

    /**
     * \mod_exelearning\grades\grade_item_manager::remove_all() soft-deletes every registered item.
     */
    public function test_remove_all_grade_items(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_exelearning')
            ->create_instance(['course' => $course->id]);

        // The default fixture registers two gradable iDevices.
        $this->assertSame(2, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        ));

        \mod_exelearning\grades\grade_item_manager::remove_all($instance);

        $this->assertSame(0, $DB->count_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id, 'deleted' => 0]
        ));
    }

    /**
     * exelearning_relax_completion_grade_errors() clears core's completion-grade
     * rejection only when the targeted item is a registered gradebook column.
     */
    public function test_relax_completion_grade_errors(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_exelearning')
            ->create_instance(['course' => $course->id, 'grademodel' => 1]);

        $errors = ['completionpassgrade' => 'core rejected it'];

        // Targeting a registered per-iDevice item (1) in PERITEM clears the error.
        $relaxed = exelearning_relax_completion_grade_errors(
            $errors,
            ['completiongradeitemnumber' => 1, 'grademodel' => 1],
            $instance->id
        );
        $this->assertArrayNotHasKey('completionpassgrade', $relaxed);

        // Targeting an unregistered item keeps the error.
        $kept = exelearning_relax_completion_grade_errors(
            $errors,
            ['completiongradeitemnumber' => 99, 'grademodel' => 1],
            $instance->id
        );
        $this->assertArrayHasKey('completionpassgrade', $kept);
    }

    /**
     * The real activity form, not only its helper: core rejects completion on a
     * per-iDevice item, the plugin accepts it while that item is a gradebook column,
     * and keeps core's error when the same submission switches grading off or picks
     * an item that is not registered.
     */
    public function test_mod_form_validation_of_completion_by_grade(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/exelearning/mod_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_exelearning')
            ->create_instance(['course' => $course->id, 'grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);
        $cm = get_coursemodule_from_instance('exelearning', $instance->id, 0, false, MUST_EXIST);
        [$cm, , , $current, $section] = get_moduleinfo_data($cm, $course);
        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['update' => $cm->id]);
        $form = new \mod_exelearning_mod_form($current, $section->section, $cm, $course);
        $submit = fn(array $changes): array => $form->validation(array_merge((array) $current, [
            // As the browser posts it when no restriction is set.
            'availabilityconditionsjson' => '',
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionusegrade' => 1,
            'completionpassgrade' => 0,
            'completiongradeitemnumber' => '1',
            'gradeenabled' => '1',
            'grademodel' => (string) EXELEARNING_GRADEMODEL_PERITEM,
        ], $changes), []);

        $this->assertArrayNotHasKey('completionpassgrade', $submit([]));
        $this->assertArrayHasKey('completionpassgrade', $submit(['gradeenabled' => '0']));
        $this->assertArrayHasKey('completionpassgrade', $submit(['completiongradeitemnumber' => '99']));
        $this->assertArrayHasKey('completionpassgrade', $submit([
            'grademodel' => (string) EXELEARNING_GRADEMODEL_OVERALL,
        ]));
    }

    /**
     * The completion-grade relaxation behaves on real form submissions: values
     * arrive as strings, the overall item is a column only in OVERALL mode, no
     * item is one when grading is switched off, a brand-new activity (id 0) cannot
     * borrow another activity's registered item, and the other validation errors
     * are always returned untouched.
     */
    public function test_relax_completion_grade_errors_form_submissions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_exelearning');
        $peritem = $generator->create_instance(['course' => $course->id, 'grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);
        $overall = $generator->create_instance(['course' => $course->id, 'grademodel' => EXELEARNING_GRADEMODEL_OVERALL]);

        $errors = ['name' => 'required', 'completionpassgrade' => 'core rejected it'];

        // OVERALL mode, overall item (0), as the form posts it: cleared.
        $relaxed = exelearning_relax_completion_grade_errors(
            $errors,
            ['completiongradeitemnumber' => '0', 'grademodel' => (string) EXELEARNING_GRADEMODEL_OVERALL],
            $overall->id
        );
        $this->assertSame(['name' => 'required'], $relaxed);

        // PERITEM mode with string values: a registered item is cleared too.
        $relaxed = exelearning_relax_completion_grade_errors(
            $errors,
            ['completiongradeitemnumber' => '1', 'grademodel' => (string) EXELEARNING_GRADEMODEL_PERITEM],
            $peritem->id
        );
        $this->assertSame(['name' => 'required'], $relaxed);

        // The overall item has no column in PERITEM mode: kept, with the rest.
        $kept = exelearning_relax_completion_grade_errors(
            $errors,
            ['completiongradeitemnumber' => '0', 'grademodel' => (string) EXELEARNING_GRADEMODEL_PERITEM],
            $peritem->id
        );
        $this->assertSame($errors, $kept);

        // With "Require passing grade" on, nothing is relaxed or dropped.
        $kept = exelearning_relax_completion_grade_errors(
            $errors,
            [
                'completiongradeitemnumber' => '1',
                'grademodel' => (string) EXELEARNING_GRADEMODEL_PERITEM,
                'completionpassgrade' => '1',
            ],
            $peritem->id
        );
        $this->assertSame($errors, $kept);

        // Grading switched off in the same submission: the browser does not post the
        // disabled grademodel, and saving removes every column, so nothing is relaxed.
        $kept = exelearning_relax_completion_grade_errors(
            $errors,
            ['completiongradeitemnumber' => '1', 'gradeenabled' => '0'],
            $peritem->id
        );
        $this->assertSame($errors, $kept);

        // A new activity has no items yet; item 1 of another activity does not count.
        $kept = exelearning_relax_completion_grade_errors(
            $errors,
            ['completiongradeitemnumber' => '1', 'grademodel' => (string) EXELEARNING_GRADEMODEL_PERITEM],
            0
        );
        $this->assertSame($errors, $kept);
    }

    /**
     * exelearning_apply_grade_category() re-parents every grade item under the
     * configured grade category.
     */
    public function test_apply_grade_category(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_exelearning')
            ->create_instance(['course' => $course->id]);

        $category = new \grade_category(['courseid' => $course->id, 'fullname' => 'Cat'], false);
        $categoryid = (int) $category->insert();
        $instance->gradecat = $categoryid;

        exelearning_apply_grade_category($instance);

        $items = \grade_item::fetch_all([
            'itemtype'     => 'mod',
            'itemmodule'   => 'exelearning',
            'iteminstance' => $instance->id,
            'courseid'     => $course->id,
        ]);
        $this->assertNotEmpty($items);
        foreach ($items as $item) {
            $this->assertSame($categoryid, (int) $item->categoryid);
        }
    }
}
