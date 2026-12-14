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
use mod_exelearning\local\attempts;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/exelearning/lib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Unit tests for the gradebook columns model (DEC-0-08) and grade recalculation.
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::exelearning_recalculate_user_grades
 * @covers     ::exelearning_update_instance
 * @covers     \mod_exelearning\grades\grade_sync
 * @covers     \mod_exelearning\grades\grade_item_manager
 * @covers     \mod_exelearning\grades\grade_recalculator
 */
final class grademodel_test extends advanced_testcase {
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
     * Helper: fetch a grade_item for an instance by itemnumber.
     *
     * @param \stdClass $instance the exelearning instance row
     * @param int $itemnumber 0=overall, >0=iDevice
     * @return grade_item|false
     */
    protected function fetch_item(\stdClass $instance, int $itemnumber) {
        return grade_item::fetch([
            'itemtype'     => 'mod',
            'itemmodule'   => 'exelearning',
            'iteminstance' => $instance->id,
            'itemnumber'   => $itemnumber,
            'courseid'     => $instance->course,
        ]);
    }

    /**
     * Helper: build the $data object used to call exelearning_update_instance().
     *
     * @param \stdClass $instance the existing exelearning instance row
     * @param array $overrides fields to override on the update payload
     * @return \stdClass
     */
    protected function update_payload(\stdClass $instance, array $overrides): \stdClass {
        $cm = get_coursemodule_from_instance('exelearning', $instance->id);
        $data = (object) (array) $instance;
        $data->instance = $instance->id;
        $data->coursemodule = $cm->id;
        foreach ($overrides as $field => $value) {
            $data->{$field} = $value;
        }
        return $data;
    }

    /**
     * PERITEM model (the default): per-iDevice columns exist and there is NO
     * overall column at all (DEC-25-01). The per-iDevice items are visible and so
     * usable as completiongradeitemnumber targets (workshop model).
     */
    public function test_peritem_creates_per_idevice_columns_no_overall(): void {
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);

        // Per-iDevice columns are present, visible, and feed the course total.
        $idevice1 = $this->fetch_item($instance, 1);
        $this->assertInstanceOf(grade_item::class, $idevice1);
        $this->assertFalse((bool) $idevice1->hidden);
        $this->assertInstanceOf(grade_item::class, $this->fetch_item($instance, 2));

