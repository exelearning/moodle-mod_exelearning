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
 * Migrates the attempt history of a SCORM source activity.
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_exelearning\local\migration\grade;

use mod_exelearning\local\attempts;

/**
 * Turns the SCORM attempts of a source activity into attempts of the migrated one
 * (DEC-194-01), so its attempts report does not start empty and a later recalculation
 * has a history to recalculate from.
 *
 * The mapping, one overall attempt (itemnumber 0) per SCORM attempt:
 *
 *  - which attempts: those that reported cmi.core.score.raw (cmi.core.lesson_status
 *    with "Learning objects" grading), which are the ones mod_scorm itself counts when
 *    it averages attempts;
 *  - number: the SCORM attempt number, unchanged;
 *  - score: what the source graded the attempt with, put on the target's scale exactly
 *    as {@see overall_grade_migrator} puts the final grade. A package eXeLearning
 *    exports has one SCO, so that is its raw score, or with "Learning objects" grading
 *    1 when the SCO was completed and 0 otherwise;
 *  - status: cmi.core.lesson_status when it is one this plugin uses, else incomplete;
 *  - dates: x.start.time and the last write of the attempt's score or status.
 *
 * The final grade already copied stays the reference: migrating the history never
 * changes a grade. A learner's history is migrated only when aggregating it the way the
 * target does gives that same grade, as exactly as an attempt can hold it. However
 * close, another grade would replace the copied one at the next recalculation, and can
 * leave it on the other side of the grade to pass. Otherwise their SCORM attempts are
 * left behind and the grade itself becomes the one attempt they start with: number 1,
 * worth the copied grade and dated when it was copied. Their next attempt is then graded together with
 * it, instead of replacing it. Nothing says how that attempt ended, so it is recorded as
 * incomplete, which never completes the activity. That happens with a grade overridden
 * or given in the gradebook, with an average mod_scorm rounded to a whole number, with a
 * "last attempt" mod_scorm took from the last completed or passed one, and with a source
 * whose attempts cannot be read as one score each.
 *
 * The target is hidden while it is migrated (see migration_service), so learners cannot
 * answer in it meanwhile. Anyone who still has attempts in it by then is left as they
 * are. The source is not touched and keeps everything.
 *
 * The source is addressed by frankenstyle, so the sibling plugin need not be installed.
 */
final class attempt_history_migrator {
    /** @var string[] The statuses an attempt of this plugin can have. */
    private const STATUSES = ['passed', 'failed', 'completed', 'incomplete'];

    /** mod_scorm's "Learning objects" grading method: an attempt is worth its completed SCOs. */
    private const GRADESCOES = 0;

    /** Decimals a score is stored with, in exelearning_attempt and in the gradebook. */
    private const DECIMALS = 5;

    /**
     * Migrates the source activity's SCORM attempts to the target.
     *
     * @param int $courseid Course id (shared by source and target).
     * @param string $sourcecomponent Frankenstyle of the source module (e.g. mod_exescorm).
     * @param \stdClass $source The source row: instanceid and, when it has them, grademethod.
     * @param \stdClass $target Target exelearning instance row, with the final grades already copied.
     * @return int Number of SCORM attempts migrated. The attempts that only keep a grade are not counted.
     */
    public static function migrate(int $courseid, string $sourcecomponent, \stdClass $source, \stdClass $target): int {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');

        $targetmax = (float) ($target->grademax ?? 100);
        $copied = self::copied_grades($courseid, $target);
        if ($copied === [] || $targetmax <= 0) {
            return 0;
        }
        $history = self::history($courseid, $sourcecomponent, $source, $target, $targetmax);
        // The grade a recalculation publishes from attempts that aggregate to a scaled score.
        $published = static fn(float $scaled): float => round($targetmax * $scaled, self::DECIMALS);
        $migrated = 0;
        foreach ($copied as $userid => $grade) {
            $userrows = $history[$userid] ?? [];
            $copiedgrade = (float) $grade->grade;
            // The grade is what the learner starts with, as their one attempt...
            $date = (int) ($grade->dategraded ?: time());
            $onlygrade = self::attempt($target, $userid, 1, $copiedgrade, $targetmax, 'incomplete', $date, $date);
            // ...unless their history gives that grade at least as exactly as that
            // attempt does. With no tolerance: the nearest miss still moves the grade.
            $fromhistory = attempts::aggregate_values(
                array_column($userrows, 'scaledscore'),
                (int) ($target->grademethod ?? attempts::GRADE_HIGHEST)
            );
            $exact = abs($published($onlygrade->scaledscore) - $copiedgrade);
            $keephistory = $fromhistory !== null && abs($published($fromhistory) - $copiedgrade) <= $exact;
            if (self::insert_unless_present($target, (int) $userid, $keephistory ? $userrows : [$onlygrade]) && $keephistory) {
                $migrated += count($userrows);
            }
        }
        return $migrated;
    }

