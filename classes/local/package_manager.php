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
 * Storage and extraction of the stored ELPX package (mod_exeweb style).
 *
 * Extracted verbatim from lib.php (DEC-71-01). It owns the lifecycle of the
 * `package` and `content` fileareas: save the uploaded ZIP, locate the stored
 * archive at any itemid, validate it, extract it to `content/{revision}/` and
 * apply the serve-time SCORM transforms. It complements {@see package} (which
 * only parses content.xml for gradable iDevices) — it does not duplicate it.
 * lib.php keeps thin delegators with the original function signatures so every
 * existing caller (view.php, editor/*, mod_form.php, migration) is unchanged.
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_exelearning\local;

use context_module;
use context_user;
use mod_exelearning\local\scorm\idevice_patch;
use mod_exelearning\local\scorm\scorm_injector;
use moodle_url;
use stdClass;

/**
 * Manages the stored ELPX package filearea and its extraction to content.
 */
final class package_manager {
    /**
     * Serializes package revision allocation, extraction and activation for an instance.
     *
     * Viewer refreshes, form updates and editor saves must hold the same lock until
     * pruning and grade synchronization finish, so none can consume another's staged ZIP.
     *
     * @param int $instanceid Activity instance id.
     * @return \core\lock\lock|null Acquired lock, or null when another writer is busy.
     */
    public static function get_package_lock(int $instanceid): ?\core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory('mod_exelearning');
        return $factory->get_lock('package_' . $instanceid, 5) ?: null;
    }

    /**
     * Refreshes extracted packages after the bundled SCORM runtime changes (DEC-105-01).
     *
     * Existing content is a stored copy, so replacing plugin assets alone does not
     * upgrade it. A new revision also invalidates cached HTML and runtime URLs.
     * Reuse the validated activation path: an unreadable source must leave the
     * previous content and revision available to the learner.
     *
     * @param int $contextid Module context id.
     * @param stdClass $instance Activity row; its revision is updated in place.
     */
    public static function refresh_runtime(int $contextid, stdClass $instance): void {
        global $DB;

        if (self::runtime_is_current($contextid, (int) $instance->revision)) {
            return;
        }
        $lock = self::get_package_lock((int) $instance->id);
        if (!$lock) {
            return;
        }
        try {
            // A previous viewer may already have refreshed this instance while we
            // waited. Read the pointer again before choosing or deleting a revision.
            $current = $DB->get_record('exelearning', ['id' => $instance->id], 'id, revision', MUST_EXIST);
            $instance->revision = (int) $current->revision;
            // Missing content keeps the existing viewer self-heal path and revision.
            $entry = get_file_storage()->get_file(
                $contextid,
                'mod_exelearning',
                'content',
                $current->revision,
                '/',
                'index.html'
            );
            if (!$entry) {
                return;
            }
            if (self::runtime_is_current($contextid, (int) $current->revision) || !self::get_stored_package($contextid)) {
                return;
            }
            try {
                // Pass only the revision fields: a runtime refresh must not write
                // back unrelated settings from a viewer's earlier instance snapshot.
                self::store_and_activate_revision($contextid, $current, (int) $current->revision + 1);
                $instance->revision = (int) $current->revision;
                // The new revision is live whatever the sync does: one that fails
                // leaves it unmarked for a later view or save.
                if (\mod_exelearning\grades\grade_sync::sync_live($instance, $contextid) !== null) {
                    $instance->gradesyncrev = $instance->revision;
                }
            } catch (\moodle_exception $e) {
                if ($e->errorcode !== 'migrateextractfailed') {
                    throw $e;
                }
                debugging('mod_exelearning: runtime refresh kept the previous revision after extraction failed.', DEBUG_DEVELOPER);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Recovers content and grade items a programmatic upload left unprocessed.
     *
     * Uploads that bypass exelearning_add_instance() (e.g. the Moodle Playground
     * `addModule`) store the ELPX without extracting it or scanning its grade items.
     * extract_stored() wipes the target revision first, so this takes the package lock
     * like {@see refresh_runtime()}: concurrent viewers and editor/form saves must not
     * delete each other's extraction. A busy lock or a corrupt package leaves the page
     * on its "no content" branch instead of throwing into the learner view.
     *
     * @param int $contextid Module context id.
     * @param stdClass $instance Activity row; its revision is refreshed in place.
     * @return \stored_file|null The servable index.html, or null when there is none.
     */
    public static function self_heal(int $contextid, stdClass $instance): ?\stored_file {
        global $DB;

        $fs = get_file_storage();
        $entry = $fs->get_file($contextid, 'mod_exelearning', 'content', (int) $instance->revision, '/', 'index.html') ?: null;
        // The gradesyncrev marker keeps content-only packages from being rescanned on
        // every view: grade_sync stamps max(revision, 1) once a revision is scanned.
        // A revision whose sync failed waits before a viewer takes the lock for it.
        $needssync = (int) $instance->gradesyncrev < max((int) $instance->revision, 1)
            && \mod_exelearning\grades\grade_sync::may_retry($instance);
        if (($entry && !$needssync) || !self::get_stored_package($contextid)) {
            return $entry;
        }
        $lock = self::get_package_lock((int) $instance->id);
        if (!$lock) {
            return $entry;
        }
        try {
            // Another request may have healed or replaced the package while we waited.
            $current = $DB->get_record('exelearning', ['id' => $instance->id], 'id, revision, gradesyncrev', MUST_EXIST);
            $instance->revision = (int) $current->revision;
            $entry = $fs->get_file($contextid, 'mod_exelearning', 'content', $instance->revision, '/', 'index.html') ?: null;
            if (!$entry) {
                try {
                    self::extract_stored($contextid, $instance->revision);
                    $entry = $fs->get_file($contextid, 'mod_exelearning', 'content', $instance->revision, '/', 'index.html')
                        ?: null;
                } catch (\moodle_exception $e) {
                    if ($e->errorcode !== 'migrateextractfailed') {
                        throw $e;
                    }
                    debugging('mod_exelearning: view self-heal could not extract the stored package.', DEBUG_DEVELOPER);
                }
            }
            if (
                (int) $current->gradesyncrev < max($instance->revision, 1)
                && \mod_exelearning\grades\grade_sync::may_retry($instance)
            ) {
                // The learner gets the content whatever the sync does.
                \mod_exelearning\grades\grade_sync::sync_live($instance, $contextid);
            }
            return $entry;
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether both extracted SCORM files match this plugin's bundled pair.
     *
     * @param int $contextid Module context id.
     * @param int $revision Extracted content revision.
     * @return bool True when no runtime refresh is needed or the bundled pair is unavailable.
     */
    private static function runtime_is_current(int $contextid, int $revision): bool {
        $fs = get_file_storage();
        $current = true;
        foreach (['SCORM_API_wrapper.js', 'SCOFunctions.js'] as $name) {
            $asset = __DIR__ . '/../../assets/scorm/' . $name;
            if (!is_file($asset)) {
                // As in extract_stored(), never attempt to install half a runtime.
                return true;
            }
            $file = $fs->get_file($contextid, 'mod_exelearning', 'content', $revision, '/libs/', $name);
            $current = $current && $file && $file->get_contenthash() === sha1_file($asset);
        }
        return $current;
    }

    /**
     * Saves the uploaded ELPX in the 'package' filearea and extracts it to 'content/{revision}/'.
     *
     * @param stdClass $data Form data (with `coursemodule`, `package` draftid, `revision`).
     */
    public static function save_and_extract(stdClass $data): void {
        global $USER;

        if (empty($data->package)) {
            return;
        }
        $context = context_module::instance($data->coursemodule);
        $fs = get_file_storage();

        // Safety net against destroying the stored package (B1, DEC-34-01). The
        // submitted value is a draft itemid that is non-empty even when it carries no
        // file; saving such an empty draft used to delete every stored package itemid
        // (the form reads itemid 0 but the embedded editor stores at itemid=revision),
        // leaving the activity with no content and the source .elpx unrecoverable.
        // When the incoming draft has no file but a package is already stored, keep
        // the existing one and just (re-)extract it to the current revision instead of
        // wiping it. data_preprocessing() seeds the draft from the stored package, so
        // a genuine settings save (or a real upload/replacement) still round-trips a
        // non-empty draft and falls through to the normal path below.
        $usercontext = context_user::instance($USER->id);
        $draftfiles = $fs->get_area_files(
            $usercontext->id,
            'user',
            'draft',
            (int) $data->package,
            'id',
            false
        );
        if (empty($draftfiles) && self::get_stored_package($context->id) !== null) {
            self::extract_stored($context->id, (int) $data->revision);
            return;
        }

        // 1) Stage the uploaded ZIP at 'package/{revision}/', NOT at itemid 0 (issue 73).
        // Staging at the new revision keeps the previously stored package (a different
        // itemid) untouched, so a corrupt replacement never overwrites the last good
        // source. The superseded package itemid is pruned by the caller only AFTER the
        // new revision validates (see exelearning_update_instance). get_stored_package()
        // is itemid-agnostic and returns the newest itemid, so the staged one wins here.
        $revision = (int) $data->revision;
        file_save_draft_area_files(
            $data->package,
            $context->id,
            'mod_exelearning',
            'package',
            $revision,
            ['subdirs' => 0, 'maxfiles' => 1]
        );

        // 2) Extract and validate the staged revision. On a corrupt/empty archive
        // extract_stored() throws (after rolling back its own partial content); drop the
        // staged package itemid so the previous package stays the newest one and the
        // activity keeps serving its last validated revision.
        try {
            self::extract_stored($context->id, $revision);
        } catch (\Throwable $e) {
            $fs->delete_area_files($context->id, 'mod_exelearning', 'package', $revision);
            throw $e;
        }
    }

    /**
     * Whether the installed content is an LMS export (SCORM or IMS) of eXeLearning.
     *
     * Those exports ship content.xml, so the upload form and the sibling migration
     * accept them, but their pages carry no website menu: the exporter leaves the
     * navigation to the LMS (exelearning issue 2477). Saving the activity from the
     * embedded editor rebuilds it as a website with its menu. An editor-saved .elpx
     * never contains the root imsmanifest.xml that marks them.
     *
     * @param int $contextid Module context id.
     * @param int $revision Installed content revision.
     * @return bool
     */
    public static function content_is_lms_export(int $contextid, int $revision): bool {
        return get_file_storage()->file_exists($contextid, 'mod_exelearning', 'content', $revision, '/', 'imsmanifest.xml');
    }

    /**
     * Locate the stored ELPX in the 'package' filearea WITHOUT assuming an itemid.
     *
     * The form upload stores it at itemid=0, but programmatic paths leave it at a
     * different itemid (e.g. the Moodle Playground `addModule`, which uploads with
     * `itemid: 1`, or `editor/save.php`, which uses the revision as itemid). We scan
     * ALL itemids and return the most recent file.
     *
     * @param int $contextid
     * @return \stored_file|null
     */
    public static function get_stored_package(int $contextid): ?\stored_file {
        $fs = get_file_storage();
        // Itemid=false means every itemid in the filearea.
        $files = $fs->get_area_files(
            $contextid,
            'mod_exelearning',
            'package',
            false,
            'itemid DESC, sortorder, filepath, filename',
            false
        );
        foreach ($files as $file) {
            if (!$file->is_directory()) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Whether a stored package archive is a real eXeLearning v4 package.
     *
     * Both `.elpx` and `.zip` are accepted on upload (DEC-16-01); the genuine marker is
     * a `content.xml` (ODE 2.0) entry at the archive root, which every eXeLearning v4
     * export contains. Used by mod_form to reject an arbitrary .zip at submit time.
     *
     * @param \stored_file $file The uploaded package (.elpx or .zip).
     * @return bool True when the archive contains content.xml at its root and is within
     *              the limits of what a package may unpack to.
     */
    public static function validate_content_xml(\stored_file $file): bool {
        return self::upload_error($file) === null;
    }

    /**
     * Says why an uploaded archive cannot be used, as the name of the error string.
     *
     * A project saved by eXeLearning 2.x (`.elp`) is a ZIP too, with `contentv3.xml`
     * where a v4 package has `content.xml`. It gets its own reason so the form can say
     * how to convert it instead of only calling the file invalid (exelearning issue
     * 2729). Converting it is the editor's job, not this plugin's (DEC-194-02).
     *
     * @param \stored_file $file The uploaded package (.elpx or .zip).
     * @return string|null `err_legacyelp`, `err_nocontentxml`, `migrateextractfailed` (it
     *                     would unpack to too much), or null for a v4 package.
     */
    public static function upload_error(\stored_file $file): ?string {
        $entries = $file->list_files(get_file_packer('application/zip'));
        $names = is_array($entries) ? array_column($entries, 'pathname') : [];
        if (in_array('content.xml', $names, true)) {
            return self::exceeds_unpack_limits($file, $entries) ? 'migrateextractfailed' : null;
        }
        return in_array('contentv3.xml', $names, true) ? 'err_legacyelp' : 'err_nocontentxml';
    }

    /**
     * Whether a package would unpack to more than any real one does.
     *
     * Moodle's packer has no limits. The largest real courses have 1,700 files, 100 folders,
     * paths of 140 characters and 12 times the size of their ZIP. The size is limited as a
     * ratio so that a course with long videos, which hardly compress, is never refused.
     *
     * @param \stored_file $file The package.
     * @param \stdClass[] $entries Its entries, from list_files().
     * @return bool
     */
    public static function exceeds_unpack_limits(\stored_file $file, array $entries): bool {
        if (count($entries) > 10000) {
            return true;
        }
        $room = max(10 * 1048576, 100 * $file->get_filesize());
        $folders = [];
        foreach ($entries as $entry) {
            $room -= $entry->size;
            // Moodle stores the folders of a path, with a slash on each side, and its name in 255 characters each.
            $path = "/$entry->pathname";
            $name = strrpos($path, '/') + 1;
            if (
                $entry->size < 0
                || $room < 0
                || \core_text::strlen(substr($path, 0, $name)) > 255
                || \core_text::strlen(substr($path, $name)) > 255
            ) {
                return true;
            }
            // It also stores a record for each folder.
            for ($dir = dirname($entry->pathname); $dir !== '.' && !isset($folders[$dir]); $dir = dirname($dir)) {
                $folders[$dir] = true;
            }
            if (count($folders) > 10000) {
                return true;
            }
        }
        return false;
    }

    /**
     * Extracts the ELPX already stored in `package` to `content/{revision}/`.
     *
     * Kept separate from save_and_extract() so it can be re-run WITHOUT a draft
     * itemid (e.g. the view.php self-heal when a programmatic upload such as the
     * Playground's `addModule` left the package in the 'package' filearea but did
     * not extract/sync it). Idempotent: clears previous content and re-extracts.
     *
     * @param int $contextid
     * @param int $revision
     */
    public static function extract_stored(int $contextid, int $revision): void {
        $fs = get_file_storage();

        // Locate the stored ZIP (any itemid).
        $package = self::get_stored_package($contextid);
        if (!$package instanceof \stored_file) {
            return;
        }

        $data = (object) ['revision' => $revision];
        $context = (object) ['id' => $contextid];

        // The packer stores at most the size each entry declares, so the list is enough
        // to refuse a package before anything is cleared or written.
        $packer = get_file_packer('application/zip');
        $entries = $package->list_files($packer);
        if (!is_array($entries) || self::exceeds_unpack_limits($package, $entries)) {
            throw new \moodle_exception('migrateextractfailed', 'mod_exelearning');
        }

        // 3) Clear ONLY the target revision and extract into it (issue 73). Passing the
        // itemid scopes the wipe to content/{revision}/, so sibling revisions — in
        // particular the last validated one — survive until the caller prunes them after
        // this revision is proven servable. Scoping it here also makes a re-run or the
        // view.php self-heal of the same revision idempotent.
        $fs->delete_area_files($context->id, 'mod_exelearning', 'content', (int) $data->revision);

        $package->extract_to_storage(
            $packer,
            $context->id,
            'mod_exelearning',
            'content',
            (int) $data->revision,
            '/'
        );

        // 4) Centralised valid-extraction guard. extract_to_storage() returns false on a
        // corrupt/empty archive WITHOUT throwing, so the content area is silently left
        // with no servable index.html. A genuine eXeLearning v4 package always extracts
        // an index.html entry at the root; its absence means the archive was corrupt or
        // not a real package, so fail loudly here rather than record an empty shell. This
        // is the single extraction engine behind every entry point (form upload, editor
        // save, view self-heal and migration via the lib.php delegator), so guarding it
        // here covers them all.
        $entry = $fs->get_file(
            $context->id,
            'mod_exelearning',
            'content',
            (int) $data->revision,
            '/',
            'index.html'
        );
        if (!$entry) {
            // Roll back this revision's partial/empty extraction so no non-servable shell
            // is left behind, and leave every other revision untouched: the previous
            // validated content (and the DB revision pointer that still points at it)
            // survives a corrupt replacement (issue 73).
            $fs->delete_area_files($context->id, 'mod_exelearning', 'content', (int) $data->revision);
            throw new \moodle_exception('migrateextractfailed', 'mod_exelearning');
        }

        // Ensure index.html is set as mainfile (for the file browser).
        file_set_sortorder(
            $context->id,
            'mod_exelearning',
            'content',
            (int) $data->revision,
            '/',
            'index.html',
            1
        );

        // 5) Install the plugin's own SCORM 1.2 runtime, ALWAYS, replacing whatever
        // the package carried. This activity grades with the runtime the plugin
        // ships and no other: a web export brings none at all, and a SCORM export
        // brings one of unknown vintage that would otherwise decide the marks this
        // plugin then has to read back. One runtime per eXeLearning version, and the
        // plugin's copy is the one that runs.
        //
        // The pair is installed together or not at all. Mixing the plugin's wrapper
        // with a package's SCOFunctions.js — which the previous per-file loop could
        // do — pairs files written against different wrapper versions, a combination
        // neither project tests.
        $runtimefiles = ['SCORM_API_wrapper.js', 'SCOFunctions.js'];
        $runtimepaths = [];
        foreach ($runtimefiles as $shimname) {
            $assetpath = __DIR__ . '/../../assets/scorm/' . $shimname;
            if (!is_file($assetpath)) {
                // Never install half a runtime; leave the package untouched instead.
                $runtimepaths = [];
                break;
            }
            $runtimepaths[$shimname] = $assetpath;
        }
        foreach ($runtimepaths as $shimname => $assetpath) {
            $present = $fs->get_file(
                $context->id,
                'mod_exelearning',
                'content',
                (int) $data->revision,
                '/libs/',
                $shimname
            );
            if ($present) {
                $present->delete();
            }
            $fs->create_file_from_pathname([
                'contextid' => $context->id,
                'component' => 'mod_exelearning',
                'filearea'  => 'content',
                'itemid'    => (int) $data->revision,
                'filepath'  => '/libs/',
                'filename'  => $shimname,
            ], $assetpath);
        }

        // 6) Inject <script src="libs/SCORM_API_wrapper.js"></script> into the
        // package HTML files. eXeLearning v4 only loads the wrapper on-demand when
        // the user clicks "Save score", but before that (in libs/common.js:1052) it
        // already checks `typeof pipwerks === 'undefined'` to decide whether to show
        // the "not a SCORM package" message or the save-score bar. By forcing the
        // load at page-load time, that check passes and the iDevice recognises the
        // SCORM environment.
        scorm_injector::inject($context->id, (int) $data->revision);

        // 7) Make the two iDevices that gate their score-save on the `exe-scorm` body
        // class also save in this web-export embedding (issue #13). All other gradable
        // iDevices save on `isScorm > 0` alone; only `form` and `scrambled-list` add a
        // `body.hasClass('exe-scorm')` condition, which is absent here (we serve a web
        // export). We drop that condition from their save guard at serve time.
        idevice_patch::patch($context->id, (int) $data->revision);
    }

    /**
     * Extracts the staged package, then advances the DB revision pointer and prunes the
     * superseded revision — all only after the new revision validates (issue 73).
     *
     * Shared by the embedded editor (editor/save.php), which has already stored the new
     * package at `package/{newrevision}/`. extract_stored() validates the new revision and
     * throws on a corrupt/empty archive (rolling back its own partial content) BEFORE the
     * pointer moves, so a failed save leaves the previous package + content (and the stored
     * revision) intact; the caller drops the staged package in its own catch. On success
     * the pointer is moved first and the old revision is pruned only afterwards, so no
     * concurrent reader ever sees a gap (the pointed-at revision always has content).
     *
     * @param int $contextid Module context id.
     * @param \stdClass $exelearning Instance row (mutated: revision is set and persisted).
     * @param int $newrevision The staged revision to activate.
     */
    public static function store_and_activate_revision(int $contextid, \stdClass $exelearning, int $newrevision): void {
        global $DB;

        // Validate the staged revision; throws (leaving every other revision intact) if corrupt.
        self::extract_stored($contextid, $newrevision);

        // Validated: advance the stored pointer, then prune the superseded revision.
        $exelearning->revision = $newrevision;
        $DB->update_record('exelearning', $exelearning);
        self::prune_content_revisions($contextid, $newrevision);
        $package = self::get_stored_package($contextid);
        if ($package instanceof \stored_file) {
            self::prune_package_revisions($contextid, (int) $package->get_itemid());
        }
    }

    /**
     * Stores a package exported by the embedded editor as the next revision and activates it.
     *
     * Core of editor/save.php, kept here so it is testable. The package is staged at
     * `package/{revision + 1}/` and handed straight to store_and_activate_revision(), which
     * is the only extraction: nothing touches the content area before the new revision
     * validates, so a corrupt save leaves the live revision servable (issue 73). On
     * failure the staged package is dropped and the exception rethrown.
     *
     * The upload is subject to the same site/course size limit as the form filepicker
     * (SEC-006); users with moodle/course:ignorefilesizelimits bypass it, as in core.
     *
     * @param \context $context Module context.
     * @param \stdClass $exelearning Instance row, freshly read under the package lock (mutated).
     * @param string $pathname Local path of the uploaded package.
     * @param string $filename Uploaded file name (already cleaned).
     * @param \stdClass $user The saving user.
     * @throws \moodle_exception maxbytesfile when the package exceeds the upload limit.
     */
    public static function save_editor_package(
        \context $context,
        \stdClass $exelearning,
        string $pathname,
        string $filename,
        \stdClass $user
    ): void {
        global $CFG, $DB;
        $coursebytes = (int) $DB->get_field('course', 'maxbytes', ['id' => $exelearning->course]);
        $maxbytes = get_user_max_upload_file_size($context, $CFG->maxbytes, $coursebytes, 0, $user);
        if ($maxbytes != USER_CAN_IGNORE_FILE_SIZE_LIMITS && $maxbytes > 0 && filesize($pathname) > $maxbytes) {
            throw new \moodle_exception('maxbytesfile', 'error', '', (object) [
                'file' => $filename,
                'size' => display_size($maxbytes),
            ]);
        }
        $newrevision = (int) $exelearning->revision + 1;
        $newpackage = get_file_storage()->create_file_from_pathname([
            'contextid' => $context->id,
            'component' => 'mod_exelearning',
            'filearea' => 'package',
            'itemid' => $newrevision,
            'filepath' => '/',
            'filename' => $filename,
            'userid' => $user->id,
            'source' => $filename,
            'author' => fullname($user),
            'license' => 'unknown',
        ], $pathname);

        $exelearning->timemodified = time();
        $exelearning->usermodified = $user->id;
        try {
            self::store_and_activate_revision($context->id, $exelearning, $newrevision);
        } catch (\Throwable $e) {
            $newpackage->delete();
            throw $e;
        }
    }

    /**
     * Deletes every 'content' revision except the one to keep (issue 73).
     *
     * Called by the orchestrators AFTER the DB revision pointer has advanced, so the kept
     * revision is the active one and removing the rest never strands a serving request.
     *
     * @param int $contextid Module context id.
     * @param int $keeprevision The content itemid (revision) to preserve.
     */
    public static function prune_content_revisions(int $contextid, int $keeprevision): void {
        self::prune_filearea_itemids($contextid, 'content', $keeprevision);
    }

    /**
     * Deletes every 'package' itemid except the one to keep (issue 73).
     *
     * @param int $contextid Module context id.
     * @param int $keepitemid The package itemid to preserve (the current stored package).
     */
    public static function prune_package_revisions(int $contextid, int $keepitemid): void {
        self::prune_filearea_itemids($contextid, 'package', $keepitemid);
    }

    /**
     * Removes every itemid of a filearea except the one to keep.
     *
     * @param int $contextid Module context id.
     * @param string $filearea The filearea ('content' or 'package').
     * @param int $keepitemid The itemid to preserve.
     */
    private static function prune_filearea_itemids(int $contextid, string $filearea, int $keepitemid): void {
        $fs = get_file_storage();
        $files = $fs->get_area_files($contextid, 'mod_exelearning', $filearea, false, 'itemid', false);
        $pruned = [];
        foreach ($files as $file) {
            $itemid = (int) $file->get_itemid();
            if ($itemid === $keepitemid || isset($pruned[$itemid])) {
                continue;
            }
            $pruned[$itemid] = true;
            $fs->delete_area_files($contextid, 'mod_exelearning', $filearea, $itemid);
        }
    }

    /**
     * Returns the URL of the ELPX stored in the 'package' filearea of an instance.
     *
     * Ported from mod_exeweb::exeweb_get_package_url() and adapted to this plugin:
     * filearea 'package', component 'mod_exelearning'. The itemid is taken from the
     * stored file (editor uploads use itemid = revision; form uploads use itemid = 0)
     * to build a URL servable via exelearning_pluginfile().
     *
     * @param stdClass $exelearning Instance record.
     * @param \context $context Module context.
     * @return moodle_url|null URL to the package file, or null if it does not exist.
     */
    public static function get_package_url($exelearning, $context): ?moodle_url {
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            $context->id,
            'mod_exelearning',
            'package',
            false,
            'itemid DESC, sortorder DESC, id ASC',
            false
        );
        $package = reset($files);
        if (!$package) {
            return null;
        }
        return moodle_url::make_pluginfile_url(
            $context->id,
            'mod_exelearning',
            'package',
            $package->get_itemid(),
            $package->get_filepath(),
            $package->get_filename()
        );
    }
}