        // The overall itemnumber=0 does not exist under the per-iDevice model:
        // no hidden "extra grade" column shown to teachers (DEC-25-01).
        $this->assertFalse($this->fetch_item($instance, 0));
    }

    /**
     * The generator default (no grademodel given) is PERITEM: per-iDevice
     * columns present, no overall column.
     */
    public function test_default_model_is_peritem(): void {
        $instance = $this->create_activity();

        $this->assertSame(EXELEARNING_GRADEMODEL_PERITEM, (int) $instance->grademodel);
        $this->assertInstanceOf(grade_item::class, $this->fetch_item($instance, 1));
        $this->assertFalse($this->fetch_item($instance, 0));
    }

    /**
     * Saving or re-syncing an overall activity preserves teacher visibility settings.
     */
    public function test_overall_sync_preserves_visibility(): void {
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_OVERALL]);
        foreach ([0, 1, time() + DAYSECS] as $hidden) {
            $overall = $this->fetch_item($instance, 0);
            $overall->set_hidden($hidden);

            exelearning_sync_grade_items($instance->id);
            $this->assertSame($hidden, (int) $this->fetch_item($instance, 0)->hidden);

            $data = $this->update_payload($instance, ['name' => 'Updated activity']);
            $this->assertTrue(exelearning_update_instance($data));
            $this->assertSame($hidden, (int) $this->fetch_item($instance, 0)->hidden);
        }
    }

    /**
     * A teacher may lock the overall column: core then refuses to change it, and the
     * sync carries on instead of failing on every view and save.
     */
    public function test_overall_sync_keeps_a_locked_column(): void {
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_OVERALL]);
        $this->fetch_item($instance, 0)->set_locked(1);

        exelearning_sync_grade_items($instance->id);
        $this->assertTrue(exelearning_update_instance($this->update_payload($instance, ['name' => 'Updated activity'])));

        $this->assertTrue((bool) $this->fetch_item($instance, 0)->is_locked());
    }

    /**
     * Switching PERITEM → OVERALL on update removes the per-iDevice columns and
     * creates the overall column.
     */
    public function test_switch_peritem_to_overall_swaps_columns(): void {
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);

        // Per-iDevice columns are present under PERITEM; no overall column.
        $this->assertInstanceOf(grade_item::class, $this->fetch_item($instance, 1));
        $this->assertInstanceOf(grade_item::class, $this->fetch_item($instance, 2));
        $this->assertFalse($this->fetch_item($instance, 0));

        $data = $this->update_payload($instance, ['grademodel' => EXELEARNING_GRADEMODEL_OVERALL]);
        $this->assertTrue(exelearning_update_instance($data));

        // The overall is visible; the per-iDevice gradebook columns are gone.
        $overall = $this->fetch_item($instance, 0);
        $this->assertInstanceOf(grade_item::class, $overall);
        $this->assertFalse((bool) $overall->hidden);
        $this->assertFalse($this->fetch_item($instance, 1));
        $this->assertFalse($this->fetch_item($instance, 2));
    }

    /**
     * A legacy hidden overall stub left in a PERITEM activity (e.g. restored from an
     * old backup) does not keep the OVERALL column hidden after the switch (DEC-25-01).
     */
    public function test_switch_peritem_to_overall_drops_legacy_hidden_stub(): void {
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);
        grade_update('mod/exelearning', $instance->course, 'mod', 'exelearning', $instance->id, 0, null, [
            'itemname' => $instance->name,
            'gradetype' => GRADE_TYPE_VALUE,
            'hidden' => 1,
        ]);
        $this->assertTrue((bool) $this->fetch_item($instance, 0)->hidden);

        $data = $this->update_payload($instance, ['grademodel' => EXELEARNING_GRADEMODEL_OVERALL]);
        $this->assertTrue(exelearning_update_instance($data));

        $overall = $this->fetch_item($instance, 0);
        $this->assertInstanceOf(grade_item::class, $overall);
        $this->assertFalse((bool) $overall->hidden);
    }

    /**
     * Switching OVERALL → PERITEM on update removes the overall column entirely
     * (DEC-25-01) and exposes the per-iDevice columns.
     */
    public function test_switch_overall_to_peritem_swaps_columns(): void {
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_OVERALL]);

        $this->assertInstanceOf(grade_item::class, $this->fetch_item($instance, 0));

        $data = $this->update_payload($instance, ['grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);
        $this->assertTrue(exelearning_update_instance($data));

        // The overall (itemnumber=0) column is gone; per-iDevice ones appear.
        $this->assertFalse($this->fetch_item($instance, 0));
        $this->assertInstanceOf(grade_item::class, $this->fetch_item($instance, 1));
        $this->assertInstanceOf(grade_item::class, $this->fetch_item($instance, 2));
    }

    /**
     * gradepass is propagated to the overall grade_item (OVERALL model).
     */
    public function test_gradepass_propagates_to_overall(): void {
        $instance = $this->create_activity([
            'grademodel' => EXELEARNING_GRADEMODEL_OVERALL,
            'gradepass'  => 50,
        ]);

        $overall = $this->fetch_item($instance, 0);
        $this->assertInstanceOf(grade_item::class, $overall);
        $this->assertEqualsWithDelta(50.0, (float) $overall->gradepass, 0.0001);
    }

    /**
     * Workshop-style completion (DEC-25-01): in PERITEM a per-iDevice grade item is
     * a valid completiongradeitemnumber target — it exists, is visible and carries
     * a grademax so Moodle can evaluate "require (passing) grade" against it. The
     * overall (item 0) is not needed for completion in this model.
     */
    public function test_peritem_idevice_is_valid_completion_target(): void {
        $instance = $this->create_activity([
            'grademodel' => EXELEARNING_GRADEMODEL_PERITEM,
            'grademax'   => 100,
        ]);

        $idevice1 = $this->fetch_item($instance, 1);
        $this->assertInstanceOf(grade_item::class, $idevice1);
        $this->assertFalse((bool) $idevice1->hidden);
        $this->assertGreaterThan(0.0, (float) $idevice1->grademax);

        // No overall column exists to fall back on.
        $this->assertFalse($this->fetch_item($instance, 0));
    }

    /**
     * recalculate_user_grades writes the aggregated overall grade per grademethod.
     *
     * With grademax=100 and GRADE_HIGHEST over scaled 0.6/0.9, the overall
     * gradebook grade for itemnumber=0 must equal 90.
     */
    public function test_recalculate_user_grades_overall(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        $instance = $this->create_activity([
            'grademodel'  => EXELEARNING_GRADEMODEL_OVERALL,
            'grademethod' => attempts::GRADE_HIGHEST,
            'grademax'    => 100,
        ]);

        $course = get_course($instance->course);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        // Two overall attempts: best scaled 0.9.
        attempts::record_item($instance->id, $student->id, 1, 0, 6, 10, 'completed', 's1');
        attempts::record_item($instance->id, $student->id, 2, 0, 9, 10, 'completed', 's2');

        exelearning_recalculate_user_grades($instance, $student->id);

        $grades = grade_get_grades(
            $instance->course,
            'mod',
            'exelearning',
            $instance->id,
            $student->id
        );
        // The overall aggregated grade lives at itemnumber=0.
        $grade = $grades->items[0]->grades[$student->id]->grade;
        $this->assertEqualsWithDelta(90.0, (float) $grade, 0.0001);
    }

    /**
     * recalculate_user_grades with GRADE_AVERAGE averages the attempts.
     */
    public function test_recalculate_user_grades_average(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        $instance = $this->create_activity([
            'grademodel'  => EXELEARNING_GRADEMODEL_OVERALL,
            'grademethod' => attempts::GRADE_AVERAGE,
            'grademax'    => 100,
        ]);

        $course = get_course($instance->course);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        // Scaled 0.6 and 0.8 → average 0.7 → 70.
        attempts::record_item($instance->id, $student->id, 1, 0, 6, 10, 'completed', 's1');
        attempts::record_item($instance->id, $student->id, 2, 0, 8, 10, 'completed', 's2');

        exelearning_recalculate_user_grades($instance, $student->id);

        $grades = grade_get_grades(
            $instance->course,
            'mod',
            'exelearning',
            $instance->id,
            $student->id
        );
        $grade = $grades->items[0]->grades[$student->id]->grade;
        $this->assertEqualsWithDelta(70.0, (float) $grade, 0.0001);
    }

    /**
     * Recalculating an OVERALL activity publishes only the overall column: the
     * package's iDevice rows stay in exelearning_grade_item, but must not come back
     * as per-iDevice gradebook columns (DEC-0-08), even when a learner has per-item
     * attempts.
     */
    public function test_recalculate_overall_creates_no_per_idevice_columns(): void {
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_OVERALL]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $instance->course, 'student');
        attempts::record_item($instance->id, $student->id, 1, 1, 5, 10, 'completed', 's1');
        attempts::record_item($instance->id, $student->id, 1, 0, 5, 10, 'completed', 's1');

        exelearning_recalculate_user_grades($instance, $student->id);

        $this->assertInstanceOf(grade_item::class, $this->fetch_item($instance, 0));
        $this->assertFalse($this->fetch_item($instance, 1));
        $this->assertFalse($this->fetch_item($instance, 2));
    }

    /**
     * Recalculation reads the iDevice list of its own activity only: an iDevice of
     * another activity in the same course must not become a gradebook column here.
     */
    public function test_recalculate_ignores_other_activities_idevices(): void {
        global $DB;
        $instance = $this->create_activity(['grademodel' => EXELEARNING_GRADEMODEL_PERITEM]);
        /** @var \mod_exelearning_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_exelearning');
        $other = $generator->create_instance(['course' => $instance->course]);
        $DB->insert_record('exelearning_grade_item', (object) [
            'exelearningid' => $other->id,
            'itemnumber'    => 7,
            'objectid'      => 'other-idevice',
            'idevicetype'   => 'form',
            'name'          => 'Other activity iDevice',
        ]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $instance->course, 'student');

        exelearning_recalculate_user_grades($instance, $student->id);

        $this->assertFalse($this->fetch_item($instance, 7));
        $this->assertInstanceOf(grade_item::class, $this->fetch_item($instance, 1));
    }
}
