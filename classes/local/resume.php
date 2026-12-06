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
 * Where each learner left off in an activity.
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_exelearning\local;

/**
 * Remembers where each learner left off, so the next visit picks up from there
 * (DEC-193-01). One row per learner and activity in exelearning_resume holds two
 * independent things:
 *
 *  - the package page they last opened. The package brings its own menu and the viewer
 *    always opened its front page; the position is kept whether or not the activity is
 *    graded;
 *  - what their latest attempt left behind: the cmi.suspend_data the package last
 *    wrote and the attempt's results by objectid. Handing both back on the next visit
 *    puts the package and the tracker where they are when the learner returns to a page
 *    within one sitting, and the visit continues that attempt instead of starting
 *    another.
 *
 * Everything here is validated against data the server owns before it is used: the page
 * must exist in the package and the attempt must still exist, be the learner's latest
 * and be unfinished. Nothing has to be cleaned up when an attempt is deleted.
 */
final class resume {
    /**
     * Longest cmi.suspend_data stored. SCORM 1.2 sizes the element as CMIString4096 and
     * the current runtime honours it, but the legacy writer of older packages does not,
     * so the bound only keeps an abusive payload out of the database.
     */
    private const SUSPEND_DATA_LIMIT = 65535;

    /** Longest package-relative page path stored (the column length). */
    private const LOCATION_LIMIT = 255;

    /** Longest iDevice title kept with a stored result: it comes from the browser. */
    private const TITLE_LIMIT = 255;

    /**
     * Remembers the package page a learner moved to.
     *
     * The location comes from the browser, so it is stored only when it names an HTML
     * page that exists in the package as currently served. That also keeps it inside
     * the package: a traversal or an absolute URL matches no stored file.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param \context $context The activity context.
     * @param int $userid The learner.
     * @param string $location Package-relative path, e.g. html/unit-2.html.
     * @return bool Whether the location was stored.
     */
    public static function save_location(\stdClass $exe, \context $context, int $userid, string $location): bool {
        if (!self::page_exists($exe, $context, $location)) {
            return false;
        }
        self::save((int) $exe->id, $userid, ['location' => $location]);
        return true;
    }

    /**
     * Returns the package page a learner's next visit should open on.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param \context $context The activity context.
     * @param int $userid The learner.
     * @return string|null Package-relative path, or null to open the front page: nothing
     *         is stored, or the stored page is gone from a package replaced since.
     */
    public static function location(\stdClass $exe, \context $context, int $userid): ?string {
        global $DB;
        $location = $DB->get_field('exelearning_resume', 'location', ['exelearningid' => $exe->id, 'userid' => $userid]);
        return (is_string($location) && self::page_exists($exe, $context, $location)) ? $location : null;
    }

    /**
     * Keeps what an attempt needs to be continued on a later visit.
     *
     * Two things go back to the next visit. cmi.suspend_data is for the package, which
     * rebuilds its own results from it. The results by objectid are for the tracker,
     * which sends them with every commit so the server can recompute the overall. They
     * are also what makes a legacy payload safe to hand back: it names page-local slots,
     * which mean something else on every page, and the map says which iDevice owns each
     * entry. An attempt whose results are not known by objectid is therefore not
     * resumable, and its next visit starts a new attempt as every visit used to.
     *
     * @param int $exelearningid The activity instance id.
     * @param int $userid The learner.
     * @param int $attempt The attempt the state belongs to.
     * @param string $suspenddata The cmi.suspend_data of the commit just recorded.
     * @param array $itemscores The attempt's results, objectid => {scorepct, weighted,
     *        title}, already limited to the activity's own iDevices.
     * @return void
     */
    public static function save_state(
        int $exelearningid,
        int $userid,
        int $attempt,
        string $suspenddata,
        array $itemscores
    ): void {
        $held = [];
        foreach ($itemscores as $objectid => $info) {
            if (is_array($info)) {
                // The exact shape and types the tracker compares its own captures with.
                $held[(string) $objectid] = [
                    'scorepct' => (float) ($info['scorepct'] ?? 0),
                    'weighted' => (float) ($info['weighted'] ?? 0),
                    'title'    => is_scalar($info['title'] ?? '')
                            ? \core_text::substr((string) ($info['title'] ?? ''), 0, self::TITLE_LIMIT) : '',
                ];
            }
        }
        $resumable = $held !== [] && $suspenddata !== '' && strlen($suspenddata) <= self::SUSPEND_DATA_LIMIT;
        self::save($exelearningid, $userid, [
            'attempt'     => $attempt,
            'suspenddata' => $resumable ? $suspenddata : null,
            'itemscores'  => $resumable ? json_encode($held) : null,
        ]);
    }

    /**
     * Stops continuing a learner's unfinished attempt: they asked for a new one.
     *
     * The attempt and its results stay as they are; only what a later visit would need
     * to continue it is dropped, so the choice survives a reload or the Back button.
     *
     * @param int $exelearningid The activity instance id.
     * @param int $userid The learner.
     * @return void
     */
    public static function forget_attempt(int $exelearningid, int $userid): void {
        self::save($exelearningid, $userid, ['attempt' => 0, 'suspenddata' => null, 'itemscores' => null]);
    }

