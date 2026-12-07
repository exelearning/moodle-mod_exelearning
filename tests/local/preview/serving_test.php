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

namespace mod_exelearning\local\preview;

use advanced_testcase;

/**
 * Unit tests for the preview serving protocol/response helpers (contract v2).
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_exelearning\local\preview\serving
 */
final class serving_test extends advanced_testcase {
    /**
     * The emitted CSP MUST keep eXe core previewCspHeader()'s exact shape: a single
     * line, directives joined by "; ", no trailing ";", sandbox first. The sandbox adds
     * allow-downloads, which the bundled editor's preview iframe attribute already
     * grants, and worker-src allows blob:, so the previewed package's downloads
     * (the fflate-compressed "Download .elpx") are neither dropped nor stalled.
     */
    public function test_csp_header_is_byte_identical_to_core(): void {
        $expected = "sandbox allow-scripts allow-popups allow-forms allow-downloads; "
            . "default-src 'self'; "
            . "script-src 'self' 'unsafe-inline' 'unsafe-eval'; "
            . "style-src 'self' 'unsafe-inline'; "
            . "img-src 'self' data: blob: https:; "
            . "media-src 'self' data: blob: https:; "
            . "font-src 'self' data:; "
            . "connect-src 'self'; "
            . "worker-src 'self' blob:; "
            . "frame-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com; "
            . "child-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com; "
            . "object-src 'none'; "
            . "base-uri 'none'; "
            . "form-action 'self'; "
            . "frame-ancestors 'self'";
        $this->assertSame($expected, serving::csp_header());
        // The preview CSP is ALWAYS opaque: it must never carry allow-same-origin,
        // even if the published-content legacy escape hatch is enabled.
        putenv('EXELEARNING_UNSAFE_LEGACY_IFRAME=1');
        try {
            $this->assertStringNotContainsString('allow-same-origin', serving::csp_header());
        } finally {
            putenv('EXELEARNING_UNSAFE_LEGACY_IFRAME');
        }
    }

    /**
     * The Permissions-Policy is the 4-feature preview value.
     */
    public function test_permissions_policy(): void {
        $this->assertSame('camera=(), microphone=(), geolocation=(), payment=()', serving::permissions_policy());
    }

    /**
     * Base headers carry the hardening set and deliberately NOT Cache-Control
     * (that is tiered per resolution layer by the caller).
     */
    public function test_base_headers(): void {
        $headers = serving::base_headers();
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('no-referrer', $headers['Referrer-Policy']);
        $this->assertSame('*', $headers['Access-Control-Allow-Origin']);
        $this->assertArrayHasKey('Permissions-Policy', $headers);
        $this->assertArrayNotHasKey('Cache-Control', $headers);
    }

    /**
     * The sandbox CSP rides on every scriptable document type, not just HTML.
     */
    public function test_is_scriptable(): void {
        $this->assertTrue(serving::is_scriptable('text/html; charset=utf-8'));
        $this->assertTrue(serving::is_scriptable('image/svg+xml; charset=utf-8'));
        $this->assertTrue(serving::is_scriptable('application/xml'));
        $this->assertTrue(serving::is_scriptable('text/xml'));
        $this->assertTrue(serving::is_scriptable('application/xhtml+xml'));
        $this->assertFalse(serving::is_scriptable('text/css'));
        $this->assertFalse(serving::is_scriptable('image/png'));
        $this->assertFalse(serving::is_scriptable('application/javascript'));
    }

    /**
     * Content types mirror core: textual types (incl. svg/xml/js/json) get a
     * UTF-8 charset; binary types do not; unknown extensions fall back.
     */
    public function test_content_type_for(): void {
        $this->assertSame('text/html; charset=utf-8', serving::content_type_for('index.html'));
        $this->assertSame('image/svg+xml; charset=utf-8', serving::content_type_for('a/icon.svg'));
        $this->assertSame('text/css; charset=utf-8', serving::content_type_for('theme/content.css'));
        $this->assertSame('application/javascript; charset=utf-8', serving::content_type_for('libs/x.js'));
        $this->assertSame('application/json; charset=utf-8', serving::content_type_for('data.json'));
        $this->assertSame('application/xml; charset=utf-8', serving::content_type_for('feed.xml'));
        $this->assertSame('image/png', serving::content_type_for('img/photo.png'));
        $this->assertSame('video/mp4', serving::content_type_for('media/clip.mp4'));
        $this->assertSame('application/octet-stream', serving::content_type_for('blob.unknownext'));
    }

