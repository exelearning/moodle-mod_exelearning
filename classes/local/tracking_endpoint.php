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
 * Web contract of the tracking endpoint (SEC-04).
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_exelearning\local;

use moodle_exception;
use moodle_url;

/**
 * Builds the browser-side tracker configuration and authenticates the requests it sends.
 *
 * Both halves of the same contract live here so the security invariant is reviewable in
 * one place: the session key travels in the JSON body of the POST, never in the endpoint
 * URL. A query-string sesskey is recorded verbatim by web-server access logs, reverse
 * proxies, browser history and diagnostic tooling, which turns a routine log dump into a
 * set of usable CSRF tokens; a POST body is not logged by any of them (SEC-04).
 *
 * The client side is js/scorm_tracker.js, which puts the key in the body it builds; the
 * server side is {@see self::require_body_sesskey()}, called by track.php after decoding
 * that body.
 */
final class tracking_endpoint {
    /**
     * Confirms the session key carried in a decoded JSON request body.
     *
     * Replaces require_sesskey() in the tracking endpoint: that helper reads the key
     * from the request parameters, which is exactly where it must no longer be. An
     * absent, empty or non-string value is rejected before calling confirm_sesskey(),
     * because confirm_sesskey() falls back to required_param('sesskey') when given an
     * empty value and would read the query string again.
     *
     * @param array $payload Decoded JSON request body.
     * @return void
     * @throws moodle_exception invalidsesskey when the key is absent, malformed or stale.
     */
    public static function require_body_sesskey(array $payload): void {
        $sesskey = (isset($payload['sesskey']) && is_string($payload['sesskey'])) ? $payload['sesskey'] : '';
        if ($sesskey === '' || !confirm_sesskey($sesskey)) {
            throw new moodle_exception('invalidsesskey');
        }
    }

    /**
     * Stores the package page a learner moved to and says what became of it (DEC-193-01).
     *
     * The viewer sends the position in its own request and sends it again, a few
     * times, until the answer says it need not: "stored"; "invalid" when it is not a
     * page of the package, which no retry changes; "ignored" for a preview or the
     * guest account, which leave no trace. A failure to store it (the learner's lock
     * stayed held) is thrown, and the error answer leaves the viewer to try again.
     *
     * @param \stdClass $exe The exelearning instance record.
     * @param \context $context The activity context.
     * @param int $userid The user the request is from.
     * @param array $payload The decoded request body.
     * @param bool $ispreview Whether the request is an authorised preview.
     * @return string|null What became of the position, or null when the request names none.
     */
    public static function store_location(
        \stdClass $exe,
        \context $context,
        int $userid,
        array $payload,
        bool $ispreview
    ): ?string {
        if (!isset($payload['location']) || !is_string($payload['location'])) {
            return null;
        }
        if ($ispreview || isguestuser($userid)) {
            return 'ignored';
        }
        return resume::save_location($exe, $context, $userid, $payload['location']) ? 'stored' : 'invalid';
    }

    /**
     * The HTTP status of a commit's answer.
     *
     * The attempt cap is a conflict (409), which no retry changes. A commit refused
     * because the learner's lock stayed held, or because the activity is still being
     * migrated, recorded nothing (503): the viewer keeps it and sends it again. Every
     * other answer, refused or not, is a 200 whose body says what became of the commit.
     *
     * @param array $result What track::ingest() returned.
     * @return int
     */
    public static function http_status(array $result): int {
        return match ($result['error'] ?? null) {
            'maxattemptsreached' => 409,
            'locktimeout', 'migrating' => 503,
            default => 200,
        };
    }

    /**
     * Builds the config handed to js/scorm_tracker.js createScormApi().
     *
     * @param int $cmid Course module id.
     * @param string $mode grading|preview (DEC-0-06).
     * @param string $session Attempt token, groups the writes of one attempt: a new one
     *        per page load, or the stored one when the visit continues an attempt.
     * @param array $resume What the visit resumes (DEC-193-01): `cmi` and `itemscores`
     *        (CMI values and results by objectid of the attempt it continues),
     *        `contentbase` and `location` (URL the package is served from and the package
     *        page the server remembers), `package` (the package served, named by its
     *        content hash). Empty when it resumes nothing.
     * @return array Config, JSON-encoded by the caller into the page.
     */
    public static function scorm_config(int $cmid, string $mode, string $session, array $resume = []): array {
        // The request's own identity comes first, so nothing in $resume can replace it.
        return [
            'cmid'     => $cmid,
            'trackurl' => self::endpoint_url('track.php', $cmid, $mode),
            'session'  => $session,
            'sesskey'  => sesskey(),
        ] + $resume;
    }

    /**
     * Builds a tracking endpoint URL, which carries routing parameters only.
     *
     * @param string $script Endpoint file name.
     * @param int $cmid Course module id.
     * @param string $mode grading|preview.
     * @return string Absolute URL with no session key in it.
     */
    private static function endpoint_url(string $script, int $cmid, string $mode): string {
        return (new moodle_url('/mod/exelearning/' . $script, ['id' => $cmid, 'mode' => $mode]))->out(false);
    }
}
