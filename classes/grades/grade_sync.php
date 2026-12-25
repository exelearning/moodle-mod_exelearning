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
 * Gradebook synchronisation for mod_exelearning.
 *
 * Extracted verbatim from lib.php (DEC-71-01). It detects the gradable iDevices in
 * the stored package, registers/soft-deletes the matching Moodle grade items
 * (multi-itemnumber pattern, capped at gradeitems::MAX_ITEMNUMBER), reports the
 * change delta, warns the teacher when a graded re-upload alters the gradable set
 * with attempts already present (DEC-12-01), and re-publishes grades from the
 * attempt history. No grade math changed — every grade_update() call and guard is
 * preserved; lib.php keeps thin delegators with the original `exelearning_*`
 * signatures so every caller (view.php, editor/*, mod_form.php, migration) is
 * unchanged.
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_exelearning\grades;

use context;
use context_module;
use core_text;
use html_writer;
use mod_exelearning\local\attempts;
use mod_exelearning\local\package;
use mod_exelearning\local\package_manager;
use moodle_url;
use stdClass;

/**
 * Detects gradable iDevices and synchronises/publishes the gradebook.
 */
final class grade_sync {
    /** Seconds a viewer waits before retrying the failed sync of a revision. */
    public const RETRY_DELAY = 300;

    /**
     * Detects gradable iDevices in the stored package and synchronises grade items.
     *
     * Returns the change delta against the previously synced state so callers can
     * warn the teacher when editing a graded package alters the gradable set
     * (DEC-12-01). "changed" means the same objectid whose content block hash
     * differs, i.e. an in-place options/scoring edit.
     *
     * "capped" counts gradable iDevices that could not be registered because the
     * package exceeds gradeitems::MAX_ITEMNUMBER, "unusable" those whose id cannot
     * identify a column (see {@see self::identity()}), and "incomplete" is 1 when
     * content.xml could not be fully read, in which case no column was removed.
     * warn_if_capped() and warn_about_detection() turn them into teacher notices.
     *
     * Every gradebook write and the scanned-revision marker commit together: a sync
     * that fails part way leaves the gradebook as it was and the revision unmarked,
     * so the next view or save runs it again. A package that cannot be read is
     * marked like any other, since reading the same revision again gives the same
     * result; the next saved revision is scanned afresh.
     *
     * @param int $exelearningid
     * @param int|null $contextid
     * @return array{added:int,removed:int,changed:int,capped:int,unusable:int,incomplete:int}
     */
    public static function sync(int $exelearningid, ?int $contextid = null): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');

        $delta = ['added' => 0, 'removed' => 0, 'changed' => 0, 'capped' => 0, 'unusable' => 0, 'incomplete' => 0];

        $instance = $DB->get_record('exelearning', ['id' => $exelearningid], '*', MUST_EXIST);

        if ($contextid === null) {
            $cm = get_coursemodule_from_instance('exelearning', $exelearningid);
            if (!$cm) {
                return $delta;
            }
            $contextid = context_module::instance($cm->id)->id;
        }
        $context = context::instance_by_id($contextid);

        $transaction = $DB->start_delegated_transaction();
        try {
            $scanned = self::apply($instance, $context, $delta);
            // Record that this revision has been scanned, even when it has no
            // gradable iDevice or grading is off. Without this marker the view.php
            // self-heal re-extracts and re-parses the whole ELPX, under the package
            // lock, on EVERY view of such an activity. Stored as max(revision, 1)
            // so a package with revision=0 (e.g. a programmatic Playground upload)
            // is still marked as scanned. Nothing is marked when there is no
            // package yet: a later programmatic upload must still be scanned.
            if ($scanned) {
                $DB->set_field('exelearning', 'gradesyncrev', max((int) $instance->revision, 1), ['id' => $exelearningid]);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        return $delta;
    }

    /**
     * Syncs the grade items of a package that is already live, where a failure must
     * not undo its save or keep its content from the learner.
     *
     * The failed sync rolled back and left the revision unmarked, so it runs again:
     * at once when the activity or its package is saved again, and on a view only
     * once {@see self::may_retry()} allows it. A teacher who can edit the activity is
     * told the package is saved but its columns are not; the cause goes to the
     * developer log, never to the page.
     *
     * @param stdClass $instance Activity row with its id and current revision.
     * @param int $contextid Module context id.
     * @return array|null The delta of {@see self::sync()}, or null when it failed.
     * @throws \moodle_exception When the caller is inside a transaction: Moodle rolls
     *         back every level when one does, so the caller cannot go on as if only
     *         this sync had failed.
     */
    public static function sync_live(stdClass $instance, int $contextid): ?array {
        global $DB;

        try {
            return self::sync((int) $instance->id, $contextid);
        } catch (\moodle_exception $e) {
            if ($DB->is_transaction_started()) {
                throw $e;
            }
            debugging('mod_exelearning: grade items could not be synced: ' . $e->getMessage(), DEBUG_DEVELOPER);
            \cache::make('mod_exelearning', 'gradesyncretry')->set(self::retry_key($instance), time());
            if (has_capability('moodle/course:manageactivities', context::instance_by_id($contextid))) {
                \core\notification::warning(get_string('gradesyncfailed', 'mod_exelearning'));
            }
            return null;
        }
    }

    /**
     * Whether a viewer may retry the sync of the instance's current revision.
     *
     * A failure that persists (a gradebook the sync cannot write, say) would
     * otherwise make every view take the package lock and repeat the scan. The
     * failure time is kept per instance and revision in an application cache, so
     * one viewer retries per RETRY_DELAY across the site, a new revision is not
     * held back by the failure of an older one, and a cache purge lifts the wait.
     *
     * @param stdClass $instance Activity row with its id and current revision.
     * @return bool False while a recent failure of this revision waits.
     */
    public static function may_retry(stdClass $instance): bool {
        $failed = \cache::make('mod_exelearning', 'gradesyncretry')->get(self::retry_key($instance));
        return $failed === false || (int) $failed <= time() - self::RETRY_DELAY;
    }

    /**
     * Cache key of the sync failures of an instance's current revision.
     *
     * @param stdClass $instance Activity row with its id and current revision.
     * @return string The key.
     */
    private static function retry_key(stdClass $instance): string {
        return (int) $instance->id . '_' . (int) $instance->revision;
    }

    /**
     * Writes the grade items of one sync; see {@see self::sync()}.
     *
     * @param stdClass $instance The exelearning instance row.
     * @param context $context Module context.
     * @param array $delta Change counters, updated in place.
     * @return bool False when there is no stored package, so nothing was scanned.
     */
    private static function apply(stdClass $instance, context $context, array &$delta): bool {
        global $DB;

        // Master grading switch (DEC-13-07): when the activity is not graded, remove all
        // gradebook items (soft-delete our rows + delete the Moodle grade items, overall
        // included) and detect nothing. Attempt history (exelearning_attempt) is kept.
        if (empty($instance->gradeenabled)) {
            grade_item_manager::remove_all($instance);
            return true;
        }

        // Locate the ELPX in the 'package' filearea (any itemid: form=0,
        // Playground addModule=1, editor/save.php=revision).
        $elpx = package_manager::get_stored_package($context->id);
        if (!$elpx instanceof \stored_file) {
            return false;
        }

        $grademodel = (int) ($instance->grademodel ?? EXELEARNING_GRADEMODEL_PERITEM);

        // Canonical grade item (itemnumber=0) according to the grading model
        // (DEC-0-08, revised by DEC-25-01). The two models are now symmetric: OVERALL
        // shows only the aggregated column, PERITEM shows only the per-iDevice
        // columns. There is no longer a hidden overall stub in PERITEM — a hidden
        // item still shows (greyed) to teachers with moodle/grade:viewhidden and was
        // reported as a confusing "extra grade" (DEC-25-01). Completion-by-grade keeps
        // working the Moodle-native way: the teacher points completiongradeitemnumber
        // at a per-iDevice item (workshop model), or uses OVERALL mode to complete on
        // passing the activity as a whole (DEC-0-10). update_item() creates or updates
        // the overall column in OVERALL mode (model switches create a fresh column;
        // existing visibility belongs to the teacher), and in PERITEM mode deletes any
        // overall left over from a previous sync or from the legacy hidden-stub model.
        grade_item_manager::check_result(
            grade_item_manager::update_item($instance),
            $grademodel === EXELEARNING_GRADEMODEL_OVERALL
        );

        // Detection. Only a complete reading may remove columns: a partial or failed
        // one says nothing about the iDevices it did not see.
        $scan = (new package($elpx))->scan_gradable_idevices();
        $complete = $scan['status'] === package::SCAN_COMPLETE;
        $delta['incomplete'] = $complete ? 0 : 1;

        $rows = $DB->get_records(
            'exelearning_grade_item',
            ['exelearningid' => $instance->id],
            'itemnumber ASC',
            'id, objectid, itemnumber, deleted, contenthash, name'
        );
        // Existing rows: an exact match first, so a row keeps its own column, then
        // one of the same identity. Two rows can share an identity only on
        // PostgreSQL, for rows written before the identity rule; the first wins.
        $exact = [];
        $folded = [];
        foreach ($rows as $row) {
            $exact[(string) $row->objectid] = $row;
            $identity = self::identity((string) $row->objectid);
            if ($identity !== null) {
                $folded[$identity] ??= $row;
            }
        }

        [$unique, $labelcount] = self::index_detected($instance, $scan['items'], $exact, $delta);

        $nextnum = (int) $DB->get_field_sql(
            "SELECT COALESCE(MAX(itemnumber),0) FROM {exelearning_grade_item}
                 WHERE exelearningid = ?",
            [$instance->id]
        );

        // Itemnumber => column name of every row that keeps a gradebook column.
        $active = [];
        $capwarned = false;
        foreach ($unique as $key => $d) {
            $shared = $labelcount[grade_item_manager::format_name($instance, $d)] > 1;
            $now = time();

            $newhash = $d->contenthash ?? null;

            // A row of the same identity takes the package's spelling, which the
            // tracker sends. No other row can hold that spelling: on PostgreSQL it
            // would have matched exactly, and on MySQL the unique index would see it
            // as this same row.
            $row = $exact[(string) $d->objectid] ?? $folded[$key] ?? null;
            if ($row !== null) {
                // An in-place options/scoring edit keeps the objectid but changes
                // the content block hash; a re-appearing (un-deleted) iDevice also
                // counts as a change worth flagging. Rows synced before this column
                // existed have a NULL hash: backfill silently, never flag, so the
                // first sync after upgrade does not warn on every iDevice.
                $oldhash = $row->contenthash ?? null;
                if (($oldhash !== null && $oldhash !== $newhash) || (int) $row->deleted === 1) {
                    $delta['changed']++;
                }
                $name = grade_item_manager::format_name($instance, $d, $shared ? (int) $row->itemnumber : null);
                // The id is stored as the package spells it: the tracker sends that.
                $row->objectid     = $d->objectid;
                $row->name         = $name;
                $row->idevicetype  = $d->idevicetype;
                $row->pageid       = $d->pageid;
                $row->deleted      = 0;
                $row->contenthash  = $newhash;
                $row->timemodified = $now;
                $DB->update_record('exelearning_grade_item', $row);
                $active[(int) $row->itemnumber] = $name;
                continue;
            }

            // Moodle 5.x can only label grade items whose itemnumber is declared
            // in the component mapping (gradeitems::MAX_ITEMNUMBER). Registering
            // beyond that creates columns Moodle cannot name, breaking the
            // completion-via-grade dropdown and Course overview labelling, so we
            // stop registering further iDevices once the cap is reached.
            if ($nextnum >= gradeitems::MAX_ITEMNUMBER) {
                $delta['capped']++;
                if (!$capwarned) {
                    debugging(
                        'mod_exelearning: package has more than '
                            . gradeitems::MAX_ITEMNUMBER
                            . ' gradable iDevices; the extra items are not registered '
                            . 'as gradebook columns.',
                        DEBUG_DEVELOPER
                    );
                    $capwarned = true;
                }
                continue;
            }
            // Backstop for rows stored before the identity rule (an accented id, say):
            // the database's own comparison tells whether the insert would collide.
            if ($DB->record_exists('exelearning_grade_item', ['exelearningid' => $instance->id, 'objectid' => $d->objectid])) {
                $delta['unusable']++;
                continue;
            }
            $nextnum++;
            $name = grade_item_manager::format_name($instance, $d, $shared ? $nextnum : null);
            $delta['added']++;
            $DB->insert_record('exelearning_grade_item', (object) [
                'exelearningid' => $instance->id,
                'itemnumber'    => $nextnum,
                'objectid'      => $d->objectid,
                'pageid'        => $d->pageid,
                'idevicetype'   => $d->idevicetype,
                'name'          => $name,
                'grademax'      => $instance->grademax ?? 100,
                'grademin'      => $instance->grademin ?? 0,
                'deleted'       => 0,
                'contenthash'   => $newhash,
                'timecreated'   => $now,
                'timemodified'  => $now,
            ]);
            $active[$nextnum] = $name;
        }
        if ($delta['unusable'] > 0) {
            debugging(
                'mod_exelearning: ' . $delta['unusable'] . ' gradable iDevice(s) have an id that is repeated '
                    . 'or unsupported; they are not registered as gradebook columns.',
                DEBUG_DEVELOPER
            );
        }

        // Rows whose iDevice was not seen. After a complete reading it is gone: mark
        // the row deleted AND remove its gradebook column (marking our own row is not
        // enough; the Moodle grade item only disappears when grade_update() is called
        // with ['deleted' => true]). Grade history in grade_grades is preserved.
        // After a partial or failed reading it may still be there: keep it, and give
        // it the column the current grading model calls for, below.
        foreach ($rows as $row) {
            if ($row->deleted || isset($active[(int) $row->itemnumber])) {
                continue;
            }
            if (!$complete) {
                $active[(int) $row->itemnumber] = $row->name;
                continue;
            }
            $delta['removed']++;
            $row->deleted = 1;
            $row->timemodified = time();
            $DB->update_record('exelearning_grade_item', $row);
            grade_item_manager::sync_column($instance, (int) $row->itemnumber, ['deleted' => true]);
        }

        foreach ($active as $itemnumber => $name) {
            $details = $grademodel === EXELEARNING_GRADEMODEL_OVERALL ? ['deleted' => true] : [
                'itemname' => $name,
                'gradetype' => GRADE_TYPE_VALUE,
                'grademax' => $instance->grademax ?? 100,
                'grademin' => $instance->grademin ?? 0,
                'display' => (int) ($instance->gradedisplaytype ?? GRADE_DISPLAY_TYPE_DEFAULT),
            ];
            grade_item_manager::sync_column($instance, $itemnumber, $details);
        }

        // Place the overall and every per-iDevice column under the configured grade
        // category (DEC-19-01); grade_update() above cannot do this itself.
        grade_item_manager::apply_category($instance);

        return true;
    }

    /**
     * Index usable iDevices and count shared labels before touching the gradebook.
     *
     * @param stdClass $instance Activity record.
     * @param array $detected Detected iDevices.
     * @param array $stored Stored rows keyed by their exact objectid.
     * @param array $delta Sync counters, updated for unusable identities.
     * @return array Pair of iDevices by identity and frequencies by label.
     */
    private static function index_detected(stdClass $instance, array $detected, array $stored, array &$delta): array {
        // Group the detected iDevices by identity: an id that cannot identify a
        // column, or that several iDevices share, registers none of them.
        $groups = [];
        foreach ($detected as $d) {
            $key = self::identity((string) $d->objectid);
            if ($key === null && isset($stored[(string) $d->objectid])) {
                // A column registered before the identity rule keeps working: the
                // tracker sends this exact id, and it still matches its row exactly.
                // The NUL prefix keeps it apart from every identity.
                $key = "\0" . $d->objectid;
            }
            if ($key === null) {
                $delta['unusable']++;
                continue;
            }
            $groups[$key][] = $d;
        }

        // Labels shared by several columns (same page and same title, or no title and
        // same type) get the stable itemnumber, so a teacher can tell them apart.
        $labelcount = [];
        $unique = [];
        foreach ($groups as $key => $group) {
            if (count($group) > 1) {
                // The tracker keys every score by the id, so one column would take
                // the score of whichever iDevice the browser reported last.
                $delta['unusable'] += count($group);
                continue;
            }
            $d = $group[0];
            // Clamp the other package-controlled fields to their column widths, so an
            // adversarial/overlong content.xml cannot throw a dml_write_exception
            // mid-sync (a student-facing fatal through the view.php self-heal) (B5,
            // DEC-34-01). pageid is char(191), idevicetype char(64).
            $d->idevicetype = core_text::substr((string) $d->idevicetype, 0, 64);
            $d->pageid      = ($d->pageid === null)
                ? null
                : core_text::substr((string) $d->pageid, 0, 191);
            // Only the start of these two goes in the names of the columns, which have 255
            // characters: a long one would be cleaned and copied whole for each column.
            $d->title       = core_text::substr((string) $d->title, 0, 1000);
            $d->pagename    = core_text::substr((string) $d->pagename, 0, 1000);
            $unique[$key] = $d;
            $label = grade_item_manager::format_name($instance, $d);
            $labelcount[$label] = ($labelcount[$label] ?? 0) + 1;
        }
        return [$unique, $labelcount];
    }

    /**
     * Identity of an iDevice id for the gradebook, or null when it cannot have one.
     *
     * eXeLearning generates the ids (`20250605150704QECQLQ`,
     * `idevice-1779989968114-sevb8qqdy`), and the tracker reports scores under the
     * id exactly as the package spells it. An id identifies a column only when it
     * is 1 to 191 printable ASCII characters without spaces: longer ones do not fit
     * the objectid column, and a shortened one would never match what the tracker
     * sends. Two ids are the same identity when they differ only in ASCII case,
     * because the unique (exelearningid, objectid) index ignores case on
     * MySQL/MariaDB (and accents and trailing spaces, which the character rule
     * excludes) but not on PostgreSQL: the rule must give one answer on both.
     *
     * @param string $objectid The id from content.xml or a stored row.
     * @return string|null Identity key, or null for an unusable id.
     */
    private static function identity(string $objectid): ?string {
        return preg_match('/^[\x21-\x7E]{1,191}$/', $objectid) ? strtolower($objectid) : null;
    }

    /**
     * Queues a teacher-facing warning when editing a graded package changed its
     * gradable set while student attempts already exist (DEC-12-01).
     *
     * mod_exelearning keeps the snapshot semantics of mod_scorm / mod_h5pactivity:
     * existing attempts and the grades derived from them are NOT recomputed when the
     * content changes — the scoring runs client-side, so the server cannot re-derive
     * a past attempt's score against the new content. Mirroring mod_scorm's
     * "confirmloosetracks" notice, we tell the teacher so they can reset attempts
     * from the report if the edited tasks make the old grades misleading.
     *
     * @param int $exelearningid
     * @param array $delta From sync(): keys added, removed, changed.
     * @param int|null $cmid Course module id, to link the attempts report.
     * @return void
     */
    public static function warn_if_stale(int $exelearningid, array $delta, ?int $cmid = null): void {
        $changes = (int) ($delta['added'] ?? 0)
            + (int) ($delta['removed'] ?? 0)
            + (int) ($delta['changed'] ?? 0);
        if ($changes === 0) {
            return;
        }
        if (!attempts::activity_has_attempts($exelearningid)) {
            return;
        }
        $message = get_string('gradesetchangedwarning', 'mod_exelearning');
        if ($cmid !== null) {
            $url = new moodle_url('/mod/exelearning/report.php', ['id' => $cmid]);
            $message .= ' ' . html_writer::link($url, get_string('attemptsreport', 'mod_exelearning'));
        }
        \core\notification::warning($message);
    }

    /**
     * Queues a teacher-facing warning when the package has more gradable iDevices
     * than gradeitems::MAX_ITEMNUMBER, so the cap is no longer silent (it was only a
     * developer-level debugging() call). The excess iDevices are not registered as
     * gradebook columns; the teacher should split the content into separate activities.
     *
     * @param array $delta From sync(): the "capped" key counts the dropped iDevices.
     * @return void
     */
    public static function warn_if_capped(array $delta): void {
        $capped = (int) ($delta['capped'] ?? 0);
        if ($capped <= 0) {
            return;
        }
        \core\notification::warning(get_string(
            'gradeitemcapexceeded',
            'mod_exelearning',
            gradeitems::MAX_ITEMNUMBER
        ));
    }

    /**
     * Queues teacher-facing warnings when the gradable iDevices of a package could
     * not all be registered for reasons the teacher can fix in the package: an
     * unreadable or malformed content.xml (no column was removed, some may be
     * missing), or iDevices whose id is repeated or unsupported (they get no
     * column, so their results are not graded rather than graded under another
     * iDevice's column).
     *
     * @param array $delta From sync(): the "incomplete" and "unusable" keys.
     * @return void
     */
    public static function warn_about_detection(array $delta): void {
        if (!empty($delta['incomplete'])) {
            \core\notification::warning(get_string('gradesyncincomplete', 'mod_exelearning'));
        }
        $unusable = (int) ($delta['unusable'] ?? 0);
        if ($unusable > 0) {
            \core\notification::warning(get_string('gradeitemidsunusable', 'mod_exelearning', $unusable));
        }
    }

    /**
     * Re-publishes the activity's gradebook grades from the stored attempt history.
     *
     * This is the second half of the gradebook module contract: core's
     * grade_update_mod_grades() only re-syncs a module when BOTH
     * exelearning_grade_item_update() and exelearning_update_grades() exist. With
     * only the former declared, core did nothing (and logged "you have declared one
     * of ... but not both"), so course-reset "remove all grades", grade-item unlock
     * and user-undelete history recovery silently dropped every exelearning grade
     * while exelearning_attempt still held the data (B2b, DEC-34-01).
     *
     * Each user's grade is re-aggregated from exelearning_attempt with the current
     * grademethod/grademodel via grade_recalculator, so it is also the correct
     * primitive to call after a pure grademodel/grademethod change, which deletes and
     * recreates the gradebook columns empty (B2).
     *
     * @param stdClass $exelearning The activity instance row.
     * @param int $userid Recalculate a single user (0 = every user with attempts).
     * @return void
     */
    public static function update_grades(stdClass $exelearning, int $userid = 0): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');

        // Not graded (DEC-13-07): no grade items exist, so there is nothing to publish.
        if (empty($exelearning->gradeenabled)) {
            return;
        }

        if ($userid > 0) {
            grade_recalculator::recalculate_user($exelearning, $userid);
            return;
        }

        $userids = $DB->get_fieldset_sql(
            'SELECT DISTINCT userid FROM {exelearning_attempt} WHERE exelearningid = ?',
            [$exelearning->id]
        );
        if (empty($userids)) {
            return;
        }
        grade_recalculator::recalculate_for_users($exelearning, array_map('intval', $userids));
    }
}