    /**
     * Path normalization is traversal-safe: it defaults to index.html, strips
     * leading slashes, resolves '.'/'..', and rejects escapes and NUL bytes.
     */
    public function test_normalize_content_path(): void {
        $this->assertSame('index.html', serving::normalize_content_path(''));
        $this->assertSame('foo/bar', serving::normalize_content_path('/foo/bar'));
        $this->assertSame('foo/bar', serving::normalize_content_path('///foo/bar'));
        $this->assertSame('b', serving::normalize_content_path('a/../b'));
        $this->assertSame('c', serving::normalize_content_path('a/b/../../c'));

        $this->assertNull(serving::normalize_content_path('../secret'));
        $this->assertNull(serving::normalize_content_path('a/../../secret'));
        $this->assertNull(serving::normalize_content_path('..'));
        $this->assertNull(serving::normalize_content_path("with\0nul"));
    }

    /**
     * The path is the name of a file, not a piece of a URL: the web server has decoded
     * a request before it gets here, and the name of a ZIP entry was never encoded. So
     * a percent sign, a hash and a question mark are characters of the name. Decoding
     * again, or cutting at the hash, would turn the name of one file into another.
     */
    public function test_normalize_content_path_takes_the_name_as_it_is(): void {
        foreach (['100% natural.jpg', 'Tema #1.pdf', 'what?.txt', 'a%20b.png', 'bad%zz', '%2e%2e%2fname'] as $name) {
            $this->assertSame($name, serving::normalize_content_path($name));
            $this->assertSame('img/' . $name, serving::normalize_content_path('/img/' . $name));
        }
    }

    /**
     * Bytes that are not UTF-8 are refused (an overlong '/', a lone continuation byte,
     * a lone surrogate), so they cannot stand for a separator further on. Valid names,
     * ASCII or not, resolve.
     */
    public function test_normalize_content_path_rejects_invalid_utf8(): void {
        $this->assertNull(serving::normalize_content_path("\xC0\xAF"));
        $this->assertNull(serving::normalize_content_path("a\xC0\xAFb"));
        $this->assertNull(serving::normalize_content_path("\x80"));
        $this->assertNull(serving::normalize_content_path("\xED\xA0\x80"));

        $this->assertSame('html/page-2.html', serving::normalize_content_path('html/page-2.html'));
        $this->assertSame("resum\u{00e9}.html", serving::normalize_content_path("resum\u{00e9}.html"));
    }

    /**
     * The route is the path after preview.php and nothing else. A `file` parameter
     * belongs to the page being previewed (a PDF viewer page is told its document that
     * way) and must not replace the route, as it does in get_file_argument(); and no
     * character of a file name is dropped, as PARAM_PATH drops an apostrophe.
     */
    public function test_request_path(): void {
        $id = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeffff0000';
        $_GET['file'] = '../doc.pdf';
        $server = ['SCRIPT_NAME' => '/mod/exelearning/preview.php', 'PATH_INFO' => "/{$id}/libs/pdfjs/viewer.html"];
        $this->assertSame("/{$id}/libs/pdfjs/viewer.html", serving::request_path($server));
        unset($_GET['file']);

        $server['PATH_INFO'] = "/{$id}/it's & co #1 100%.jpg";
        $this->assertSame("/{$id}/it's & co #1 100%.jpg", serving::request_path($server));
        // Some servers repeat the script in PATH_INFO.
        $server['PATH_INFO'] = "/mod/exelearning/preview.php/{$id}/index.html";
        $this->assertSame("/{$id}/index.html", serving::request_path($server));
        // IIS hands the path over still encoded, as get_file_argument() knows.
        $iis = ['SERVER_SOFTWARE' => 'Microsoft-IIS/10.0', 'PATH_INFO' => "/{$id}/a%20b.png"];
        $this->assertSame("/{$id}/a b.png", serving::request_path($iis));
        $this->assertSame('', serving::request_path([]));
    }

    /**
     * preview.php takes its route from request_path() and sends the answer through
     * send_body(), which streams a file (the entry-point script is out of coverage
     * scope, so this asserts the wiring at the source level).
     */
    public function test_serving_endpoint_reads_the_path_and_streams_the_answer(): void {
        $source = file_get_contents(__DIR__ . '/../../../preview.php');
        $this->assertStringContainsString('serving::request_path($_SERVER)', $source);
        $this->assertStringNotContainsString('get_file_argument', $source);
        $this->assertStringContainsString('serving::send_body($response)', $source);
        $this->assertStringNotContainsString("echo \$response['body']", $source);
    }

