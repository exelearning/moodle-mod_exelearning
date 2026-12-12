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

/**
 * Builds the target eXeLearning activity for a migration (issue #13 #3, DEC-13-12).
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_exelearning\local\migration\target;

use mod_exelearning\local\attempts;

/**
 * Creates an empty eXeLearning activity from a source row, preserving the source
 * course module's metadata (visibility, groups, availability, completion, intro).
 * It is created hidden and shown as the source is by show_as_source(), which the
 * caller runs when its content, grades and attempts are in place.
 *
 * Mirrors the add_moduleinfo() flow the activity form uses. The package is left empty;
 * the caller imports the content afterwards. The source idnumber is deliberately not
 * copied: the source survives in the same course, so copying it would create a
 * course-wide duplicate (DEC-13-12). For the same reason the name gets a "(migrated)"
 * suffix, so teachers can tell the two activities apart.
 */
final class activity_builder {
    /** @var int[] The attempt grading methods a SCORM source can have (its `whatgrade`). */
    private const SOURCE_GRADE_METHODS = [
        attempts::GRADE_HIGHEST, attempts::GRADE_AVERAGE, attempts::GRADE_FIRST, attempts::GRADE_LAST,
    ];

    /**
     * Creates the target activity from a source row.
     *
     * @param \stdClass $source A row from source_interface::list_sources().
     * @param int $grademodel EXELEARNING_GRADEMODEL_OVERALL or _PERITEM.
     * @return \stdClass {cm: cm row, instance: exelearning row, contextid: int}.
     */
    public static function create_from_source(\stdClass $source, int $grademodel): \stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/exelearning/lib.php');
        require_once($CFG->libdir . '/completionlib.php');

        $course = $DB->get_record('course', ['id' => (int) $source->course], '*', MUST_EXIST);
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'exelearning'], MUST_EXIST);

        $moduleinfo = (object) [
            'modulename'          => 'exelearning',
            'module'              => $moduleid,
            'course'              => (int) $source->course,
            'section'             => (int) $source->sectionnum,
            // Hidden until the migration is done, and recording nothing meanwhile even for
            // a user who sees hidden activities (DEC-194-01): their commit would take the
            // attempt numbers of their history and be graded over by the copied grade.
            // publish() clears the flag.
            'visible'             => 0,
            'migrating'           => 1,
            'visibleoncoursepage' => (int) $source->cmvisibleoncoursepage,
            'name'                => self::target_name((string) $source->name),
            'intro'               => (string) ($source->intro ?? ''),
            'introformat'         => (int) ($source->introformat ?? FORMAT_HTML),
            'lang'                => (string) ($source->cmlang ?? ''),
            'grademodel'          => $grademodel,
            'grademax'            => 100,
            'grademin'            => 0,
            'gradepass'           => 0,
            // A SCORM source brings its "Attempts grading" setting, whose four values
            // are these same four: the migrated history is aggregated as it was
            // (DEC-194-01). Any other source starts with the default.
            'grademethod'         => in_array((int) ($source->whatgrade ?? -1), self::SOURCE_GRADE_METHODS, true)
                    ? (int) $source->whatgrade : attempts::GRADE_HIGHEST,
            'gradedisplaytype'    => 0,
            // The idnumber is never copied: the source keeps it in the same course.
            'cmidnumber'          => '',
            'groupmode'           => (int) $source->cmgroupmode,
            'groupingid'          => (int) $source->cmgroupingid,
        ];

        // The add_moduleinfo() call honours the plain 'availability' property when no
        // availabilityconditionsjson is present. Same-course copy keeps the JSON valid.
        if (!empty($CFG->enableavailability) && !empty($source->cmavailability)) {
            $moduleinfo->availability = $source->cmavailability;
        }

        // Completion is gated exactly like the activity form: pass the fields only when
        // completion is enabled, otherwise add_moduleinfo() raises a debugging notice.
        $completion = new \completion_info($course);
        if ($completion->is_enabled() && (int) $source->cmcompletion > COMPLETION_TRACKING_NONE) {
            $moduleinfo->completion = (int) $source->cmcompletion;
            $moduleinfo->completionview = (int) $source->cmcompletionview;
            $moduleinfo->completionexpected = (int) $source->cmcompletionexpected;
            $moduleinfo->completionpassgrade = (int) $source->cmcompletionpassgrade;
            // Per-item completion numbers do not map across plugins; only the overall
            // item (0) survives, and only when the target aggregates into itemnumber 0.
            $sourceitemnumber = (int) ($source->cmcompletiongradeitemnumber ?? -1);
            if ($sourceitemnumber === 0 && $grademodel === EXELEARNING_GRADEMODEL_OVERALL) {
                $moduleinfo->completiongradeitemnumber = 0;
            }
            $moduleinfo->completionunlocked = 1;
        }

        $created = add_moduleinfo($moduleinfo, $course);
        $cm = get_coursemodule_from_id('exelearning', $created->coursemodule, 0, false, MUST_EXIST);
        $instance = $DB->get_record('exelearning', ['id' => $created->instance], '*', MUST_EXIST);
        return (object) [
            'cm'        => $cm,
            'instance'  => $instance,
            'contextid' => (int) \context_module::instance($cm->id)->id,
        ];
    }

    /**
     * Gives the target the visibility of its source, once it is ready to be opened.
     *
     * @param \stdClass $target What create_from_source() returned.
     * @param \stdClass $source The row it was created from.
     * @return void
     */
    public static function show_as_source(\stdClass $target, \stdClass $source): void {
        if ((int) $source->cmvisible) {
            set_coursemodule_visible((int) $target->cm->id, 1, (int) $source->cmvisibleoncoursepage);
        }
    }

    /**
     * Names the target after the source plus the translated "migrated" suffix. The
     * source name is shortened when needed so the result fits the 255-character column.
     *
     * @param string $sourcename The source activity name.
     * @return string The target activity name.
     */
    private static function target_name(string $sourcename): string {
        $name = get_string('migratedname', 'mod_exelearning', $sourcename);
        $overflow = \core_text::strlen($name) - 255;
        if ($overflow > 0) {
            $sourcename = \core_text::substr($sourcename, 0, \core_text::strlen($sourcename) - $overflow);
            $name = get_string('migratedname', 'mod_exelearning', $sourcename);
        }
        return $name;
    }
}
