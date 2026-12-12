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
 * Attempt recording and aggregation for mod_exelearning (DEC-0-07).
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_exelearning\local;

/**
 * Stores each user submission as an attempt and aggregates attempts into the
 * gradebook according to the per-instance grademethod, mirroring
 * mod_h5pactivity / mod_scorm.
 */
class attempts {
    /** @var int Aggregation: keep the highest scaled score across attempts. */
    public const GRADE_HIGHEST = 0;
    /** @var int Aggregation: average of all attempts. */
    public const GRADE_AVERAGE = 1;
    /** @var int Aggregation: first attempt. */
    public const GRADE_FIRST = 2;
    /** @var int Aggregation: most recent attempt. */
    public const GRADE_LAST = 3;
    /** @var int Aggregation: lowest scaled score across attempts. */
    public const GRADE_LOWEST = 4;

    /** @var int Review: students never see their past attempts. */
    public const REVIEW_NONE = 0;
    /** @var int Review: students can always review their past attempts. */
    public const REVIEW_ALWAYS = 1;
    /** @var int Review: students review only once the activity is complete. */
    public const REVIEW_AFTERCOMPLETION = 2;

    /**
     * Selectable review modes, for the settings form.
     *
     * @return array<int,string> mode constant => lang string key
     */
    public static function reviewmode_options(): array {
        return [
            self::REVIEW_ALWAYS          => 'reviewmode_always',
            self::REVIEW_AFTERCOMPLETION => 'reviewmode_aftercompletion',
            self::REVIEW_NONE            => 'reviewmode_none',
        ];
    }

    /**
     * Whether a learner may review their own past attempts, per the reviewmode setting.
     *
     * The single rule behind the attempts list on view.php and the attempts history
     * returned by the get_user_attempts web service, so the app cannot show what the
     * web page hides (SEC-002, CWE-285).
     *
     * @param \stdClass $exelearning Instance record (reads reviewmode).
     * @param \cm_info|\stdClass $cm Course module.
     * @param \stdClass $course Course record.
     * @param int $userid The learner.
     * @return bool
     */
    public static function can_review(\stdClass $exelearning, $cm, \stdClass $course, int $userid): bool {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');

        $reviewmode = (int) ($exelearning->reviewmode ?? self::REVIEW_ALWAYS);
        if ($reviewmode === self::REVIEW_ALWAYS) {
            return true;
        }
        if ($reviewmode !== self::REVIEW_AFTERCOMPLETION) {
            return false;
        }
        $cinfo = new \completion_info($course);
        if (!$cinfo->is_enabled($cm)) {
            return false;
        }
        $cdata = $cinfo->get_data($cm, false, $userid);
        return in_array((int) $cdata->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true);
    }