    /**
     * The authless serving endpoint must suppress debug output: any notice or
     * warning printed on a $CFG->debugdisplay-on site would prepend garbage to
     * the byte-exact preview/asset body (and could defeat the headers/CSP
     * contract). preview.php defines NO_DEBUG_DISPLAY before requiring config.
     */
    public function test_serving_endpoint_suppresses_debug_output(): void {
        $source = file_get_contents(__DIR__ . '/../../../preview.php');
        $this->assertNotFalse($source);
        $definepos = strpos($source, "define('NO_DEBUG_DISPLAY', true);");
        $requirepos = strpos($source, "require(__DIR__ . '/../../config.php');");
        $this->assertNotFalse($definepos, 'preview.php must define NO_DEBUG_DISPLAY');
        $this->assertNotFalse($requirepos);
        $this->assertLessThan($requirepos, $definepos, 'NO_DEBUG_DISPLAY must be defined before config.php');
    }

    /**
     * A single-range Range header parses to an inclusive window or a suffix
     * window; a syntactically valid but unsatisfiable single range is the
     * 'unsatisfiable' sentinel (416); no header, a malformed header, a multi-range
     * set, or a non-"bytes" unit are all ignored (null ⇒ a normal 200 full body).
     */
    public function test_parse_range(): void {
        $this->assertNull(serving::parse_range(null, 10));
        $this->assertNull(serving::parse_range('', 10));
        $this->assertSame(['start' => 2, 'end' => 4], serving::parse_range('bytes=2-4', 10));
        $this->assertSame(['start' => 2, 'end' => 9], serving::parse_range('bytes=2-', 10));
        $this->assertSame(['start' => 7, 'end' => 9], serving::parse_range('bytes=-3', 10));
        $this->assertSame(['start' => 2, 'end' => 9], serving::parse_range('bytes=2-100', 10));

        // Syntactically valid single ranges that cannot be satisfied → 416:
        // first-byte-pos >= length, and a zero suffix.
        $this->assertSame('unsatisfiable', serving::parse_range('bytes=99-', 10));
        $this->assertSame('unsatisfiable', serving::parse_range('bytes=-0', 10));

        // Ignored (served as full 200): non-"bytes" unit, multi-range, garbage,
        // "bytes=-" (no bounds), and an inverted spec (last < first, RFC-invalid).
        $this->assertNull(serving::parse_range('bytes=5-2', 10));
        // Structural invalidity wins over satisfiability: an inverted spec whose
        // first-byte-pos is ALSO beyond the body is ignored (200), never a 416.
        $this->assertNull(serving::parse_range('bytes=15-2', 10));
        $this->assertNull(serving::parse_range('bytes=-', 10));
        $this->assertNull(serving::parse_range('kilobytes=1-2', 10));
        $this->assertNull(serving::parse_range('bytes=0-1,3-4', 10));
        $this->assertNull(serving::parse_range('bytes=abc', 10));
        $this->assertNull(serving::parse_range('bytes=1-2-3', 10));
    }

    /**
     * If-None-Match matches any listed (optionally weak) tag or the wildcard.
     */
    public function test_if_none_match_matches(): void {
        $this->assertFalse(serving::if_none_match_matches(null, 'key'));
        $this->assertTrue(serving::if_none_match_matches('"key"', 'key'));
        $this->assertTrue(serving::if_none_match_matches('W/"key"', 'key'));
        $this->assertTrue(serving::if_none_match_matches('*', 'key'));
        $this->assertTrue(serving::if_none_match_matches('"x", "key"', 'key'));
        $this->assertFalse(serving::if_none_match_matches('"other"', 'key'));
    }

    /**
     * The 404 response carries base headers + no-store + a plain-text body and
     * never a CSP.
     */
    public function test_not_found(): void {
        $response = serving::not_found();
        $this->assertSame(404, $response['status']);
        $this->assertSame('no-store', $response['headers']['Cache-Control']);
        $this->assertSame('nosniff', $response['headers']['X-Content-Type-Options']);
        $this->assertSame('*', $response['headers']['Access-Control-Allow-Origin']);
        $this->assertArrayNotHasKey('Content-Security-Policy', $response['headers']);
        $this->assertSame('Not found', $response['body']);
    }

    /**
     * The capability-path split flags the bare-root form ("/{previewId}" and
     * "/{previewId}/") so the endpoint can redirect it, and otherwise returns the
     * previewId + the relative path (a leading slash is optional).
     */
    public function test_parse_capability_path(): void {
        $id = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeffff0000';

        $bare = serving::parse_capability_path('/' . $id);
        $this->assertSame($id, $bare['previewid']);
        $this->assertSame('', $bare['relpath']);
        $this->assertTrue($bare['bareroot']);
        $this->assertFalse($bare['trailingslash']);

        $bareslash = serving::parse_capability_path('/' . $id . '/');
        $this->assertSame($id, $bareslash['previewid']);
        $this->assertSame('', $bareslash['relpath']);
        $this->assertTrue($bareslash['bareroot']);
        $this->assertTrue($bareslash['trailingslash']);

        $withpath = serving::parse_capability_path('/' . $id . '/html/page-2.html');
        $this->assertSame($id, $withpath['previewid']);
        $this->assertSame('html/page-2.html', $withpath['relpath']);
        $this->assertFalse($withpath['bareroot']);
        $this->assertFalse($withpath['trailingslash']);

        // The leading slash is optional (get_file_argument may omit it).
        $noslash = serving::parse_capability_path($id . '/index.html');
        $this->assertSame($id, $noslash['previewid']);
        $this->assertSame('index.html', $noslash['relpath']);
        $this->assertFalse($noslash['bareroot']);
    }

