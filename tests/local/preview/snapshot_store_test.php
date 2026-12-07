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
use ZipArchive;

/**
 * Tests for the opaque preview snapshot store and its archive inspector.
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_exelearning\local\preview\snapshot_store
 * @covers     \mod_exelearning\local\preview\zip_inspector
 * @covers     \mod_exelearning\local\preview\serving::serve
 */
final class snapshot_store_test extends advanced_testcase {
    /** @var string Scratch storage root. */
    private $root;

    /** @var int Authoring user. */
    private $userid = 42;

    /** @var int Course module the snapshots belong to. */
    private $cmid = 7;

    /**
     * Point the store at a scratch directory.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->root = make_request_directory();
        snapshot_store::set_root_for_testing($this->root);
    }

    /**
     * Drop the overrides.
     */
    protected function tearDown(): void {
        snapshot_store::reset_root_for_testing();
        snapshot_store::reset_limits_for_testing();
        parent::tearDown();
    }

    /**
     * What a response puts on the wire.
     *
     * @param array $response A response of serving::serve().
     * @return string
     */
    private function sent(array $response): string {
        ob_start();
        serving::send_body($response);
        return ob_get_clean();
    }

    /**
     * Build a ZIP from a path => contents map.
     *
     * @param array $entries Path => contents.
     * @return string Pathname of the archive.
     */
    private function zip(array $entries): string {
        $path = make_request_directory() . '/snapshot.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
        return $path;
    }