    /**
     * Returns the attempt a learner's next visit continues, if there is one.
     *
     * A visit continues the learner's latest attempt while that attempt is unfinished.
     * It is finished once the package reports a final status AND every gradable iDevice
     * of the activity has been answered in it. Both are needed: the package decides its
     * status from the pages opened so far, so it reports "passed" after the first page
     * of a longer package, while an "incomplete" status with every iDevice answered
     * means the learner is in the middle of one. This is the rule mod_scorm applies to a
     * package with several SCOs: the attempt is incomplete until all of them are done.
     *
     * A finished attempt is never reopened, so a completed result cannot be lowered by a
     * later visit; that visit starts a new attempt, as every visit used to.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param int $userid The learner.
     * @return \stdClass|null {attempt: int, sessiontoken: string, cmi: array, itemscores:
     *         array} or null when the next visit starts a new attempt.
     */
    public static function open_attempt(\stdClass $exe, int $userid): ?\stdClass {
        global $DB;

        // An activity that is not graded records no attempts (DEC-126-01).
        if (empty($exe->gradeenabled)) {
            return null;
        }
        $key = ['exelearningid' => $exe->id, 'userid' => $userid];
        $stored = $DB->get_record('exelearning_resume', $key);
        $itemscores = $stored ? json_decode((string) $stored->itemscores, true) : null;
        if (!$stored || (string) $stored->suspenddata === '' || !is_array($itemscores) || $itemscores === []) {
            return null;
        }
        $latest = (int) $DB->get_field('exelearning_attempt', 'MAX(attempt)', $key);
        if ($latest < 1 || $latest !== (int) $stored->attempt) {
            return null;
        }
        $overall = $DB->get_record('exelearning_attempt', $key + ['attempt' => $latest, 'itemnumber' => 0]);
        // Without its session token the attempt cannot be written to again, and an
        // attempt recorded while the activity was not graded is never continued into
        // a graded one (DEC-124-03).
        if (!$overall || (string) $overall->sessiontoken === '' || empty($overall->gradable)) {
            return null;
        }
        if (self::is_finished($exe, $userid, $overall)) {
            return null;
        }
        return (object) [
            'attempt'      => $latest,
            'sessiontoken' => (string) $overall->sessiontoken,
            'cmi'          => [
                'cmi.suspend_data'       => (string) $stored->suspenddata,
                'cmi.core.lesson_status' => (string) $overall->status,
            ],
            'itemscores'   => $itemscores,
        ];
    }

    /**
     * Whether an attempt is finished: final status and every gradable iDevice answered.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param int $userid The learner.
     * @param \stdClass $overall The attempt's overall (itemnumber 0) row.
     * @return bool
     */
    private static function is_finished(\stdClass $exe, int $userid, \stdClass $overall): bool {
        global $DB;
        if (!in_array((string) $overall->status, track::TERMINAL_STATUSES, true)) {
            return false;
        }
        $gradable = $DB->count_records('exelearning_grade_item', ['exelearningid' => $exe->id, 'deleted' => 0]);
        $answered = $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {exelearning_attempt} a
               JOIN {exelearning_grade_item} g ON g.exelearningid = a.exelearningid AND g.itemnumber = a.itemnumber
              WHERE a.exelearningid = ? AND a.userid = ? AND a.attempt = ? AND g.deleted = 0",
            [$exe->id, $userid, $overall->attempt]
        );
        return $answered >= $gradable;
    }

    /**
     * Whether a location names an HTML page of the package as currently served.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param \context $context The activity context.
     * @param string $location Package-relative path.
     * @return bool
     */
    private static function page_exists(\stdClass $exe, \context $context, string $location): bool {
        if (
            $location === '' || strlen($location) > self::LOCATION_LIMIT
                || $location !== clean_param($location, PARAM_PATH) || !preg_match('/\.html?$/i', $location)
        ) {
            return false;
        }
        $directory = dirname($location);
        return get_file_storage()->file_exists(
            $context->id,
            'mod_exelearning',
            'content',
            (int) $exe->revision,
            ($directory === '.') ? '/' : '/' . $directory . '/',
            basename($location)
        );
    }

    /**
     * Writes fields of a learner's row, creating it on their first visit.
     *
     * @param int $exelearningid The activity instance id.
     * @param int $userid The learner.
     * @param array $fields Column => value.
     * @return void
     */
    private static function save(int $exelearningid, int $userid, array $fields): void {
        global $DB;
        $key = ['exelearningid' => $exelearningid, 'userid' => $userid];
        $fields['timemodified'] = time();
        $id = $DB->get_field('exelearning_resume', 'id', $key);
        if ($id === false) {
            try {
                $DB->insert_record('exelearning_resume', (object) ($key + $fields));
                return;
            } catch (\dml_write_exception $e) {
                // The position and the tracking commit travel in separate requests: the
                // other one created the row first. Write into it.
                $id = $DB->get_field('exelearning_resume', 'id', $key, MUST_EXIST);
            }
        }
        $DB->update_record('exelearning_resume', (object) (['id' => $id] + $fields));
    }
}
