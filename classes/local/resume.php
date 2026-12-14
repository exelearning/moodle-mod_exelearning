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
 * must be one of the package's, the package must be the one the state was produced on,
 * and the attempt must still exist, be the learner's latest and be unfinished. Nothing
 * has to be cleaned up when the package is replaced. Deleting an attempt does need
 * attempt_deleted(): it drops the attempt's state and marker, keeps the page, and
 * revokes the attempt's session tokens.
 *
 * Every write to a learner's row happens under their lock (attempts::lock_user()), so
 * the location and the score requests, which travel separately, never both create it.
 */
final class resume {
    /**
     * Longest cmi.suspend_data stored. SCORM 1.2 sizes the element as CMIString4096 and
     * the current runtime honours it, but the legacy writer of older packages does not,
     * so the bound only keeps an abusive payload out of the database.
     */
    private const SUSPEND_DATA_LIMIT = 65535;

    /** Session tokens of deleted attempts listed per learner, the latest ones. */
    private const REVOKED_LIMIT = 20;

    /** Longest package-relative page path stored (the column length). */
    private const LOCATION_LIMIT = 255;

    /**
     * Largest results map stored, as JSON. Its titles come from the browser and go back
     * to it whole (the tracker compares them), so the bound is on the map and only keeps
     * an abusive payload out of the database.
     */
    private const RESULTS_LIMIT = 1048576;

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
     * @return bool Whether the location was stored; false only when it is not a page.
     * @throws \moodle_exception locktimeout when the learner's lock stays held: the
     *         location may be stored when sent again.
     */
    public static function save_location(\stdClass $exe, \context $context, int $userid, string $location): bool {
        if (!self::page_exists($exe, $context, $location)) {
            return false;
        }
        $lock = attempts::lock_user((int) $exe->id, $userid);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            self::save((int) $exe->id, $userid, ['location' => $location]);
        } finally {
            $lock->release();
        }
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
     * The package's state is kept only while the attempt is unfinished. Finishing is
     * recorded here, when it happens, and not worked out again on a later visit: a
     * gradable iDevice added to the package afterwards would make a finished attempt
     * look unfinished, and the visit would reopen a completed result. The results stay
     * either way, for a viewer still open on the attempt (see with_held_scores()).
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param int $userid The learner.
     * @param int $attempt The attempt the state belongs to.
     * @param string $status The attempt's overall status after the commit just recorded.
     * @param string $suspenddata The cmi.suspend_data of that commit.
     * @param array $itemscores The attempt's results, objectid => {scorepct, weighted,
     *        title[, at]}, already limited to the activity's own iDevices.
     * @param string $packagehash The package the commit's viewer runs (see package_hash()).
     * @return void
     */
    public static function save_state(
        \stdClass $exe,
        int $userid,
        int $attempt,
        string $status,
        string $suspenddata,
        array $itemscores,
        string $packagehash
    ): void {
        global $DB;

        // A viewer left open on an earlier attempt can still commit. The row describes
        // the learner's latest attempt, the only one a visit continues: leave it alone.
        $key = ['exelearningid' => $exe->id, 'userid' => $userid];
        if ($attempt < (int) $DB->get_field('exelearning_attempt', 'MAX(attempt)', $key)) {
            return;
        }
        // So can a viewer left open on an attempt the learner gave up (see
        // forget_attempt()): they asked for a new one, and this one stays given up.
        if ((int) $DB->get_field('exelearning_resume', 'attempt', $key) === -$attempt) {
            return;
        }
        $held = [];
        foreach ($itemscores as $objectid => $info) {
            if (is_array($info)) {
                // The exact shape and types the tracker compares its own captures with,
                // and when the result was given, for with_held_scores().
                $held[(string) $objectid] = [
                    'scorepct' => (float) ($info['scorepct'] ?? 0),
                    'weighted' => (float) ($info['weighted'] ?? 0),
                    'title'    => is_scalar($info['title'] ?? '') ? (string) ($info['title'] ?? '') : '',
                ] + (is_numeric($info['at'] ?? null) ? ['at' => (int) $info['at']] : []);
            }
        }
        $results = ($held !== []) ? json_encode($held) : false;
        if (!is_string($results) || strlen($results) > self::RESULTS_LIMIT) {
            $results = null;
        }
        $resumable = $results !== null && $suspenddata !== '' && strlen($suspenddata) <= self::SUSPEND_DATA_LIMIT
                && !self::is_finished($exe, $userid, $attempt, $status);
        self::save((int) $exe->id, $userid, [
            'attempt'     => $attempt,
            'packagehash' => $packagehash,
            'suspenddata' => $resumable ? $suspenddata : null,
            'itemscores'  => $results,
        ]);
    }

    /**
     * Adds to a commit's results the ones its attempt already holds.
     *
     * A visit that continues an attempt reuses its session token, so two viewers can be
     * open on the same attempt, each started with the results known when it loaded. The
     * overall score is recomputed from the map a commit brings: without this, a commit
     * from the viewer that loaded first would drop what the other recorded since.
     *
     * The commit's own value stands for an iDevice answered in its visit. For any other
     * iDevice the held result is the newer one: the commit can only carry what its
     * viewer was started with, or the 0 an unanswered iDevice seeds itself with.
     *
     * A viewer names every iDevice answered in it with each commit, so one left open
     * sends its earlier answers again. The held result stands for those too when it was
     * given later (`at`, the time of each answer on the browser's clock).
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param int $userid The learner.
     * @param int $attempt The attempt the commit writes to, which already has results.
     * @param array $itemscores The commit's results by objectid.
     * @param array|null $answered The iDevices answered in the commit's visit, keyed by
     *        objectid, or null when the client does not say.
     * @param string $packagehash The package the commit's viewer runs (see package_hash()).
     * @return array The results the attempt's overall score is recomputed from.
     */
    public static function with_held_scores(
        \stdClass $exe,
        int $userid,
        int $attempt,
        array $itemscores,
        ?array $answered,
        string $packagehash
    ): array {
        global $DB;
        if ($itemscores === []) {
            return $itemscores;
        }
        $stored = $DB->get_record(
            'exelearning_resume',
            ['exelearningid' => $exe->id, 'userid' => $userid],
            'attempt, packagehash, itemscores'
        );
        if (!$stored || (int) $stored->attempt !== $attempt || (string) $stored->packagehash !== $packagehash) {
            return $itemscores;
        }
        $held = json_decode((string) $stored->itemscores, true);
        foreach (is_array($held) ? $held : [] as $objectid => $info) {
            $mine = $itemscores[$objectid] ?? null;
            $answeredhere = is_array($mine) && ($answered === null || isset($answered[$objectid]));
            $earlier = $answeredhere && isset($mine['at'], $info['at']) && $mine['at'] < $info['at'];
            if (!$answeredhere || $earlier) {
                $itemscores[$objectid] = $info;
            }
        }
        return $itemscores;
    }

    /**
     * Names the package an activity serves: the content hash of its stored file.
     *
     * The state of an attempt belongs to the package it was produced on. The activity's
     * revision does not say which one that is: it also moves when the settings are
     * saved again or the runtime is refreshed, with the same package.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @return string 40 hexadecimal characters, or '' when no package is stored.
     */
    public static function package_hash(\stdClass $exe): string {
        $cm = get_coursemodule_from_instance('exelearning', $exe->id);
        $package = $cm ? package_manager::get_stored_package(\context_module::instance($cm->id)->id) : null;
        return $package ? $package->get_contenthash() : '';
    }

    /**
     * Whether a learner may give up their unfinished attempt and start another.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param int $userid The learner.
     * @return bool False once they have used every attempt allowed.
     */
    public static function can_start_new_attempt(\stdClass $exe, int $userid): bool {
        $maxattempt = (int) ($exe->maxattempt ?? 0);
        return $maxattempt === 0 || attempts::count_user_attempts((int) $exe->id, $userid) < $maxattempt;
    }

    /**
     * Stops continuing a learner's unfinished attempt: they asked for a new one.
     *
     * The attempt and its results stay as they are; only what a later visit would need
     * to continue it is dropped, so the choice survives a reload or the Back button.
     *
     * Refused once the learner has used every attempt allowed: no other could be
     * started, so the unfinished one would be lost to them.
     *
     * The attempt given up is remembered, as a negative number: a viewer still open on
     * it can go on committing, and save_state() must not make it resumable again.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param int $userid The learner.
     * Under the learner's lock: a commit creating their next attempt meanwhile would
     * otherwise have that attempt, not the one they saw, given up, and the allowance
     * checked against a count already out of date.
     *
     * @return bool Whether the attempt was given up.
     * @throws \moodle_exception locktimeout when the learner's lock stays held.
     */
    public static function forget_attempt(\stdClass $exe, int $userid): bool {
        global $DB;
        $lock = attempts::lock_user((int) $exe->id, $userid);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            if (!self::can_start_new_attempt($exe, $userid)) {
                return false;
            }
            $key = ['exelearningid' => $exe->id, 'userid' => $userid];
            $attempt = (int) $DB->get_field('exelearning_resume', 'attempt', $key);
            self::save((int) $exe->id, $userid, ['attempt' => -abs($attempt), 'suspenddata' => null, 'itemscores' => null]);
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Forgets the state of an attempt a teacher deleted; where the learner left off stays.
     *
     * The learner's next attempt takes the number of the deleted one when that was their
     * latest. Left in place, the marker of an attempt given up (a negative number, see
     * forget_attempt()) would make save_state() ignore that new attempt for good, and
     * the state of a deleted unfinished one would describe an attempt that is gone.
     *
     * The attempt's session tokens are revoked: a viewer still open on it would
     * otherwise record it again, under a new number, with everything it holds.
     * session_revoked() refuses them. The latest few are listed and the rest only
     * counted; issue_token() explains why that is enough.
     *
     * Runs under the learner's lock (attempts::delete_attempt()).
     *
     * @param int $exelearningid The activity instance id.
     * @param int $userid The learner.
     * @param int $attempt The attempt deleted.
     * @param string[] $tokens The session tokens the attempt was recorded under.
     * @return void
     */
    public static function attempt_deleted(int $exelearningid, int $userid, int $attempt, array $tokens = []): void {
        global $DB;
        $DB->execute(
            'UPDATE {exelearning_resume}
                SET attempt = 0, packagehash = NULL, suspenddata = NULL, itemscores = NULL, timemodified = ?
              WHERE exelearningid = ? AND userid = ? AND (attempt = ? OR attempt = ?)',
            [time(), $exelearningid, $userid, $attempt, -$attempt]
        );
        $tokens = array_filter(array_map('strval', $tokens), static fn(string $token) => $token !== '');
        $revoked = self::revocations($exelearningid, $userid);
        $tokens = array_values(array_diff(array_unique($tokens), $revoked['tokens']));
        if ($tokens === []) {
            return;
        }
        self::save($exelearningid, $userid, ['revokedtokens' => json_encode([
            'tokens' => array_slice(array_merge($revoked['tokens'], $tokens), -self::REVOKED_LIMIT),
            'count' => $revoked['count'] + count($tokens),
        ])]);
    }

    /**
     * Issues the session token of a viewer that starts a new attempt.
     *
     * The token ends with the number of tokens revoked for the learner so far. A token
     * is revoked only once it has recorded an attempt, so after it was issued: whether a
     * revocation the server no longer lists can concern it shows in that number
     * (session_revoked()). Without the number, a viewer left open across more deletions
     * than the list holds would record its deleted attempt again.
     *
     * @param int $exelearningid The activity instance id.
     * @param int $userid The learner.
     * @return string
     */
    public static function issue_token(int $exelearningid, int $userid): string {
        return random_string(20) . '_r' . self::revocations($exelearningid, $userid)['count'];
    }

    /**
     * Whether a commit's session token may not record: it belongs to an attempt a teacher
     * deleted, or it may.
     *
     * A listed token is refused. So is one that holds no attempt and was issued before a
     * revocation the server no longer lists: its viewer may be open on a deleted attempt,
     * or it may never have recorded anything, and the two cannot be told apart. Either
     * way a reload gives it a new token. A token issued elsewhere (an older viewer, or a
     * web service client, which chooses its own) carries no number, so only the list
     * applies to it.
     *
     * @param int $exelearningid The activity instance id.
     * @param int $userid The learner.
     * @param string $token The commit's session token.
     * @return bool
     */
    public static function session_revoked(int $exelearningid, int $userid, string $token): bool {
        global $DB;
        if ($token === '') {
            return false;
        }
        $revoked = self::revocations($exelearningid, $userid);
        if (in_array($token, $revoked['tokens'], true)) {
            return true;
        }
        $forgotten = $revoked['count'] - count($revoked['tokens']);
        return preg_match('/^[A-Za-z0-9]{20}_r(\d{1,9})$/', $token, $issued)
            && (int) $issued[1] < $forgotten
            && !$DB->record_exists(
                'exelearning_attempt',
                ['exelearningid' => $exelearningid, 'userid' => $userid, 'sessiontoken' => $token]
            );
    }

    /**
     * The learner's revoked session tokens: the latest ones, and how many there were.
     *
     * @param int $exelearningid The activity instance id.
     * @param int $userid The learner.
     * @return array{tokens: string[], count: int}
     */
    private static function revocations(int $exelearningid, int $userid): array {
        global $DB;
        $stored = json_decode((string) $DB->get_field(
            'exelearning_resume',
            'revokedtokens',
            ['exelearningid' => $exelearningid, 'userid' => $userid]
        ), true);
        if (is_array($stored) && array_is_list($stored)) {
            // The plain list an earlier development version stored.
            $stored = ['tokens' => $stored];
        }
        $tokens = array_values(array_filter((array) ($stored['tokens'] ?? []), 'is_string'));
        return ['tokens' => $tokens, 'count' => max(count($tokens), (int) ($stored['count'] ?? 0))];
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
        // The state describes the package it was produced on. A legacy payload names
        // page-local slots: on another package they can belong to other iDevices.
        if ((string) $stored->packagehash === '' || (string) $stored->packagehash !== self::package_hash($exe)) {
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
        if (self::is_finished($exe, $userid, $latest, (string) $overall->status)) {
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
     * @param int $attempt The attempt number.
     * @param string $status The attempt's overall status.
     * @return bool
     */
    private static function is_finished(\stdClass $exe, int $userid, int $attempt, string $status): bool {
        global $DB;
        if (!in_array($status, track::TERMINAL_STATUSES, true)) {
            return false;
        }
        $gradable = $DB->count_records('exelearning_grade_item', ['exelearningid' => $exe->id, 'deleted' => 0]);
        $answered = $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {exelearning_attempt} a
               JOIN {exelearning_grade_item} g ON g.exelearningid = a.exelearningid AND g.itemnumber = a.itemnumber
              WHERE a.exelearningid = ? AND a.userid = ? AND a.attempt = ? AND g.deleted = 0",
            [$exe->id, $userid, $attempt]
        );
        return $answered >= $gradable;
    }

    /**
     * Whether a location names a page of the package as currently served: its front
     * page or one under html/, the ones its menu leads to. Any other HTML file of the
     * package (an attached resource, an iDevice template) would reopen with no menu.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param \context $context The activity context.
     * @param string $location Package-relative path.
     * @return bool
     */
    private static function page_exists(\stdClass $exe, \context $context, string $location): bool {
        if (
            $location === '' || strlen($location) > self::LOCATION_LIMIT
                || $location !== clean_param($location, PARAM_PATH)
                || !preg_match('#^(index|html/[^/]+)\.html$#', $location)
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
        // The writers hold the learner's lock, so no other one creates the row meanwhile.
        $id = $DB->get_field('exelearning_resume', 'id', $key);
        if ($id === false) {
            $DB->insert_record('exelearning_resume', (object) ($key + $fields));
            return;
        }
        $DB->update_record('exelearning_resume', (object) (['id' => $id] + $fields));
    }
}