    /**
     * Inserts a learner's attempts unless they have answered in the target by now.
     *
     * The target is hidden while it is migrated, but not to everyone: a user who sees
     * hidden activities can answer in it. Whoever has answered keeps the attempts they
     * made there, as their SCORM attempts would take the same numbers. The check and
     * the insert run under the lock a commit takes (attempts::lock_user()), so a
     * commit lands either before, and is kept, or after, numbered after the history.
     *
     * @param \stdClass $target The target instance.
     * @param int $userid The learner.
     * @param \stdClass[] $rows Their attempts.
     * @return bool Whether they were inserted.
     * @throws \moodle_exception locktimeout when a commit held the lock for the whole wait.
     */
    private static function insert_unless_present(\stdClass $target, int $userid, array $rows): bool {
        global $DB;
        $lock = attempts::lock_user((int) $target->id, $userid);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            if ($DB->record_exists('exelearning_attempt', ['exelearningid' => $target->id, 'userid' => $userid])) {
                return false;
            }
            $DB->insert_records('exelearning_attempt', $rows);
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * The final grades the target has by now, which are the ones copied from the source.
     *
     * @param int $courseid Course id.
     * @param \stdClass $target Target exelearning instance row.
     * @return \stdClass[] By user id, with grade and dategraded. A learner without a grade is left out.
     */
    private static function copied_grades(int $courseid, \stdClass $target): array {
        global $DB;
        $item = \grade_item::fetch([
            'courseid' => $courseid, 'itemtype' => 'mod', 'itemmodule' => 'exelearning',
            'iteminstance' => $target->id, 'itemnumber' => 0,
        ]);
        $userids = $item ? $DB->get_fieldset_select('grade_grades', 'userid', 'itemid = ?', [$item->id]) : [];
        if ($userids === []) {
            return [];
        }
        $grades = grade_get_grades($courseid, 'mod', 'exelearning', $target->id, $userids)->items[0]->grades ?? [];
        return array_filter($grades, static fn($grade) => $grade->grade !== null);
    }

    /**
     * Reads the source's SCORM attempts as attempts of the target.
     *
     * @param int $courseid Course id (shared by source and target).
     * @param string $sourcecomponent Frankenstyle of the source module.
     * @param \stdClass $source The source row: instanceid and, when it has them, grademethod.
     * @param \stdClass $target Target exelearning instance row.
     * @param float $targetmax The target's maximum grade.
     * @return \stdClass[][] Attempt rows by user id. Empty when the source has no attempts
     *         that can be read as one score each.
     */
    private static function history(
        int $courseid,
        string $sourcecomponent,
        \stdClass $source,
        \stdClass $target,
        float $targetmax
    ): array {
        global $DB;

        $module = substr($sourcecomponent, strlen('mod_'));
        $table = $module . '_scoes_track';
        if (!$DB->get_manager()->table_exists($table)) {
            return [];
        }
        $sourceid = (int) $source->instanceid;
        $ofsource = $module . 'id = ?';
        // One SCO is what eXeLearning exports. With several, an attempt is no longer one
        // score and the mapping above does not hold.
        if ((int) $DB->count_records_select($table, $ofsource, [$sourceid], 'COUNT(DISTINCT scoid)') !== 1) {
            return [];
        }
        $sourceitem = \grade_item::fetch([
            'courseid' => $courseid, 'itemtype' => 'mod', 'itemmodule' => $module,
            'iteminstance' => $sourceid, 'itemnumber' => 0,
        ]);
        $sourcemax = $sourceitem ? (float) $sourceitem->grademax : 0.0;
        if ($sourcemax <= 0) {
            return [];
        }

        // The elements an attempt's grade and dates are made of, by learner and attempt.
        [$insql, $params] = $DB->get_in_or_equal(['cmi.core.score.raw', 'cmi.core.lesson_status', 'x.start.time']);
        $tracks = $DB->get_recordset_select(
            $table,
            "$ofsource AND element $insql",
            array_merge([$sourceid], $params),
            'userid, attempt',
            'id, userid, attempt, element, value, timemodified'
        );
        $history = [];
        foreach ($tracks as $track) {
            $history[(int) $track->userid][(int) $track->attempt][$track->element] = (string) $track->value;
            $modified = &$history[(int) $track->userid][(int) $track->attempt]['modified'];
            $modified = max((int) $modified, (int) $track->timemodified);
            unset($modified);
        }
        $tracks->close();

        $byscoes = (int) ($source->grademethod ?? -1) === self::GRADESCOES;
        $rows = [];
        foreach ($history as $userid => $userattempts) {
            foreach ($userattempts as $number => $elements) {
                $score = $elements['cmi.core.score.raw'] ?? '';
                $status = $elements['cmi.core.lesson_status'] ?? '';
                if ($byscoes ? $status === '' : !is_numeric($score)) {
                    continue;
                }
                $grade = $byscoes ? (float) in_array($status, ['completed', 'passed'], true) : (float) $score;
                $start = $elements['x.start.time'] ?? '';
                $rows[$userid][] = self::attempt(
                    $target,
                    $userid,
                    $number,
                    max(0.0, min($targetmax, $grade / $sourcemax * $targetmax)),
                    $targetmax,
                    in_array($status, self::STATUSES, true) ? $status : 'incomplete',
                    ctype_digit($start) ? (int) $start : $elements['modified'],
                    $elements['modified']
                );
            }
        }
        return $rows;
    }

    /**
     * Builds the overall row (itemnumber 0) of a migrated attempt.
     *
     * @param \stdClass $target Target exelearning instance row.
     * @param int $userid The learner.
     * @param int $number Attempt number.
     * @param float $raw The attempt's grade, on the target's scale.
     * @param float $targetmax The target's maximum grade.
     * @param string $status One of STATUSES.
     * @param int $created When the attempt started.
     * @param int $modified When it was last written.
     * @return \stdClass
     */
    private static function attempt(
        \stdClass $target,
        int $userid,
        int $number,
        float $raw,
        float $targetmax,
        string $status,
        int $created,
        int $modified
    ): \stdClass {
        return (object) [
            'exelearningid' => $target->id,
            'userid'        => $userid,
            'attempt'       => $number,
            'itemnumber'    => 0,
            'rawscore'      => $raw,
            'maxscore'      => $targetmax,
            // As the column holds it, which is what a recalculation reads back.
            'scaledscore'   => round($raw / $targetmax, self::DECIMALS),
            'status'        => $status,
            'gradable'      => 1,
            // No token: nothing can write to a migrated attempt or continue it.
            'sessiontoken'  => null,
            'timecreated'   => $created,
            'timemodified'  => $modified,
        ];
    }
}