    /**
     * The bare-root Location is RELATIVE and resolves to the session's index.html
     * against the request URL: "{previewId}/index.html" without a trailing slash,
     * just "index.html" with one.
     */
    public function test_bare_root_location(): void {
        $id = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeffff0000';
        $this->assertSame($id . '/index.html', serving::bare_root_location($id, false));
        $this->assertSame('index.html', serving::bare_root_location($id, true));
    }

    /**
     * The bare-root redirect is a 302 to index.html carrying the base hardening
     * headers + no-store, and never a CSP.
     */
    public function test_redirect_to_index(): void {
        $location = 'https://moodle.example/mod/exelearning/preview.php/'
            . 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeffff0000/index.html';
        $response = serving::redirect_to_index($location);
        $this->assertSame(302, $response['status']);
        $this->assertSame($location, $response['headers']['Location']);
        $this->assertSame('no-store', $response['headers']['Cache-Control']);
        $this->assertSame('nosniff', $response['headers']['X-Content-Type-Options']);
        $this->assertSame('*', $response['headers']['Access-Control-Allow-Origin']);
        $this->assertArrayNotHasKey('Content-Security-Policy', $response['headers']);
        $this->assertSame('', $response['body']);
    }

    /**
     * The serving endpoint wires the bare-root redirect: preview.php splits the
     * capability path and, on the bare-root form, emits redirect_to_index rather
     * than serving document bytes (the entry-point script is out of coverage
     * scope, so this asserts the wiring at the source level, like the
     * NO_DEBUG_DISPLAY check above).
     */
    public function test_serving_endpoint_redirects_bare_root(): void {
        $source = file_get_contents(__DIR__ . '/../../../preview.php');
        $this->assertNotFalse($source);
        $this->assertStringContainsString('parse_capability_path', $source);
        $this->assertStringContainsString("\$parsed['bareroot']", $source);
        $this->assertStringContainsString('redirect_to_index', $source);
    }

    /**
     * The editor bootstrap injects the previewSnapshot activation block pointing
     * at this plugin's two endpoints, and gates it on the Playground so a
     * preview-capable editor build fails closed there (editor/index.php is an
     * entry-point script outside coverage scope, so this asserts the wiring at the
     * source level, like the preview.php checks above).
     *
     * The block name matters: the editor reads previewSnapshot and ignores the
     * previewHttp one this replaced, so a stale key leaves the opaque preview
     * silently unreachable rather than broken.
     */
    public function test_editor_bootstrap_injects_preview_snapshot_config(): void {
        $source = file_get_contents(__DIR__ . '/../../../editor/index.php');
        $this->assertNotFalse($source);
        $this->assertStringContainsString("'previewSnapshot'", $source);
        $this->assertStringNotContainsString("'previewHttp'", $source);
        $this->assertStringContainsString('/mod/exelearning/editor/preview_session.php', $source);
        $this->assertStringContainsString('/mod/exelearning/preview.php', $source);
        // The delete template must keep cmid and sesskey, which the client's
        // default target would drop.
        $this->assertStringContainsString("'deleteUrlTemplate'", $source);
        $this->assertStringContainsString('{previewId}', $source);
        // Fails closed under the Playground: the block is omitted there.
        $this->assertStringContainsString('MOODLE_PLAYGROUND', $source);
    }

    /**
     * The bootstrap leaves navigator.serviceWorker.register untouched.
     *
     * Blocking preview-sw.js forced the editor's blob: preview fallback, and that
     * fallback drops theme images (exelearning/exelearning issue 2476). The editor
     * already catches a failed registration. The behaviour is exercised by
     * tests/js/editor_bootstrap.test.js; this guards the source so the stub cannot
     * return unnoticed.
     */
    public function test_editor_bootstrap_does_not_stub_preview_service_worker(): void {
        $source = file_get_contents(__DIR__ . '/../../../editor/index.php');
        $this->assertNotFalse($source);
        $this->assertStringNotContainsString('fakeSwRegistration', $source);
        $this->assertStringNotContainsString('preview-sw.js") !== -1', $source);
        $this->assertStringContainsString(
            'navigator.serviceWorker.register is deliberately',
            $source
        );
    }
}