    /**
     * A snapshot round-trips: stored under a capability and served back.
     */
    public function test_replace_stores_the_snapshot(): void {
        $result = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => 'hello',
            'assets/app.js' => 'run()',
        ]));

        $this->assertArrayHasKey('previewid', $result);
        $dir = snapshot_store::get_content_dir($result['previewid']);
        $this->assertNotNull($dir);
        $this->assertSame('hello', file_get_contents($dir . '/index.html'));
        $this->assertSame('run()', file_get_contents($dir . '/assets/app.js'));
    }

    /**
     * Replacing swaps the tree wholesale: files gone from the new ZIP disappear.
     */
    public function test_replace_is_a_whole_tree_swap(): void {
        $first = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => 'first',
            'stale.html' => 'gone next time',
        ]));
        $id = $first['previewid'];

        $second = snapshot_store::replace(
            $this->userid,
            $this->cmid,
            $this->zip(['index.html' => 'second']),
            $id
        );

        $this->assertSame($id, $second['previewid']);
        $dir = snapshot_store::get_content_dir($id);
        $this->assertSame('second', file_get_contents($dir . '/index.html'));
        $this->assertFileDoesNotExist($dir . '/stale.html');
    }

    /**
     * A snapshot belongs to one user and one activity.
     */
    public function test_replace_refuses_another_owner_or_module(): void {
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip(['index.html' => 'ok']))['previewid'];

        $otheruser = snapshot_store::replace($this->userid + 1, $this->cmid, $this->zip(['index.html' => 'no']), $id);
        $othercm = snapshot_store::replace($this->userid, $this->cmid + 1, $this->zip(['index.html' => 'no']), $id);

        $this->assertSame('previewforbidden', $otheruser['error']);
        $this->assertSame('previewforbidden', $othercm['error']);
        $this->assertSame('ok', file_get_contents(snapshot_store::get_content_dir($id) . '/index.html'));
    }

    /**
     * Replacing an unknown capability is refused rather than silently created.
     */
    public function test_replace_refuses_an_unknown_capability(): void {
        $result = snapshot_store::replace(
            $this->userid,
            $this->cmid,
            $this->zip(['index.html' => 'ok']),
            'ffffffff-ffff-4fff-bfff-ffffffffffff'
        );

        $this->assertSame('missingpreview', $result['error']);
    }

    /**
     * Both verbs share one verdict, so delete reports the same error codes
     * publish does for the same conditions.
     */
    public function test_delete_reports_the_same_verdict_as_publish(): void {
        $this->assertSame(
            'missingpreview',
            snapshot_store::delete_owned('11111111-2222-4333-8444-555555555555', $this->userid, $this->cmid)
        );
        $this->assertSame(
            'invalidpreviewid',
            snapshot_store::delete_owned('not-a-uuid', $this->userid, $this->cmid)
        );
    }

    /**
     * Delete is owner-scoped and makes the capability unresolvable.
     */
    public function test_delete_is_owner_scoped(): void {
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip(['index.html' => 'ok']))['previewid'];

        $this->assertSame(
            'previewforbidden',
            snapshot_store::delete_owned($id, $this->userid + 1, $this->cmid)
        );
        $this->assertNotNull(snapshot_store::get_content_dir($id));

        $this->assertTrue(snapshot_store::delete_owned($id, $this->userid, $this->cmid));
        $this->assertNull(snapshot_store::get_content_dir($id));
    }

    /**
     * An idle snapshot expires, and the sweep reclaims it.
     */
    public function test_idle_snapshots_expire(): void {
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip(['index.html' => 'ok']))['previewid'];
        touch($this->root . '/' . $id . '/access', time() - snapshot_store::TTL_SECONDS - 60);

        $this->assertNull(snapshot_store::get_content_dir($id));
        $this->assertSame(1, snapshot_store::sweep_expired());
        $this->assertDirectoryDoesNotExist($this->root . '/' . $id);
    }

    /**
     * A request that dies while a snapshot is being extracted or swapped in leaves its
     * working directory behind, with up to a whole project in it. The sweep reclaims
     * those too, once no request can still be at work on them.
     */
    public function test_sweep_reclaims_what_a_dead_request_left(): void {
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip(['index.html' => 'ok']))['previewid'];
        $left = [
            $this->root . '/.staging-0123456789abcdef01234567',
            $this->root . '/' . $id . '.old-0123456789ab',
        ];
        foreach ($left as $dir) {
            mkdir($dir . '/content', 0777, true);
            file_put_contents($dir . '/content/index.html', 'x');
            touch($dir, time() - snapshot_store::TTL_SECONDS - 60);
        }
        // One that a request is extracting into at this moment.
        $busy = $this->root . '/.staging-ffffffffffffffffffffffff';
        mkdir($busy . '/content', 0777, true);

        snapshot_store::sweep_expired();

        foreach ($left as $dir) {
            $this->assertDirectoryDoesNotExist($dir);
        }
        $this->assertDirectoryExists($busy);
        $this->assertNotNull(snapshot_store::get_content_dir($id));
    }

    /**
     * An upload that PHP refused for its size is answered as too large, which is what
     * happened, and not as a request that came without a snapshot.
     */
    public function test_upload_error(): void {
        $postmax = 8 * 1024 * 1024;
        $this->assertNull(snapshot_store::upload_error(['error' => UPLOAD_ERR_OK], 1000, $postmax));

        $this->assertSame('previewtoolarge', snapshot_store::upload_error(['error' => UPLOAD_ERR_INI_SIZE], 1000, $postmax));
        $this->assertSame('previewtoolarge', snapshot_store::upload_error(['error' => UPLOAD_ERR_FORM_SIZE], 1000, $postmax));
        // Over post_max_size PHP drops the whole body: no file is listed at all.
        $this->assertSame('previewtoolarge', snapshot_store::upload_error(null, $postmax + 1, $postmax));
        // A post_max_size of 0 is no limit.
        $this->assertSame('missingsnapshot', snapshot_store::upload_error(null, $postmax + 1, 0));

        $this->assertSame('missingsnapshot', snapshot_store::upload_error(null, 1000, $postmax));
        $this->assertSame('missingsnapshot', snapshot_store::upload_error(['error' => UPLOAD_ERR_NO_FILE], 1000, $postmax));
        $this->assertSame('missingsnapshot', snapshot_store::upload_error(['error' => UPLOAD_ERR_PARTIAL], 1000, $postmax));

        // The endpoint asks (it is an entry-point script, out of coverage scope).
        $source = file_get_contents(__DIR__ . '/../../../editor/preview_session.php');
        $this->assertStringContainsString('snapshot_store::upload_error(', $source);
    }

    /**
     * Serving a snapshot pushes its expiry back, so an in-use preview survives.
     */
    public function test_serving_refreshes_the_idle_clock(): void {
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip(['index.html' => 'ok']))['previewid'];
        $access = $this->root . '/' . $id . '/access';
        touch($access, time() - snapshot_store::TTL_SECONDS + 120);

        $this->assertNotNull(snapshot_store::get_content_dir($id));
        $this->assertGreaterThan(time() - 5, filemtime($access));
    }

    /**
     * An archive without index.html is not a preview.
     */
    public function test_archive_must_carry_an_index(): void {
        $result = snapshot_store::replace($this->userid, $this->cmid, $this->zip(['page.html' => 'orphan']));

        $this->assertSame('previewmissingindex', $result['error']);
    }

    /**
     * Traversal escapes are refused before anything is written.
     */
    public function test_archive_paths_cannot_escape(): void {
        $result = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => 'ok',
            '../escape.html' => 'nope',
        ]));

        $this->assertSame('invalidpreviewpath', $result['error']);
        $this->assertFileDoesNotExist(dirname($this->root) . '/escape.html');
    }

    /**
     * The entry-count and total-size guards both fail closed.
     */
    public function test_limits_are_enforced(): void {
        snapshot_store::set_limits_for_testing(['maxfiles' => 1, 'maxbytes' => 1073741824]);
        $toomany = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => 'a',
            'b.html' => 'b',
        ]));
        $this->assertSame('previewtoomanyfiles', $toomany['error']);

        snapshot_store::set_limits_for_testing(['maxfiles' => 10000, 'maxbytes' => 8]);
        $toobig = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => str_repeat('x', 64),
        ]));
        $this->assertSame('previewtoolarge', $toobig['error']);
    }

    /**
     * A rejected upload leaves no staging directory behind.
     */
    public function test_a_rejected_upload_leaves_nothing_behind(): void {
        snapshot_store::replace($this->userid, $this->cmid, $this->zip(['page.html' => 'no index']));

        $leftovers = array_filter(scandir($this->root), function ($entry) {
            return strpos($entry, '.staging-') === 0;
        });
        $this->assertSame([], array_values($leftovers));
    }

    /**
     * A non-positive configured limit falls back to the default: the guard
     * cannot be switched off from the admin page.
     */
    public function test_limits_cannot_be_disabled(): void {
        set_config('previewmaxbytes', 0, 'mod_exelearning');
        set_config('previewmaxfiles', -1, 'mod_exelearning');

        $limits = snapshot_store::limits();

        $this->assertSame(snapshot_store::DEFAULT_MAX_BYTES, $limits['maxbytes']);
        $this->assertSame(snapshot_store::DEFAULT_MAX_FILES, $limits['maxfiles']);
    }

    /**
     * Serving resolves a file inside the snapshot, with the sandbox CSP on a
     * scriptable document and no caching of it (it is rewritten every refresh).
     */
    public function test_serve_returns_a_document_with_the_sandbox_csp(): void {
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => '<p>hi</p>',
        ]))['previewid'];
        $dir = snapshot_store::get_content_dir($id);

        $response = serving::serve($dir, 'index.html', []);

        $this->assertSame(200, $response['status']);
        $this->assertSame('<p>hi</p>', $response['body']);
        $this->assertStringContainsString('sandbox', $response['headers']['Content-Security-Policy']);
        $this->assertSame('no-store', $response['headers']['Cache-Control']);
    }

    /**
     * A non-scriptable file revalidates instead: ETag, 304 and Range, which is
     * what makes a video inside the snapshot seekable.
     */
    public function test_serve_revalidates_and_ranges_an_asset(): void {
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => 'x',
            'a.txt' => '0123456789',
        ]))['previewid'];
        $dir = snapshot_store::get_content_dir($id);

        $full = serving::serve($dir, 'a.txt', []);
        $this->assertSame(200, $full['status']);
        $this->assertArrayNotHasKey('Content-Security-Policy', $full['headers']);
        $this->assertSame('bytes', $full['headers']['Accept-Ranges']);

        $etag = trim($full['headers']['ETag'], '"');
        $this->assertSame(304, serving::serve($dir, 'a.txt', ['ifnonematch' => '"' . $etag . '"'])['status']);

        $partial = serving::serve($dir, 'a.txt', ['range' => 'bytes=2-4']);
        $this->assertSame(206, $partial['status']);
        $this->assertSame('234', $this->sent($partial));
        $this->assertSame('3', $partial['headers']['Content-Length']);
        $this->assertSame('bytes 2-4/10', $partial['headers']['Content-Range']);
    }

    /**
     * A file is sent from disk a piece at a time. A video in a project is far larger
     * than the memory of a request, and a player asks for it whole (`bytes=0-`): the
     * answer must not be built as one string.
     */
    public function test_serve_streams_a_file_instead_of_holding_it(): void {
        $video = random_bytes(200000);
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => 'x',
            'clip.mp4' => $video,
        ]))['previewid'];
        $dir = snapshot_store::get_content_dir($id);

        $requests = [
            'whole' => [[], 200, $video],
            'open-ended range' => [['range' => 'bytes=0-'], 206, $video],
            'range across pieces' => [['range' => 'bytes=60000-150000'], 206, substr($video, 60000, 90001)],
        ];
        foreach ($requests as $label => [$headers, $status, $expected]) {
            $response = serving::serve($dir, 'clip.mp4', $headers);
            $this->assertSame($status, $response['status'], $label);
            $this->assertSame('', $response['body'], $label);
            $this->assertTrue($this->sent($response) === $expected, $label);
        }
    }

    /**
     * A project whose files have a percent sign, a hash or a question mark in their
     * names can be previewed, and those files are served. Such a name used to be taken
     * for a piece of a URL: the archive was refused as a whole and no page could be
     * previewed.
     */
    public function test_file_names_are_not_read_as_urls(): void {
        $files = [
            'index.html' => 'x',
            'content/resources/100% natural.jpg' => 'percent',
            'content/resources/Tema #1.pdf' => 'hash',
            'content/resources/what?.txt' => 'question',
            'content/resources/a%20b.txt' => 'encoded',
            "content/resources/it's & co.txt" => 'apostrophe',
        ];
        $result = snapshot_store::replace($this->userid, $this->cmid, $this->zip($files));
        $this->assertArrayNotHasKey('error', $result);
        $dir = snapshot_store::get_content_dir($result['previewid']);

        unset($files['index.html']);
        foreach ($files as $name => $contents) {
            $response = serving::serve($dir, $name, []);
            $this->assertSame(200, $response['status'], $name);
            $this->assertSame($contents, $this->sent($response), $name);
        }
        // A space in the request is not the file with %20 in its name.
        $this->assertSame(404, serving::serve($dir, 'content/resources/a b.txt', [])['status']);
    }

    /**
     * The ETag is built from identity rather than from hashing the bytes, so it
     * has to turn over on a refresh that mtime and size alone cannot see: two
     * publishes inside the same second where the file keeps its length. Without
     * the content directory's inode in the tag, this case hands the browser a
     * 304 for the previous bytes.
     */
    public function test_serve_etag_turns_over_on_a_same_size_refresh(): void {
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => 'x',
            'style/main.css' => 'a{color:#111}',
        ]))['previewid'];
        $before = serving::serve(snapshot_store::get_content_dir($id), 'style/main.css', [])['headers']['ETag'];

        // Same length, different bytes, published immediately after.
        snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => 'x',
            'style/main.css' => 'a{color:#222}',
        ]), $id);
        $dir = snapshot_store::get_content_dir($id);
        $after = serving::serve($dir, 'style/main.css', []);

        $this->assertNotSame($before, $after['headers']['ETag']);
        $this->assertSame('a{color:#222}', $this->sent($after));
        // The stale tag must not win a conditional request.
        $this->assertSame(200, serving::serve($dir, 'style/main.css', ['ifnonematch' => $before])['status']);
    }

    /**
     * A path that climbs out of the snapshot is a 404, not a file from the
     * filesystem: the request is normalized AND the resolved path is confirmed
     * to sit under the snapshot root.
     */
    public function test_serve_refuses_to_escape_the_snapshot(): void {
        $id = snapshot_store::replace($this->userid, $this->cmid, $this->zip([
            'index.html' => 'ok',
        ]))['previewid'];
        $dir = snapshot_store::get_content_dir($id);
        file_put_contents(dirname($dir) . '/meta.json', 'secret');

        foreach (['../meta.json', '..%2fmeta.json', 'sub/../../meta.json', 'missing.html'] as $attempt) {
            $this->assertSame(404, serving::serve($dir, $attempt, [])['status'], $attempt);
        }
    }
}