    /**
     * Whether the current user may see another user's attempts/grades on this activity.
     *
     * Callers have already checked mod/exelearning:viewreport. The target must be
     * enrolled in the course and, in separate groups mode without
     * moodle/site:accessallgroups, share one of the viewer's allowed groups (within the
     * activity grouping). Shared by report.php and the get_user_attempts /
     * get_user_grades services so web and mobile enforce the same boundary
     * (SEC-001 CWE-863, SEC-009 CWE-359).
     *
     * @param \cm_info|\stdClass $cm Course module.
     * @param \context_module $context Module context.
     * @param int $userid The user whose data is requested.
     * @return bool
     */
    public static function can_view_user_data($cm, \context_module $context, int $userid): bool {
        if (!is_enrolled($context, $userid)) {
            return false;
        }
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', $context)
        ) {
            return true;
        }
        $allowed = array_keys(groups_get_activity_allowed_groups($cm));
        $usergroups = groups_get_user_groups($cm->course, $userid)[(int) $cm->groupingid] ?? [];
        return (bool) array_intersect($allowed, $usergroups);
    }

    /**
     * Neutralise a spreadsheet cell that a spreadsheet would run as a formula.
     *
     * Prefixes a single quote to strings starting with = + - @ (after leading
     * whitespace) or with a tab / carriage return, as OWASP recommends for CSV
     * injection (SEC-008, CWE-1236). Non-strings are returned unchanged.
     *
     * @param mixed $value Cell value.
     * @return mixed
     */
    public static function neutralise_spreadsheet_cell($value) {
        if (is_string($value) && preg_match('/^(?:[\t\r]|\s*[=+\-@])/', $value)) {
            return "'" . $value;
        }
        return $value;
    }

    /**
     * Count distinct GRADABLE attempts a user has on an activity (for maxattempt).
     *
     * Ungraded-period attempts (gradable = 0) are excluded on purpose. maxattempt is a
     * grading control — mod_form.php disables it along with the rest of the grade
     * settings when the activity is not graded — so charging it for work the activity
     * itself declared to be outside assessment produces a state with no way out: with
     * maxattempt = 1, a learner who used the activity while it was ungraded arrives at
     * the limit having never had a gradable attempt, and every further submission is
     * refused with 'maxattemptsreached'. They could never be graded at all (DEC-124-03).
     *
     * Since DEC-126-01 ingest() writes nothing at all while grading is off, so no new
     * row can carry a 0. The filter stays for the rows earlier versions left behind and
     * for restored backups that carry them.
     *
     * This is the ONE counting query that filters. The allocation query in
     * resolve_attempt_number() must not: it takes MAX(attempt) to pick the next number,
     * and skipping rows there would reissue an attempt number that already exists,
     * colliding with the upsert key of record_item() and merging two attempts into one.
     *
     * @param int $exelearningid
     * @param int $userid
     * @return int
     */
    public static function count_user_attempts(int $exelearningid, int $userid): int {
        global $DB;
        return (int) $DB->count_records_sql(
            "SELECT COUNT(DISTINCT attempt) FROM {exelearning_attempt}
                  WHERE exelearningid = ? AND userid = ? AND gradable = 1",
            [$exelearningid, $userid]
        );
    }

    /**
     * Whether any student has at least one attempt on this activity.
     *
     * Used to decide whether editing the package should warn the teacher that
     * existing grades are now stale (DEC-12-01).
     *
     * @param int $exelearningid
     * @return bool
     */
    public static function activity_has_attempts(int $exelearningid): bool {
        global $DB;
        return $DB->record_exists('exelearning_attempt', ['exelearningid' => $exelearningid]);
    }

    /**
     * Lang string key for a grademethod value (for display, not just the form).
     *
     * @param int $grademethod
     * @return string
     */
    public static function grademethod_stringkey(int $grademethod): string {
        $options = self::grademethod_options();
        return $options[$grademethod] ?? $options[self::GRADE_HIGHEST];
    }

    /**
     * Teacher-facing participation summary for the activity front page
     * (DEC-0-11 option B, "Assignment-style" summary). Counts how many of the
     * given users have at least one attempt and the mean overall scaled score.
     *
     * Group filtering is the caller's responsibility: pass the userids that the
     * teacher is allowed to see (respecting separate groups).
     *
     * @param int $exelearningid
     * @param int[] $userids Candidate users (enrolled students visible to the teacher).
     * @param int $grademethod One of the GRADE_* constants; defaults to highest
     *     so a caller that has not migrated keeps the previous behaviour.
     * @return array{total:int, attempted:int, graded:int, meanpercent:float|null}
     */
    public static function participation_summary(
        int $exelearningid,
        array $userids,
        int $grademethod = self::GRADE_HIGHEST
    ): array {
        global $DB;

        $total = count($userids);
        if ($total === 0) {
            return ['total' => 0, 'attempted' => 0, 'graded' => 0, 'meanpercent' => null];
        }

        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['exeid'] = $exelearningid;

        // Distinct users with at least one overall (itemnumber=0) attempt.
        $attempted = (int) $DB->count_records_sql(
            "SELECT COUNT(DISTINCT userid) FROM {exelearning_attempt}
                  WHERE exelearningid = :exeid AND itemnumber = 0 AND userid $insql",
            $params
        );

        // Mean of each user's AGGREGATED overall score (0..1) → percent. The
        // aggregation follows the activity's grademethod (DEC-0-07) so this
        // summary matches what the gradebook publishes — it previously
        // hardcoded the best attempt regardless of method. A second named
        // parameter set (param2_) avoids collisions with the count query above.
        [$insql2, $params2] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'param2_');
        $params2['exeid2'] = $exelearningid;
        $rows = $DB->get_records_sql(
            "SELECT id, userid, scaledscore
                   FROM {exelearning_attempt}
                  WHERE exelearningid = :exeid2 AND itemnumber = 0 AND userid $insql2
                        AND gradable = 1
               ORDER BY userid ASC, attempt ASC",
            $params2
        );
        $byuser = [];
        foreach ($rows as $row) {
            $byuser[(int) $row->userid][] = (float) $row->scaledscore;
        }
        // The mean is computed over GRADABLE history only, so it describes a different
        // population than $attempted: a learner whose only work happened while the
        // activity was ungraded has attempted it but has no grade (DEC-124-03). Return
        // that population so the rendered sentence can name both instead of silently
        // averaging over a set the reader cannot see.
        $graded = count($byuser);
        $meanpercent = null;
        if ($byuser !== []) {
            $sum = 0.0;
            foreach ($byuser as $scores) {
                $sum += (float) self::aggregate_values($scores, $grademethod);
            }
            $meanpercent = ($sum / count($byuser)) * 100.0;
        }

        return [
            'total'       => $total,
            'attempted'   => $attempted,
            'graded'      => $graded,
            'meanpercent' => $meanpercent,
        ];
    }

    /**
     * All selectable aggregation methods, for the settings form.
     *
     * @return array<int,string> method constant => lang string key
     */
    public static function grademethod_options(): array {
        return [
            self::GRADE_HIGHEST => 'grademethod_highest',
            self::GRADE_AVERAGE => 'grademethod_average',
            self::GRADE_FIRST   => 'grademethod_first',
            self::GRADE_LAST    => 'grademethod_last',
            self::GRADE_LOWEST  => 'grademethod_lowest',
        ];
    }

    /**
     * Takes the lock that serialises what changes a learner's attempts in an activity.
     *
     * A commit (track::ingest()), deleting an attempt and giving one up all read and
     * write the learner's attempts and resume state; under this lock none of them
     * runs in the middle of another.
     *
     * @param int $exelearningid The activity instance id.
     * @param int $userid The learner.
     * @return \core\lock\lock|null The lock, or null when it stayed held for the whole wait.
     */
    public static function lock_user(int $exelearningid, int $userid): ?\core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory('mod_exelearning');
        return $factory->get_lock('ingest_' . $exelearningid . '_' . $userid, 5) ?: null;
    }

    /**
     * Deletes one attempt of a learner, as the attempts report does.
     *
     * Under the learner's lock, so no commit writes to the attempt while it goes. Its
     * session tokens are revoked (resume::attempt_deleted()): a viewer still open on it
     * would otherwise record it again with everything it holds. The grades are
     * recalculated in the same transaction: a gradebook left with the deleted
     * attempt's grade would be wrong.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param int $userid The learner.
     * @param int $attempt The attempt number.
     * @return void
     * @throws \moodle_exception locktimeout when the learner's lock stays held.
     */
    public static function delete_attempt(\stdClass $exe, int $userid, int $attempt): void {
        global $DB;
        $lock = self::lock_user((int) $exe->id, $userid);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $key = ['exelearningid' => $exe->id, 'userid' => $userid, 'attempt' => $attempt];
                $tokens = $DB->get_fieldset_select(
                    'exelearning_attempt',
                    'DISTINCT sessiontoken',
                    'exelearningid = :exelearningid AND userid = :userid AND attempt = :attempt',
                    $key
                );
                $DB->delete_records('exelearning_attempt', $key);
                resume::attempt_deleted((int) $exe->id, $userid, $attempt, $tokens);
                exelearning_recalculate_user_grades($exe, $userid);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Resolve the attempt number for a page-load session.
     *
     * All auto-commits of the same page view share one $sessiontoken, so they
     * update the same attempt. The first commit of a fresh session allocates a
     * new attempt number (max for this user/activity + 1).
     *
     * @param int $exelearningid
     * @param int $userid
     * @param string $sessiontoken
     * @return int Attempt number to write to.
     */
    public static function resolve_attempt_number(
        int $exelearningid,
        int $userid,
        string $sessiontoken
    ): int {
        global $DB;

        if ($sessiontoken !== '') {
            // Matched on the token ALONE, deliberately, so a session keeps the one
            // attempt it started with even if the master grading switch changes
            // underneath it (DEC-124-03).
            //
            // Splitting the session into a second attempt when the switch moves was tried
            // and is wrong. The client accumulates its itemScores map and never clears it
            // — by design, so a failed POST cannot lose a score — so every later POST
            // re-sends everything captured earlier in the sitting. The server cannot tell
            // which entries were earned before the switch and which after, so the new
            // attempt would be a clean vessel for mixed content. Measured: the split
            // produced "attempt=2 item=1 raw=95 gradable=1" and published 95.
            //
            // Reloading the page mints a new token and a clean attempt, which is the
            // supported way to start a fresh sitting (DEC-126-01).
            $existing = $DB->get_field('exelearning_attempt', 'attempt', [
                'exelearningid' => $exelearningid,
                'userid'        => $userid,
                'sessiontoken'  => $sessiontoken,
            ], IGNORE_MULTIPLE);
            if ($existing !== false) {
                return (int) $existing;
            }
        }

        $max = (int) $DB->get_field_sql(
            "SELECT COALESCE(MAX(attempt), 0) FROM {exelearning_attempt}
                  WHERE exelearningid = ? AND userid = ?",
            [$exelearningid, $userid]
        );
        return $max + 1;
    }

    /**
     * Record (insert or update) one item result inside an attempt.
     *
     * Upsert keyed by (exelearningid, userid, attempt, itemnumber) so repeated
     * auto-commits in the same session refine the same row instead of piling up.
     *
     * @param int $exelearningid
     * @param int $userid
     * @param int $attempt Attempt number from resolve_attempt_number().
     * @param int $itemnumber 0=overall, >0=iDevice.
     * @param float $rawscore
     * @param float $maxscore
     * @param string $status completed|passed|failed|incomplete
     * @param string $sessiontoken
     * @param bool $gradable False when the activity was not graded at the time (DEC-124-03):
     *        the row still feeds completion and the report, but the aggregation ignores it.
     */
    public static function record_item(
        int $exelearningid,
        int $userid,
        int $attempt,
        int $itemnumber,
        float $rawscore,
        float $maxscore,
        string $status,
        string $sessiontoken,
        bool $gradable = true
    ): void {
        global $DB;

        $now = time();
        $scaled = ($maxscore > 0) ? max(0.0, min(1.0, $rawscore / $maxscore)) : 0.0;

        // A row written while the activity was not graded is completion-only
        // (DEC-124-03): it stays in the report, but the aggregation queries below exclude
        // it, so re-enabling grading never turns work done during the ungraded period
        // into a mark.
        //
        // Since DEC-126-01 no production caller passes false — with grading off
        // ingest() returns before recording anything — so everything below now applies
        // only to rows earlier versions wrote and to restored backups carrying them.
        //
        // The flag belongs to the ATTEMPT, not to the individual row, and it can be
        // lowered but never raised. An attempt is one learner sitting, and its rows are
        // written across it: the itemnumber=0 row on every autocommit, an itemnumber>0
        // row the first time each iDevice is routed. If the switch is turned on
        // mid-sitting, the per-iDevice rows that apply_one() then inserts would otherwise
        // arrive gradable inside an attempt whose work was done ungraded — and they carry
        // exactly the accumulated client scores the ungraded period produced.
        //
        // So the rule runs in both directions over the WHOLE attempt: if any row of it is
        // already completion-only then so is this one, and the first ungraded write takes
        // every row already there down with it.
        //
        // Asking one arbitrary row for the attempt's gradability is not the same thing —
        // IGNORE_MULTIPLE has no ORDER BY, so a mixed attempt would answer differently
        // depending on which row the database returned. A mixed attempt must not be
        // reachable in the first place: count_user_attempts() charges maxattempt for an
        // attempt if ANY of its rows is gradable, so a mixed one would keep consuming the
        // cap and could still be republished when grading returns.
        $attemptkey = [
            'exelearningid' => $exelearningid,
            'userid'        => $userid,
            'attempt'       => $attempt,
        ];
        $attemptungraded = $DB->record_exists('exelearning_attempt', $attemptkey + ['gradable' => 0]);
        $gradableflag = ($gradable && !$attemptungraded) ? 1 : 0;
        if ($gradableflag === 0 && $DB->record_exists('exelearning_attempt', $attemptkey + ['gradable' => 1])) {
            // A session that has crossed the switch is spent: take the rows this POST does
            // not touch down too. In PERITEM the ungraded POST rewrites only the overall
            // row — the objectid filter empties itemscores, so apply_one() never runs —
            // and the per-iDevice rows would otherwise survive as gradable.
            $DB->set_field('exelearning_attempt', 'gradable', 0, $attemptkey);
        }

        $existing = $DB->get_record('exelearning_attempt', [
            'exelearningid' => $exelearningid,
            'userid'        => $userid,
            'attempt'       => $attempt,
            'itemnumber'    => $itemnumber,
        ]);

        if ($existing) {
            // Lowered, never raised: $gradableflag is already resolved against the whole
            // attempt above. It matters because the four lines below REPLACE the score
            // rather than appending, so a write carrying ungraded-period data must take
            // the row down with it, or the row would claim to be gradable while holding a
            // score earned outside assessment.
            $existing->gradable     = $gradableflag;
            $existing->rawscore     = $rawscore;
            $existing->maxscore     = $maxscore;
            $existing->scaledscore  = $scaled;
            $existing->status       = $status;
            $existing->sessiontoken = $sessiontoken;
            $existing->timemodified = $now;
            $DB->update_record('exelearning_attempt', $existing);
        } else {
            $DB->insert_record('exelearning_attempt', (object) [
                'exelearningid' => $exelearningid,
                'userid'        => $userid,
                'attempt'       => $attempt,
                'itemnumber'    => $itemnumber,
                'rawscore'      => $rawscore,
                'maxscore'      => $maxscore,
                'scaledscore'   => $scaled,
                'status'        => $status,
                'gradable'      => $gradableflag,
                'sessiontoken'  => $sessiontoken,
                'timecreated'   => $now,
                'timemodified'  => $now,
            ]);
        }
    }

    /**
     * Aggregate a user's attempts for one item into a single scaled score.
     *
     * @param int $exelearningid
     * @param int $userid
     * @param int $itemnumber
     * @param int $grademethod One of the GRADE_* constants.
     * @return float|null Scaled score (0..1) or null when there are no attempts.
     */
    public static function aggregate_scaled(
        int $exelearningid,
        int $userid,
        int $itemnumber,
        int $grademethod
    ): ?float {
        global $DB;

        $scaled = $DB->get_fieldset_sql(
            "SELECT scaledscore FROM {exelearning_attempt}
                  WHERE exelearningid = ? AND userid = ? AND itemnumber = ? AND gradable = 1
               ORDER BY attempt ASC",
            [$exelearningid, $userid, $itemnumber]
        );
        return self::aggregate_values(array_map('floatval', $scaled), $grademethod);
    }

    /**
     * Reduce an ordered list of scaled scores to a single grade (DEC-0-07).
     *
     * Pure aggregation shared by the per-user-per-item path (aggregate_scaled())
     * and the batch recalculation path (exelearning_recalculate_grades_for_users()
     * in lib.php). Scores must already be ordered by attempt ASC so FIRST/LAST
     * pick the correct attempt.
     *
     * @param float[] $scaled Scaled scores (0..1) ordered by attempt ASC.
     * @param int $grademethod One of the GRADE_* constants.
     * @return float|null Aggregated scaled score (0..1) or null for no attempts.
     */
    public static function aggregate_values(array $scaled, int $grademethod): ?float {
        if (empty($scaled)) {
            return null;
        }

        switch ($grademethod) {
            case self::GRADE_AVERAGE:
                return array_sum($scaled) / count($scaled);
            case self::GRADE_FIRST:
                return reset($scaled);
            case self::GRADE_LAST:
                return end($scaled);
            case self::GRADE_LOWEST:
                return min($scaled);
            case self::GRADE_HIGHEST:
            default:
                return max($scaled);
        }
    }

    /**
     * Fetch every scaled score for an activity grouped by user and item.
     *
     * One query replacing the per-user-per-item SELECTs of the bulk grade
     * recalculation. Scores are ordered by attempt ASC inside each group so
     * aggregate_values() (DEC-0-07) sees the same ordering aggregate_scaled()
     * uses.
     *
     * @param int $exelearningid
     * @param int[] $userids Users to fetch; empty array fetches nothing.
     * @return array<int,array<int,float[]>> userid => itemnumber => scaled scores.
     */
    public static function fetch_scaled_by_user_item(int $exelearningid, array $userids): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['exeid'] = $exelearningid;

        $rs = $DB->get_recordset_sql(
            "SELECT id, userid, itemnumber, scaledscore FROM {exelearning_attempt}
                  WHERE exelearningid = :exeid AND userid $insql AND gradable = 1
               ORDER BY userid, itemnumber, attempt ASC",
            $params
        );
        $byuser = [];
        foreach ($rs as $row) {
            $byuser[(int) $row->userid][(int) $row->itemnumber][] = (float) $row->scaledscore;
        }
        $rs->close();

        return $byuser;
    }
}
