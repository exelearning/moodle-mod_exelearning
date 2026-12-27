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

namespace mod_exelearning;

use advanced_testcase;
use mod_exelearning\local\package;

/**
 * Unit tests for the content.xml parser, focused on per-iDevice contenthash
 * (the change-detection that drives the "grades are now stale" warning, DEC-12-01).
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_exelearning\local\package
 */
final class package_test extends advanced_testcase {
    /**
     * Builds a content.xml manifest from a list of [pageid, deviceid, type, body, isScorm?] rows.
     *
     * The optional 5th element is the eXeLearning per-iDevice `isScorm` flag
     * (0/1/2). When provided it is emitted inside `<jsonProperties>` exactly as the
     * editor does, so detection (gated on isScorm > 0, DEC-13-01) sees it. Omitting
     * it (or passing null) models an iDevice with no scoring config — never
     * detected. A raw JSON string may also be passed to model nested shapes
     * (e.g. interactive-video's `{"scorm":{"isScorm":2}}`).
     *
     * @param array $idevices List of [pageid, deviceid, type, body, isScorm?] arrays.
     * @return string
     */
    private function build_content_xml(array $idevices): string {
        $nav = "<odeNavStructure>\n";
        $lastpage = null;
        foreach ($idevices as $row) {
            [$pageid, $deviceid, $type, $body] = $row;
            $isscorm = $row[4] ?? null;
            if ($pageid !== $lastpage) {
                $nav .= "<odePageId>{$pageid}</odePageId>\n<pageName>Page {$pageid}</pageName>\n";
                $lastpage = $pageid;
            }
            $nav .= "<odePageId>{$pageid}</odePageId>\n";
            $nav .= "<odeIdeviceId>{$deviceid}</odeIdeviceId>\n";
            $nav .= "<odeIdeviceTypeName>{$type}</odeIdeviceTypeName>\n";
            if ($isscorm !== null) {
                $payload = is_string($isscorm) ? $isscorm : '{"isScorm":' . ((int) $isscorm) . '}';
                $nav .= "<jsonProperties>{$payload}</jsonProperties>\n";
            }
            $nav .= $body;
        }
        $nav .= "</odeNavStructure>\n";

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">' . "\n"
            . $nav
            . "</ode>\n";
    }

    /**
     * Wraps a content.xml string in a stored ELPX zip in the system context.
     *
     * @param string $contentxml
     * @return \stored_file
     */
    private function make_package_file(string $contentxml): \stored_file {
        $tmp = make_request_directory();
        file_put_contents($tmp . '/content.xml', $contentxml);

        $packer = get_file_packer('application/zip');
        $zippath = make_request_directory() . '/pkg.elpx';
        $packer->archive_to_pathname(['content.xml' => $tmp . '/content.xml'], $zippath);

        $context = \context_system::instance();
        $fs = get_file_storage();
        $filerecord = [
            'contextid' => $context->id,
            'component' => 'mod_exelearning',
            'filearea'  => 'package',
            'itemid'    => 0,
            'filepath'  => '/',
            'filename'  => 'pkg.elpx',
        ];
        // Allow several variants within one test.
        if ($old = $fs->get_file($context->id, 'mod_exelearning', 'package', 0, '/', 'pkg.elpx')) {
            $old->delete();
        }
        return $fs->create_file_from_pathname($filerecord, $zippath);
    }

    /**
     * Parse a manifest and return the detected gradable iDevices keyed by objectid.
     *
     * @param array $idevices
     * @return array<string,\stdClass>
     */
    private function detect(array $idevices): array {
        $file = $this->make_package_file($this->build_content_xml($idevices));
        $items = (new package($file))->detect_gradable_idevices();
        $byid = [];
        foreach ($items as $item) {
            $byid[$item->objectid] = $item;
        }
        return $byid;
    }

    /**
     * Each gradable iDevice gets a non-empty, stable contenthash; non-gradable
     * types (text) are ignored.
     */
    public function test_contenthash_present_and_stable(): void {
        $this->resetAfterTest();

        $manifest = [
            ['p1', 'idevice-text-a', 'text', "<p>intro</p>\n"],
            ['p1', 'idevice-tf-1', 'trueorfalse', "<question>Sky is blue?</question><answer>true</answer>\n", 1],
            ['p2', 'idevice-guess-1', 'guess', "<word>moodle</word>\n", 1],
        ];

        $first = $this->detect($manifest);
        $second = $this->detect($manifest);

        // Only the two gradable iDevices are detected.
        $this->assertCount(2, $first);
        $this->assertArrayHasKey('idevice-tf-1', $first);
        $this->assertArrayHasKey('idevice-guess-1', $first);
        $this->assertArrayNotHasKey('idevice-text-a', $first);

        // Hash is a 40-char sha1 and deterministic across identical parses.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $first['idevice-tf-1']->contenthash);
        $this->assertSame($first['idevice-tf-1']->contenthash, $second['idevice-tf-1']->contenthash);
        $this->assertSame($first['idevice-guess-1']->contenthash, $second['idevice-guess-1']->contenthash);

        // Distinct iDevices hash differently.
        $this->assertNotSame($first['idevice-tf-1']->contenthash, $first['idevice-guess-1']->contenthash);
    }

    /**
     * Editing one iDevice's options changes only that iDevice's hash; the
     * untouched one keeps its hash even though it shifts position in the file.
     */
    public function test_editing_options_changes_only_that_hash(): void {
        $this->resetAfterTest();

        $before = $this->detect([
            ['p1', 'idevice-tf-1', 'trueorfalse', "<answer>true</answer>\n", 1],
            ['p2', 'idevice-guess-1', 'guess', "<word>moodle</word>\n", 1],
        ]);

        // Flip the correct answer of the true/false; leave the guess untouched.
        $after = $this->detect([
            ['p1', 'idevice-tf-1', 'trueorfalse', "<answer>false</answer>\n", 1],
            ['p2', 'idevice-guess-1', 'guess', "<word>moodle</word>\n", 1],
        ]);

        $this->assertNotSame(
            $before['idevice-tf-1']->contenthash,
            $after['idevice-tf-1']->contenthash,
            'Editing the true/false answer must change its content hash.'
        );
        $this->assertSame(
            $before['idevice-guess-1']->contenthash,
            $after['idevice-guess-1']->contenthash,
            'An untouched iDevice must keep its content hash.'
        );
    }

    /**
     * Volatile per-iDevice metadata (timestamps) must not flip the hash.
     */
    public function test_volatile_metadata_ignored_in_hash(): void {
        $this->resetAfterTest();

        $v1 = $this->detect([
            ['p1', 'idevice-tf-1', 'trueorfalse', "<lastModified>2026-01-01</lastModified><answer>true</answer>\n", 1],
        ]);
        $v2 = $this->detect([
            ['p1', 'idevice-tf-1', 'trueorfalse', "<lastModified>2026-06-02</lastModified><answer>true</answer>\n", 1],
        ]);

        $this->assertSame(
            $v1['idevice-tf-1']->contenthash,
            $v2['idevice-tf-1']->contenthash,
            'Only the modification timestamp changed, so the hash must stay equal.'
        );
    }

    /**
     * Only iDevices the author marked for assessment (isScorm > 0) are detected;
     * a gradable-type iDevice left unscored (isScorm 0) or with no scoring config
     * is skipped (issue #13 #2, DEC-13-01).
     */
    public function test_only_marked_idevices_are_detected(): void {
        $this->resetAfterTest();

        $detected = $this->detect([
            ['p1', 'idevice-tf-scored', 'trueorfalse', "<answer>true</answer>\n", 1],
            ['p1', 'idevice-tf-unscored', 'trueorfalse', "<answer>true</answer>\n", 0],
            ['p1', 'idevice-guess-noconfig', 'guess', "<word>moodle</word>\n"],
            ['p1', 'idevice-text-a', 'text', "<p>intro</p>\n"],
        ]);

        $this->assertCount(1, $detected);
        $this->assertArrayHasKey('idevice-tf-scored', $detected);
        $this->assertArrayNotHasKey('idevice-tf-unscored', $detected);
        $this->assertArrayNotHasKey('idevice-guess-noconfig', $detected);
        $this->assertArrayNotHasKey('idevice-text-a', $detected);
    }

    /**
     * The iDevice types requested in issue #13 #5 are detected when configured to
     * report a score, exactly like any other type. Covers the "Send score" button
     * variant (isScorm 2) and the nested flag shape used by interactive-video.
     */
    public function test_newly_supported_types_detected_when_scored(): void {
        $this->resetAfterTest();

        $detected = $this->detect([
            ['p1', 'idevice-form-1', 'form', "<field>q</field>\n", 2],
            ['p1', 'idevice-map-1', 'map', "<hotspot>x</hotspot>\n", 1],
            ['p1', 'idevice-flip-1', 'flipcards', "<card>a</card>\n", 1],
            ['p1', 'idevice-lock-1', 'padlock', "<code>1234</code>\n", 2],
            // The interactive-video type stores the flag nested under "scorm".
            ['p2', 'idevice-iv-1', 'interactive-video', "<src>v.mp4</src>\n", '{"scorm":{"isScorm":2}}'],
            // A new-category iDevice present but not scored stays out.
            ['p2', 'idevice-map-2', 'map', "<hotspot>y</hotspot>\n", 0],
        ]);

        $this->assertCount(5, $detected);
        foreach (['idevice-form-1', 'idevice-map-1', 'idevice-flip-1', 'idevice-lock-1', 'idevice-iv-1'] as $id) {
            $this->assertArrayHasKey($id, $detected, "{$id} should be detected (isScorm > 0)");
        }
        $this->assertArrayNotHasKey('idevice-map-2', $detected);
        // The recorded type is the real odeIdeviceTypeName, not a normalised label.
        $this->assertSame('interactive-video', $detected['idevice-iv-1']->idevicetype);
    }

    /**
     * HTML-escaped jsonProperties (as emitted in real packages) is decoded before
     * the isScorm flag is read.
     */
    public function test_html_escaped_isscorm_is_detected(): void {
        $this->resetAfterTest();

        $detected = $this->detect([
            ['p1', 'idevice-tf-esc', 'trueorfalse', "<answer>true</answer>\n", '&quot;isScorm&quot;:1'],
        ]);

        $this->assertArrayHasKey('idevice-tf-esc', $detected);
    }

    /**
     * html-type iDevices (interactive-video, dragdrop, periodic-table, beforeafter…)
     * have no jsonProperties and carry isScorm inside the htmlView. Detection must
     * read the htmlView too (DEC-13-01 amendment, issue #13 — the "only 2 detected"
     * bug). The flag may be nested under "scorm".
     */
    public function test_isscorm_in_htmlview_detected(): void {
        $this->resetAfterTest();

        $detected = $this->detect([
            // An html-type iDevice (no jsonProperties) with isScorm nested in htmlView -> detected.
            ['p1', 'idevice-iv-1', 'interactive-video', "<htmlView>{\"scorm\":{\"isScorm\":1}}</htmlView>\n"],
            // An html-type iDevice with isScorm:0 in htmlView -> not detected.
            ['p1', 'idevice-dd-0', 'dragdrop', "<htmlView>{\"isScorm\":0}</htmlView>\n"],
            // The jsonProperties value takes precedence when present (form scored there).
            ['p1', 'idevice-form-1', 'form', "<htmlView>no flag here</htmlView>\n", 2],
        ]);

        $this->assertCount(2, $detected);
        $this->assertArrayHasKey('idevice-iv-1', $detected);
        $this->assertArrayHasKey('idevice-form-1', $detected);
        $this->assertArrayNotHasKey('idevice-dd-0', $detected);
    }

    /**
     * GeoGebra does not serialise the score-saving marker as an `isScorm` JSON
     * property. Its export runtime treats the `auto-geogebra-scorm` CSS class as
     * the scored marker, adds the SCORM save button, registers the activity, and
     * builds runtime options with `isScorm: 2` (issue #29; DEC-29-01).
     */
    public function test_geogebra_scorm_class_detected(): void {
        $this->resetAfterTest();

        $detected = $this->detect([
            [
                'p1',
                'idevice-geogebra-scored',
                'geogebra-activity',
                '<htmlView><![CDATA['
                    . '<div class="auto-geogebra auto-geogebra-VgHhQXCC auto-geogebra-scorm '
                    . 'auto-geogebra-ideviceid-idevice-geogebra-scored auto-geogebra-weight-100">'
                    . '<span class="scorm-button-text"> (Save score)</span>'
                    . '</div>'
                    . ']]></htmlView>' . "\n",
            ],
            [
                'p1',
                'idevice-geogebra-unscored',
                'geogebra-activity',
                '<htmlView><![CDATA['
                    . '<div class="auto-geogebra auto-geogebra-VgHhQXCC '
                    . 'auto-geogebra-ideviceid-idevice-geogebra-unscored">'
                    . '</div>'
                    . ']]></htmlView>' . "\n",
            ],
        ]);

        $this->assertCount(1, $detected);
        $this->assertArrayHasKey('idevice-geogebra-scored', $detected);
        $this->assertArrayNotHasKey('idevice-geogebra-unscored', $detected);
        $this->assertSame('geogebra-activity', $detected['idevice-geogebra-scored']->idevicetype);
    }

    /**
     * Encrypts a JSON string the way eXeLearning's `encrypt()` does
     * (`libs/common.js`): XOR each code point with the fixed key 146 (0x92), then
     * `escape()` it. To keep the test helper simple every code point is percent
     * encoded (`%XX`, or `%uXXXX` when the XOR pushes it past 0xFF) — JavaScript's
     * `unescape()`, which the parser replicates, decodes both forms, so the result
     * round-trips exactly like a real `*-DataGame` payload.
     *
     * @param string $json The plaintext game JSON.
     * @return string The encrypted, escaped payload.
     */
    private function encrypt_datagame(string $json): string {
        $out = '';
        $len = mb_strlen($json, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $codepoint = mb_ord(mb_substr($json, $i, 1, 'UTF-8'), 'UTF-8');
            $xored = 146 ^ $codepoint;
            if ($xored > 0xFF) {
                $out .= '%u' . str_pad(strtoupper(dechex($xored)), 4, '0', STR_PAD_LEFT);
            } else {
                $out .= '%' . str_pad(strtoupper(dechex($xored)), 2, '0', STR_PAD_LEFT);
            }
        }
        return $out;
    }

    /**
     * Builds the HTML-escaped `<htmlView>` an exe-game iDevice carries: a hidden
     * `*-DataGame` div whose content is the encrypted game JSON, exactly as real
     * v4 packages serialise it (the div markup is entity-escaped inside htmlView).
     *
     * @param string $json The plaintext game JSON.
     * @param string $cssclass The DataGame css class (e.g. 'adivina-DataGame').
     * @return string The body string to feed as the iDevice's content block.
     */
    private function encrypted_datagame_htmlview(string $json, string $cssclass): string {
        $div = '<div class="' . $cssclass . ' js-hidden">' . $this->encrypt_datagame($json) . '</div>';
        return '<htmlView>' . htmlspecialchars($div, ENT_QUOTES | ENT_HTML5) . "</htmlView>\n";
    }

    /**
     * The "exe-game" family (guess, discover, identify, classify, quick-questions,
     * …) stores its whole config — including isScorm — encrypted inside a hidden
     * `*-DataGame` div in the htmlView, with empty jsonProperties and no plain
     * isScorm anywhere. Detection must decrypt that div (eXeLearning's `decrypt()`:
     * unescape + XOR 146) and honour the flag, while still skipping an iDevice
     * whose decrypted flag is 0 (issue #13 "only 12 of 30 detected"; DEC-13-10).
     */
    public function test_isscorm_in_encrypted_datagame_detected(): void {
        $this->resetAfterTest();

        $detected = $this->detect([
            // Guess + discover marked for assessment inside the encrypted DataGame.
            ['p1', 'idevice-guess-enc', 'guess',
                $this->encrypted_datagame_htmlview('{"typeGame":"Adivina","isScorm":1}', 'adivina-DataGame')],
            ['p1', 'idevice-discover-enc', 'discover',
                $this->encrypted_datagame_htmlview('{"typeGame":"Descubre","isScorm":1}', 'descubre-DataGame')],
            // Puzzle present but left unscored (isScorm 0) -> must stay out.
            ['p2', 'idevice-puzzle-0', 'puzzle',
                $this->encrypted_datagame_htmlview('{"typeGame":"Puzzle","isScorm":0}', 'puzzle-DataGame')],
        ]);

        $this->assertCount(2, $detected);
        $this->assertArrayHasKey('idevice-guess-enc', $detected);
        $this->assertArrayHasKey('idevice-discover-enc', $detected);
        $this->assertArrayNotHasKey('idevice-puzzle-0', $detected);
    }

    /**
     * Real game JSON routinely contains characters above U+00FF (smart quotes,
     * the ellipsis …), which `escape()` emits as `%uXXXX` rather than `%XX`. The
     * decrypter must handle that form too, otherwise the whole payload — and its
     * isScorm flag — is lost (this is why hidden-image/mathproblems decoded as
     * errors before the fix).
     */
    public function test_encrypted_datagame_unicode_unescape_detected(): void {
        $this->resetAfterTest();

        $json = '{"typeGame":"Clasifica","instructions":"<p>Arrastra cada elemento…</p>","isScorm":1}';
        // Sanity-check the helper actually exercises the %uXXXX branch.
        $this->assertStringContainsString('%u', $this->encrypt_datagame($json));

        $detected = $this->detect([
            ['p1', 'idevice-classify-enc', 'classify',
                $this->encrypted_datagame_htmlview($json, 'clasifica-DataGame')],
        ]);

        $this->assertArrayHasKey('idevice-classify-enc', $detected);
    }

    /**
     * Detects a list of gradable iDevices from a raw content.xml string.
     *
     * @param string $xml Raw content.xml.
     * @return array<string,\stdClass> Detected iDevices keyed by objectid.
     */
    private function detect_raw(string $xml): array {
        $file = $this->make_package_file($xml);
        $byid = [];
        foreach ((new package($file))->detect_gradable_idevices() as $item) {
            $byid[$item->objectid] = $item;
        }
        return $byid;
    }

    /**
     * A manifest that namespaces every tag with an explicit prefix must still be
     * parsed: detection keys on the element local name, not on the literal
     * `<odeIdeviceId>` byte sequence the previous regex scanner required. This is
     * the headline robustness win of the XML-based parser (the encargo's
     * "namespaces" risk).
     */
    public function test_namespaced_prefix_idevices_detected(): void {
        $this->resetAfterTest();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<ex:ode xmlns:ex="http://www.intef.es/xsd/ode" version="2.0">' . "\n"
            . '<ex:odeNavStructure>' . "\n"
            . '<ex:odePageId>p1</ex:odePageId><ex:pageName>Intro</ex:pageName>' . "\n"
            . '<ex:odePageId>p1</ex:odePageId>' . "\n"
            . '<ex:odeIdeviceId>idevice-tf-1</ex:odeIdeviceId>' . "\n"
            . '<ex:odeIdeviceTypeName>trueorfalse</ex:odeIdeviceTypeName>' . "\n"
            . '<ex:jsonProperties>{"isScorm":1}</ex:jsonProperties>' . "\n"
            . '<ex:answer>true</ex:answer>' . "\n"
            . '<ex:odePageId>p2</ex:odePageId>' . "\n"
            . '<ex:odeIdeviceId>idevice-text-1</ex:odeIdeviceId>' . "\n"
            . '<ex:odeIdeviceTypeName>text</ex:odeIdeviceTypeName>' . "\n"
            . '<ex:jsonProperties>{"isScorm":0}</ex:jsonProperties>' . "\n"
            . '</ex:odeNavStructure>' . "\n"
            . '</ex:ode>' . "\n";

        $detected = $this->detect_raw($xml);

        $this->assertCount(1, $detected);
        $this->assertArrayHasKey('idevice-tf-1', $detected);
        $this->assertSame('trueorfalse', $detected['idevice-tf-1']->idevicetype);
        $this->assertSame('Intro', $detected['idevice-tf-1']->pagename);
    }

    /**
     * Malformed content.xml must not fail silently: the libxml parse errors are
     * reported to the developer log, and detection degrades gracefully (the
     * legacy token scan still recovers the iDevices it can) rather than throwing.
     */
    public function test_invalid_xml_is_reported_and_degrades_gracefully(): void {
        $this->resetAfterTest();

        // Unclosed <ode>/<odeNavStructure> — not well-formed, but the iDevice
        // tokens are intact, so the fallback scan can still recover them.
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">' . "\n"
            . '<odeNavStructure>' . "\n"
            . '<odePageId>p1</odePageId><pageName>Intro</pageName>' . "\n"
            . '<odePageId>p1</odePageId>' . "\n"
            . '<odeIdeviceId>idevice-tf-1</odeIdeviceId>' . "\n"
            . '<odeIdeviceTypeName>trueorfalse</odeIdeviceTypeName>' . "\n"
            . '<jsonProperties>{"isScorm":1}</jsonProperties>' . "\n"
            . '<answer>true</answer>' . "\n";
            // Intentionally not closed.

        $detected = $this->detect_raw($xml);

        $this->assertDebuggingCalled();
        $this->assertArrayHasKey('idevice-tf-1', $detected);
    }

    /**
     * A document that declares its own internal entities (the billion-laughs
     * vector) is rejected and reported. Its raw text is not scanned instead: that
     * would trust a document the parser refused, so detection fails (null) and a
     * sync keeps the existing columns.
     */
    public function test_internal_entities_are_rejected_without_fallback(): void {
        $this->resetAfterTest();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE ode [ <!ENTITY lol "aaaa"> <!ENTITY lol2 "&lol;&lol;&lol;"> ]>' . "\n"
            . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">' . "\n"
            . '<odeNavStructure>' . "\n"
            . '<odePageId>p1</odePageId><pageName>Intro</pageName>' . "\n"
            . '<odePageId>p1</odePageId>' . "\n"
            . '<odeIdeviceId>idevice-tf-1</odeIdeviceId>' . "\n"
            . '<odeIdeviceTypeName>trueorfalse</odeIdeviceTypeName>' . "\n"
            . '<jsonProperties>{"isScorm":1}</jsonProperties>' . "\n"
            . '</odeNavStructure>' . "\n</ode>\n";

        $complete = null;
        $detected = (new package($this->make_package_file($xml)))->detect_gradable_idevices($complete);

        $this->assertDebuggingCalled();
        $this->assertNull($detected);
        $this->assertFalse($complete);

        // Nor when the same document is not well-formed, which keeps it from the parser.
        $broken = str_replace('</ode>', '', $xml);
        $detected = (new package($this->make_package_file($broken)))->detect_gradable_idevices($complete);
        $this->assertDebuggingCalled();
        $this->assertNull($detected);
        $this->assertFalse($complete);
    }

    /**
     * An empty list authorises removal only after a complete scan.
     */
    public function test_scan_distinguishes_empty_results(): void {
        $this->resetAfterTest();
        $page = '<ode><odeNavStructure><odePageId>p1</odePageId></odeNavStructure></ode>';
        $broken = '<ode><odeNavStructure><odePageId>p1</odePageId>';
        $cases = [
            $page => package::SCAN_COMPLETE,
            $broken => package::SCAN_PARTIAL,
            '<ode/>' => package::SCAN_FAILED,
            // A page has an id.
            '<ode><odeNavStructure><odePageId/></odeNavStructure></ode>' => package::SCAN_FAILED,
            '<ode><odeNavStructure><odePageId> </odePageId></odeNavStructure></ode>' => package::SCAN_FAILED,
            '<ode><odeNavStructure><odePageId>p1<a/></odePageId></odeNavStructure></ode>' => package::SCAN_FAILED,
            // A page id outside the navigation structure is not a page.
            '<ode><odePageId>p1</odePageId></ode>' => package::SCAN_FAILED,
            '<ode><odeProperties><odePageId>p1</odePageId></odeProperties></ode>' => package::SCAN_FAILED,
            // Only UTF-8, with or without a byte order mark, is read.
            "\xEF\xBB\xBF" . $page => package::SCAN_COMPLETE,
            "\xEF\xBB\xBF" . $broken => package::SCAN_PARTIAL,
            "\xFF\xFE" . mb_convert_encoding($page, 'UTF-16LE', 'UTF-8') => package::SCAN_FAILED,
            '<?xml version="1.0" encoding="ISO-8859-1"?>' . $page => package::SCAN_FAILED,
            // The external content.dtd of real exports is never loaded.
            '<!DOCTYPE ode SYSTEM "content.dtd">' . $page => package::SCAN_COMPLETE,
            '<!DOCTYPE ode SYSTEM "content.dtd">' . $broken => package::SCAN_PARTIAL,
            // No real export has an internal subset, with entities or without.
            '<!DOCTYPE ode [ <!ELEMENT ode ANY> ]>' . $page => package::SCAN_FAILED,
            // Text that only looks like a declaration does not keep a broken export from recovery.
            '<ode><!-- <!ENTITY x "y"> --><odeNavStructure><odePageId>p1</odePageId>' => package::SCAN_PARTIAL,
            // The token scan reads only what starts as an ODE manifest, in an ASCII-compatible
            // encoding and without an internal subset whose declarations the parser would refuse.
            '<html><odeNavStructure><odePageId>p1</odePageId>' => package::SCAN_FAILED,
            '<!DOCTYPE ode [ <!ELEMENT ode ANY> ]>' . $broken => package::SCAN_FAILED,
            "\xFF\xFE" . mb_convert_encoding($broken, 'UTF-16LE', 'UTF-8') => package::SCAN_FAILED,
        ];
        foreach ($cases as $xml => $status) {
            $scan = (new package($this->make_package_file((string) $xml)))->scan_gradable_idevices();
            $this->assertSame($status, $scan['status'], bin2hex(substr((string) $xml, 0, 40)));
            $this->assertSame([], $scan['items']);
            if ($status !== package::SCAN_COMPLETE) {
                $this->assertDebuggingCalled();
            }
        }
    }

    /**
     * Documents that start in the ways the scan reads, and in others that it does not.
     *
     * @return array[]
     */
    public static function manifest_start_provider(): array {
        $page = '<ode><odeNavStructure><odePageId>p1</odePageId></odeNavStructure></ode>';
        $subset = '[ <!ELEMENT ode ANY> ]';
        $root = fn(string $attributes) => str_replace('<ode>', "<ode$attributes>", $page);
        $wide = fn(int $count) => $root(implode('', array_map(
            fn($i) => $i % 2 ? " \u{E0}$i='\">'" : "\r\n\t\u{E0}$i = \"'>\"",
            range(1, $count)
        )));
        $address = fn(int $length) => $root(' xmlns:a="' . str_repeat('u', $length) . '"');
        $end = fn(string $xml, string $more) => str_replace('</ode>', $more . '</ode>', $xml);
        // Adds up to 1,000,000: a sixtieth of its length, 500 for the prefix, 60 for the comment (a
        // thousandth of its length) and one for each `<`, `&` and `=`, most of them in a text.
        $full = $end($root(' xmlns:a="u"'), '<!--' . str_repeat('x', 59996) . '-->&amp;' . str_repeat('=', 979421));
        $full = $end($full, str_repeat(' ', 60 * 20000 - strlen($full)));
        return [
            'as eXeLearning writes it' => [
                '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<!DOCTYPE ode SYSTEM "content.dtd">' . "\n" . $page,
                true,
            ],
            'without a DOCTYPE' => ['<?xml version="1.0" encoding="UTF-8"?>' . $page, true],
            'single quotes' => ["<?xml version='1.0' encoding='utf8'?><!DOCTYPE ode SYSTEM 'content.dtd'>" . $page, true],
            'byte order mark' => ["\xEF\xBB\xBF" . '<?xml version="1.0"?>' . $page, true],
            'comment before the root' => ['<?xml version="1.0" standalone="no"?>' . "<!-- a [\n> -->$page", true],
            'an id that is no name' => [str_replace('<ode>', '<ode><a xml:id="1"/>', $page), true],
            'as much as allowed' => [$full, true],
            'one character more' => [$end($full, ' '), false],
            'hyphens in a text' => [$end($page, '<!---->' . str_repeat('-', 200000)), true],
            'hyphens inside a comment' => [$end($page, '<!-- a --><![CDATA[<!--->' . str_repeat('-', 50000) . ']]>'), false],
            'the same after a text' => [$end($page, '<![CDATA[<!--]]><!--->' . str_repeat('-', 50000) . '>'), false],
            'names with a prefix' => [$end($page, str_repeat('<a:b/>', 100000)), false],
            'attributes with a prefix' => [$end($page, str_repeat("<a b:c\n=''/>", 100000)), false],
            'a prefix with an address of 999 characters' => [$address(999), true],
            'a prefix with an address of 1,000 characters' => [$address(1000), false],
            'the same between single quotes' => [$root(" xmlns:a\n=\t'" . str_repeat('u', 1000) . "'"), false],
            'a prefix named in a text' => [$end($page, '<![CDATA["xmlns:a"' . str_repeat('u', 1000) . ']]>'), true],
            'a tag with 100 attributes' => [$wide(100), true],
            'a tag with 101 attributes' => [$wide(101), false],
            'declarations in the DOCTYPE' => ['<!DOCTYPE ode ' . $subset . '>' . $page, false],
            'declarations between comments' => ['<!-- a --><!DOCTYPE ode ' . $subset . '><!-- b -->' . $page, false],
            'declarations after a quote in a comment' => [
                '<!DOCTYPE ode [<!-- " --><!ENTITY name "><ode ">]>' . $page,
                false,
            ],
            'declarations after a literal with a tag' => ['<!DOCTYPE ode SYSTEM "a><ode " ' . $subset . '>' . $page, false],
            'UTF-16' => ["\xFF\xFE" . mb_convert_encoding($page, 'UTF-16LE', 'UTF-8'), false],
            'UTF-7' => ['<?xml version="1.0" encoding="UTF-7"?>' . $page, false],
        ];
    }

    /**
     * Only plain UTF-8 without declarations of its own and within the limits is parsed.
     * Every real course is.
     *
     * @dataProvider manifest_start_provider
     * @param string $xml The content.xml document.
     * @param bool $read Whether the scan reads it.
     */
    public function test_scan_reads_only_plain_manifests(string $xml, bool $read): void {
        $this->resetAfterTest();

        $scan = (new package($this->make_package_file($xml)))->scan_gradable_idevices();

        $this->assertSame($read ? package::SCAN_COMPLETE : package::SCAN_FAILED, $scan['status']);
        if (!$read) {
            $this->assertDebuggingCalled();
        }
    }

    /**
     * A document is refused when one of the patterns cannot check it.
     */
    public function test_scan_refuses_what_a_pattern_cannot_check(): void {
        $this->resetAfterTest();
        $page = '><odeNavStructure><odePageId>p1</odePageId></odeNavStructure></ode>';
        $plain = new package($this->make_package_file('<ode' . $page));
        $wide = new package($this->make_package_file('<ode a' . implode('="" a', range(1, 90)) . '=""' . $page));
        $statuses = [$plain->scan_gradable_idevices()['status'], $wide->scan_gradable_idevices()['status']];
        $this->assertSame([package::SCAN_COMPLETE, package::SCAN_COMPLETE], $statuses);

        // Too few steps for the first pattern, and then only for the second one.
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_set('pcre.backtrack_limit', '1');
        $first = $plain->scan_gradable_idevices();
        ini_set('pcre.backtrack_limit', '30');
        $second = $wide->scan_gradable_idevices();
        ini_set('pcre.jit', $jit);
        ini_set('pcre.backtrack_limit', $limit);

        $this->assertSame([package::SCAN_FAILED, package::SCAN_FAILED], [$first['status'], $second['status']]);
        $this->assertDebuggingCalledCount(2);
    }

    /**
     * Only the last parser error of a broken document is kept, for the developer log.
     *
     * @requires PHP 8.2
     */
    public function test_parser_errors_are_not_kept(): void {
        $this->resetAfterTest();
        $package = new package($this->make_package_file('<ode>' . str_repeat("\x01", 100000)));
        $previous = libxml_use_internal_errors(true);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $scan = $package->scan_gradable_idevices();

        $this->assertLessThan(5 * 1048576, memory_get_peak_usage() - $before);
        $this->assertSame(package::SCAN_PARTIAL, $scan['status']);
        $this->assertStringNotContainsString('unknown', $this->getDebuggingMessages()[0]->message);
        $this->assertDebuggingCalled();
        $this->assertTrue(libxml_use_internal_errors($previous));
    }

    /**
     * Documents within the limits that repeat one thing many times.
     *
     * @return array[]
     */
    public static function repeated_content_provider(): array {
        $device = '<odeIdeviceId>a</odeIdeviceId><odeIdeviceTypeName>form</odeIdeviceTypeName>'
            . '<jsonProperties>"isScorm":1</jsonProperties>';
        return [
            'iDevices in a block' => ['<odePagStructure>' . str_repeat($device, 10000) . '</odePagStructure>', 10000],
            'iDevices inside each other' => [
                str_repeat("<x>$device", 100) . str_repeat('a b ', 2400000) . str_repeat('</x>', 100),
                100,
            ],
            'games without an end' => [$device . '<htmlView>' . str_repeat('class="DataGame"&gt;', 50000) . '</htmlView>', 1],
            'games with an open tag' => [
                $device . '<htmlView>' . str_repeat('class="DataGame"', 200000) . '&lt;/div&gt;</htmlView>',
                1,
            ],
            'dates with an open tag' => [$device . '<p><![CDATA[' . str_repeat('<date ', 200000) . '>]]></p>', 1],
            'names with many dates' => [$device . '<p><![CDATA[<' . str_repeat('date', 250000) . '>]]></p>', 1],
            'fields without an end' => [$device . str_repeat('<htmlView>', 500000), 1],
            'blocks in a page' => [
                str_repeat("<odePagStructure><blockName>t</blockName>$device</odePagStructure>\n", 30000),
                30000,
            ],
            'a class without its end' => [$device . '<htmlView>class="' . str_repeat('DataGame', 200000) . '</htmlView>', 1],
        ];
    }

    /**
     * The time a scan takes grows with the size of the document, not faster.
     *
     * @dataProvider repeated_content_provider
     * @param string $content What the document has inside its root.
     * @param int $count How many gradable iDevices it has.
     */
    public function test_scan_time_grows_with_size(string $content, int $count): void {
        $this->resetAfterTest();
        $xml = '<ode><odeNavStructure><odePageId>p</odePageId>' . $content . '</odeNavStructure></ode>';
        $package = new package($this->make_package_file($xml));
        $start = getrusage()['ru_utime.tv_sec'];

        $scan = $package->scan_gradable_idevices();

        $this->assertLessThan(5, getrusage()['ru_utime.tv_sec'] - $start);
        $this->assertCount($count, $scan['items']);
        $this->resetDebugging();
    }

    /**
     * A content.xml that is over the limits by its size alone is not read: there is no
     * message about what it holds.
     */
    public function test_does_not_read_a_content_xml_over_60_mb(): void {
        $this->resetAfterTest();
        $zippath = make_request_directory() . '/large.elpx';
        // The second file keeps the package within what it may unpack to.
        get_file_packer('application/zip')->archive_to_pathname(
            ['content.xml' => [str_repeat('x', 60000001)], 'a' => [random_bytes(700000)]],
            $zippath
        );
        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => \context_system::instance()->id, 'component' => 'mod_exelearning',
            'filearea' => 'package', 'itemid' => 0, 'filepath' => '/', 'filename' => 'large.elpx',
        ], $zippath);

        $this->assertSame(package::SCAN_FAILED, (new package($file))->scan_gradable_idevices()['status']);
        $this->assertDebuggingNotCalled();
    }

    /**
     * Only a well-formed ODE manifest with pages gives a complete list. A document
     * that is not well-formed gives the token scan's partial list; one without an
     * `ode` root or without pages gives nothing.
     */
    public function test_detection_reports_whether_its_list_is_complete(): void {
        $this->resetAfterTest();
        $idevice = '<odeIdeviceId>idevice-tf-1</odeIdeviceId>'
            . '<odeIdeviceTypeName>trueorfalse</odeIdeviceTypeName>'
            . '<jsonProperties>{"isScorm":1}</jsonProperties>';
        $page = '<odeNavStructure><odePageId>p1</odePageId><pageName>Intro</pageName>' . $idevice . '</odeNavStructure>';
        $detect = function (string $xml): array {
            $complete = null;
            $items = (new package($this->make_package_file($xml)))->detect_gradable_idevices($complete);
            return [$items === null ? null : array_column($items, 'objectid'), $complete];
        };

        $this->assertSame([['idevice-tf-1'], true], $detect('<ode>' . $page . '</ode>'));
        $this->assertSame([[], true], $detect('<ode><odeNavStructure><odePageId>p1</odePageId></odeNavStructure></ode>'));
        $this->assertSame([['idevice-tf-1'], false], $detect('<ode>' . $page));
        $this->assertDebuggingCalled();
        $this->assertSame([null, false], $detect('<ode>' . $idevice . '</ode>'));
        $this->assertDebuggingCalled();
        $this->assertSame([null, false], $detect('<html>' . $page . '</html>'));
        $this->assertDebuggingCalled();
    }

    /**
     * Real packages declare an external DTD in the prolog
     * (`<!DOCTYPE ode SYSTEM "content.dtd">`); it must be accepted (libxml never
     * fetches it) and must not trigger a spurious warning.
     */
    public function test_external_dtd_doctype_is_accepted(): void {
        $this->resetAfterTest();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE ode SYSTEM "content.dtd">' . "\n"
            . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">' . "\n"
            . '<odeNavStructure>' . "\n"
            . '<odePageId>p1</odePageId><pageName>Intro</pageName>' . "\n"
            . '<odePageId>p1</odePageId>' . "\n"
            . '<odeIdeviceId>idevice-tf-1</odeIdeviceId>' . "\n"
            . '<odeIdeviceTypeName>trueorfalse</odeIdeviceTypeName>' . "\n"
            . '<jsonProperties>{"isScorm":1}</jsonProperties>' . "\n"
            . '</odeNavStructure>' . "\n</ode>\n";

        $detected = $this->detect_raw($xml);

        $this->assertArrayHasKey('idevice-tf-1', $detected);
    }

    /**
     * Loads a real content.xml extracted from a shipped `.elpx` fixture.
     *
     * @param string $name Fixture base name under tests/fixtures (without extension).
     * @return string
     */
    private function load_fixture_xml(string $name): string {
        $path = __DIR__ . '/fixtures/' . $name . '.content.xml';
        $this->assertFileExists($path);
        return (string) file_get_contents($path);
    }

    /**
     * Regression on a real multi-page `.elpx`: one trueorfalse (scored via
     * jsonProperties) and one guess (scored via the encrypted DataGame div) on two
     * different pages. Proves the XML parser keeps same-type-different-page
     * iDevices distinct and decrypts a real DataGame payload.
     */
    public function test_real_multipage_fixture_detects_two_on_distinct_pages(): void {
        $this->resetAfterTest();

        $detected = $this->detect_raw($this->load_fixture_xml('real-multipage'));

        $this->assertCount(2, $detected);
        $types = array_map(fn($i) => $i->idevicetype, array_values($detected));
        sort($types);
        $this->assertSame(['guess', 'trueorfalse'], $types);
        // Two distinct pages -> two distinct pageids.
        $pageids = array_unique(array_map(fn($i) => $i->pageid, array_values($detected)));
        $this->assertCount(2, $pageids);
        foreach ($detected as $item) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $item->contenthash);
            $this->assertNotSame('', $item->objectid);
        }
    }

    /**
     * Regression on a real `.elpx` whose gradable set mixes a jsonProperties flag
     * (trueorfalse) and an encrypted DataGame flag (guess) on the same page.
     */
    public function test_real_datagame_fixture_detects_encrypted_and_plain(): void {
        $this->resetAfterTest();

        $detected = $this->detect_raw($this->load_fixture_xml('real-datagame'));

        $this->assertCount(2, $detected);
        $types = array_map(fn($i) => $i->idevicetype, array_values($detected));
        sort($types);
        $this->assertSame(['guess', 'trueorfalse'], $types);
    }

    /**
     * Each detected iDevice carries the title its author gave it (the enclosing
     * block's blockName), which names its gradebook column (exelearning issue 2459).
     */
    public function test_real_datagame_fixture_detects_authored_titles(): void {
        $this->resetAfterTest();

        $detected = $this->detect_raw($this->load_fixture_xml('real-datagame'));

        $titles = [];
        foreach ($detected as $item) {
            $titles[$item->idevicetype] = $item->title;
        }
        ksort($titles);
        $this->assertSame(['guess' => 'Adivina', 'trueorfalse' => 'Verdadero o falso'], $titles);
    }

    /**
     * A package without blocks (the flat odeNavStructure serialisation) has no
     * authored title: the title is empty so callers fall back to the iDevice type.
     */
    public function test_package_without_block_names_has_empty_titles(): void {
        $this->resetAfterTest();

        $detected = $this->detect_raw($this->load_fixture_xml('real-multipage'));

        $this->assertNotEmpty($detected);
        foreach ($detected as $item) {
            $this->assertSame('', $item->title);
        }
    }

    /**
     * A block without a name does not take the title of the one before it.
     */
    public function test_each_block_has_its_own_title(): void {
        $this->resetAfterTest();
        $device = fn(string $id) => "<odeIdeviceId>$id</odeIdeviceId><odeIdeviceTypeName>form</odeIdeviceTypeName>"
            . '<jsonProperties>"isScorm":1</jsonProperties>';
        $xml = '<ode><odeNavStructure><odePageId>p</odePageId>'
            . '<odePagStructure><blockName> One &amp; two </blockName>' . $device('a') . $device('b') . '</odePagStructure>'
            . '<odePagStructure>' . $device('c') . '</odePagStructure></odeNavStructure></ode>';

        $titles = array_column($this->detect_raw($xml), 'title');

        $this->assertSame(['One & two', 'One & two', ''], $titles);
    }

    /**
     * What an iDevice holds ends where another one starts, also inside one of its own tags.
     */
    public function test_idevice_inside_another_is_not_part_of_it(): void {
        $this->resetAfterTest();
        $device = fn(string $id, string $text) => "<odeIdeviceId>$id</odeIdeviceId><odeIdeviceTypeName>form</odeIdeviceTypeName>"
            . "<jsonProperties>\"isScorm\":1</jsonProperties><htmlView>$text</htmlView>";
        $scan = fn(string $text) => array_column($this->detect_raw('<ode><odeNavStructure><odePageId>p</odePageId>'
            . $device('a', 'A') . '<x><y/>' . $device('b', $text) . '</x></odeNavStructure></ode>'), 'contenthash', 'objectid');

        $before = $scan('B');
        $after = $scan('C');

        $this->assertSame(['a', 'b'], array_keys($before));
        $this->assertSame($before['a'], $after['a']);
        $this->assertNotSame($before['b'], $after['b']);
    }

    /**
     * An id is only text: an element with others inside is not one.
     */
    public function test_an_id_holds_only_text(): void {
        $this->resetAfterTest();
        $rest = '<odeIdeviceTypeName>form</odeIdeviceTypeName><jsonProperties>"isScorm":1</jsonProperties>';

        $items = $this->detect_raw('<ode><odeNavStructure><odePageId>p</odePageId>'
            . "<x><odeIdeviceId>a<b/></odeIdeviceId>$rest</x><x><odeIdeviceId>c</odeIdeviceId>$rest</x></odeNavStructure></ode>");

        $this->assertSame(['c'], array_column($items, 'objectid'));
    }

    /**
     * Regression on the real package attached to issue #29: Video interactivo,
     * Verdadero/Falso and Quiz adaptativo expose `isScorm`, while GeoGebra exposes
     * only the `auto-geogebra-scorm` HTML class. All four must create grade items.
     */
    public function test_real_geogebra_fixture_detects_all_scored_idevices(): void {
        $this->resetAfterTest();

        $detected = $this->detect_raw($this->load_fixture_xml('real-geogebra'));

        $this->assertCount(4, $detected);
        $types = array_map(fn($i) => $i->idevicetype, array_values($detected));
        sort($types);
        $this->assertSame(['adaptative-quiz', 'geogebra-activity', 'interactive-video', 'trueorfalse'], $types);
        $this->assertArrayHasKey('idevice-1781071454245-o703gzzbq', $detected);
        $this->assertSame('geogebra-activity', $detected['idevice-1781071454245-o703gzzbq']->idevicetype);
    }

    /**
     * Every iDevice of eXeLearning 4.0.6 that can give a score is detected, wherever it keeps the
     * option (the rubric only escapes its data), and has a name in the gradebook. The package is
     * valid/graded-idevices of the shared corpus, one iDevice per page.
     */
    public function test_every_gradable_idevice_of_the_corpus_is_detected(): void {
        global $CFG;
        $this->resetAfterTest();
        $zip = new \ZipArchive();
        $zip->open($CFG->dirroot . '/mod/exelearning/research/fixtures/corpus/valid/graded-idevices.elpx', \ZipArchive::RDONLY);
        $xml = $zip->getFromName('content.xml');
        preg_match_all('~<odeIdeviceTypeName>([^<]+)<~', $xml, $types);
        $this->assertCount(35, $types[1]);

        $this->assertSame($types[1], array_column($this->detect_raw($xml), 'idevicetype'));
        // The regex fallback, which a broken export goes through, agrees.
        $this->assertSame($types[1], array_column($this->detect_raw(str_replace('</ode>', '', $xml)), 'idevicetype'));
        $this->assertDebuggingCalled();

        foreach ($types[1] as $type) {
            $this->assertTrue(get_string_manager()->string_exists("idevicetype:$type", 'mod_exelearning'), $type);
        }
    }

    /**
     * The XML parser and the legacy regex fallback must agree on the detected
     * objectid set for real, well-formed packages: this proves the DOM rewrite did
     * not change behaviour on the formats that ship today.
     */
    public function test_dom_and_regex_agree_on_real_packages(): void {
        $this->resetAfterTest();

        foreach (['real-multipage', 'real-datagame'] as $name) {
            $xml = $this->load_fixture_xml($name);
            $file = $this->make_package_file($xml);
            $pkg = new package($file);

            $ref = new \ReflectionClass($pkg);
            $loaddom = $ref->getMethod('load_dom');
            $loaddom->setAccessible(true);
            $fromdom = $ref->getMethod('detect_from_dom');
            $fromdom->setAccessible(true);
            $fromregex = $ref->getMethod('detect_gradable_idevices_regex');
            $fromregex->setAccessible(true);

            $dom = $loaddom->invoke($pkg, $xml);
            $this->assertInstanceOf(\DOMDocument::class, $dom);
            $domids = array_map(fn($i) => $i->objectid, $fromdom->invoke($pkg, $dom));
            $regexids = array_map(fn($i) => $i->objectid, $fromregex->invoke($pkg, $xml));
            sort($domids);
            sort($regexids);

            $this->assertSame($regexids, $domids, "DOM and regex disagree on {$name}");
        }
    }

    /**
     * Attribute order and quote style on the elements must not affect detection:
     * the XML parser normalises them, unlike a byte-level scan.
     */
    public function test_attributes_varied_order_and_quotes_ignored(): void {
        $this->resetAfterTest();

        $xml = "<?xml version='1.0' encoding=\"UTF-8\"?>\n"
            . "<ode version='2.0' xmlns=\"http://www.intef.es/xsd/ode\" data-extra='x'>\n"
            . "<odeNavStructure id=\"n1\" data-flag='1'>\n"
            . '<odePageId>p1</odePageId><pageName>Intro</pageName>' . "\n"
            . '<odePageId>p1</odePageId>' . "\n"
            . '<odeIdeviceId>idevice-tf-1</odeIdeviceId>' . "\n"
            . '<odeIdeviceTypeName>trueorfalse</odeIdeviceTypeName>' . "\n"
            . '<jsonProperties>{"isScorm":1}</jsonProperties>' . "\n"
            . '</odeNavStructure>' . "\n</ode>\n";

        $detected = $this->detect_raw($xml);

        $this->assertCount(1, $detected);
        $this->assertArrayHasKey('idevice-tf-1', $detected);
    }

    /**
     * XML entities in text are decoded by the parser: a page name with an escaped
     * ampersand comes back as the real character, not the raw entity.
     */
    public function test_entities_in_pagename_are_decoded(): void {
        $this->resetAfterTest();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">' . "\n"
            . '<odeNavStructure>' . "\n"
            . '<odePageId>p1</odePageId><pageName>Tom &amp; Jerry</pageName>' . "\n"
            . '<odePageId>p1</odePageId>' . "\n"
            . '<odeIdeviceId>idevice-tf-1</odeIdeviceId>' . "\n"
            . '<odeIdeviceTypeName>trueorfalse</odeIdeviceTypeName>' . "\n"
            . '<jsonProperties>{"isScorm":1}</jsonProperties>' . "\n"
            . '</odeNavStructure>' . "\n</ode>\n";

        $detected = $this->detect_raw($xml);

        $this->assertSame('Tom & Jerry', $detected['idevice-tf-1']->pagename);
    }

    /**
     * A multi-line CDATA jsonProperties payload (as real packages emit) is read
     * correctly: the CDATA section is unwrapped by the parser before the flag scan.
     */
    public function test_cdata_multiline_payload_detected(): void {
        $this->resetAfterTest();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<ode xmlns="http://www.intef.es/xsd/ode" version="2.0">' . "\n"
            . '<odeNavStructure>' . "\n"
            . '<odePageId>p1</odePageId><pageName>Intro</pageName>' . "\n"
            . '<odePageId>p1</odePageId>' . "\n"
            . '<odeIdeviceId>idevice-tf-1</odeIdeviceId>' . "\n"
            . '<odeIdeviceTypeName>trueorfalse</odeIdeviceTypeName>' . "\n"
            . "<jsonProperties><![CDATA[\n{\n  \"question\": \"<p>2+2?</p>\",\n  \"isScorm\": 1\n}\n]]></jsonProperties>\n"
            . '</odeNavStructure>' . "\n</ode>\n";

        $detected = $this->detect_raw($xml);

        $this->assertArrayHasKey('idevice-tf-1', $detected);
    }

    /**
     * A package whose archive has no content.xml yields null, not an empty list:
     * nothing is known about its iDevices (and it does not error).
     */
    public function test_missing_content_xml_returns_null(): void {
        $this->resetAfterTest();

        $tmp = make_request_directory();
        file_put_contents($tmp . '/readme.txt', 'no manifest here');
        $packer = get_file_packer('application/zip');
        $zippath = make_request_directory() . '/pkg.elpx';
        $packer->archive_to_pathname(['readme.txt' => $tmp . '/readme.txt'], $zippath);

        $context = \context_system::instance();
        $fs = get_file_storage();
        $file = $fs->create_file_from_pathname([
            'contextid' => $context->id, 'component' => 'mod_exelearning', 'filearea' => 'package',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'nocontent.elpx',
        ], $zippath);

        $this->assertNull((new package($file))->detect_gradable_idevices());
    }

    /**
     * Detection reads only content.xml: the package media is never extracted to temp.
     *
     * Regression: stored_file::extract_to_pathname() ignores an $onlyfiles filter, so every
     * scan used to extract the whole archive, media included.
     */
    public function test_detection_extracts_only_content_xml(): void {
        $this->resetAfterTest();

        $tmp = make_request_directory();
        file_put_contents($tmp . '/content.xml', $this->build_content_xml([
            ['p1', 'idevice-tf', 'trueorfalse', "<answer>true</answer>\n", 1],
        ]));
        file_put_contents($tmp . '/source.bin', random_bytes(64));
        $zippath = make_request_directory() . '/pkg.elpx';
        get_file_packer('application/zip')->archive_to_pathname([
            'content.xml' => $tmp . '/content.xml',
            'content/resources/unextracted-media.bin' => $tmp . '/source.bin',
        ], $zippath);
        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => \context_system::instance()->id, 'component' => 'mod_exelearning',
            'filearea' => 'package', 'itemid' => 0, 'filepath' => '/', 'filename' => 'media.elpx',
        ], $zippath);

        $items = (new package($file))->detect_gradable_idevices();

        $this->assertCount(1, $items);
        $leaked = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            get_request_storage_directory(),
            \FilesystemIterator::SKIP_DOTS
        ));
        foreach ($leaked as $path) {
            $this->assertNotSame('unextracted-media.bin', $path->getFilename());
        }
    }

    /**
     * The entry is found by the name that Moodle gives it, which has no leading slash.
     */
    public function test_reads_content_xml_with_a_leading_slash(): void {
        $this->resetAfterTest();

        $xml = '<ode><odeNavStructure><odePageId>p1</odePageId></odeNavStructure></ode>';
        $zippath = make_request_directory() . '/slash.elpx';
        $zip = new \ZipArchive();
        $zip->open($zippath, \ZipArchive::CREATE);
        $zip->addFromString('/content.xml', $xml);
        $zip->close();
        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => \context_system::instance()->id, 'component' => 'mod_exelearning',
            'filearea' => 'package', 'itemid' => 0, 'filepath' => '/', 'filename' => 'slash.elpx',
        ], $zippath);

        $this->assertSame(package::SCAN_COMPLETE, (new package($file))->scan_gradable_idevices()['status']);
    }

    /**
     * No more of content.xml is read than the size it declares, which is the one the
     * limits of a package count.
     */
    public function test_reads_only_the_declared_size_of_content_xml(): void {
        $this->resetAfterTest();

        $xml = '<ode><odeNavStructure><odePageId>p1</odePageId></odeNavStructure></ode>';
        $zip = $this->make_package_file($xml . str_repeat('<', 1000))->get_content();
        $zip = str_replace(pack('V', strlen($xml) + 1000), pack('V', strlen($xml)), $zip, $headers);
        $this->assertSame(2, $headers);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => \context_system::instance()->id, 'component' => 'mod_exelearning',
            'filearea' => 'package', 'itemid' => 1, 'filepath' => '/', 'filename' => 'declared.elpx',
        ], $zip);

        $this->assertSame(package::SCAN_COMPLETE, (new package($file))->scan_gradable_idevices()['status']);
    }

    /**
     * The content.xml of a package that would unpack to more than any real one is not read.
     */
    public function test_oversized_package_is_not_read(): void {
        $this->resetAfterTest();

        $zippath = make_request_directory() . '/zeros.elpx';
        get_file_packer('application/zip')->archive_to_pathname([
            'content.xml' => ['<ode><odeNavStructure><odePageId>p1</odePageId></odeNavStructure></ode>'],
            'zeros.bin' => [str_repeat("\0", 11 * 1048576)],
        ], $zippath);
        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => \context_system::instance()->id, 'component' => 'mod_exelearning',
            'filearea' => 'package', 'itemid' => 0, 'filepath' => '/', 'filename' => 'zeros.elpx',
        ], $zippath);

        $this->assertNull((new package($file))->detect_gradable_idevices());
    }

    /**
     * A corrupt (non-zip) package yields null (unreadable, not "no gradable
     * iDevices") and does not throw.
     */
    public function test_corrupt_package_returns_null(): void {
        $this->resetAfterTest();

        $context = \context_system::instance();
        $fs = get_file_storage();
        $file = $fs->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_exelearning', 'filearea' => 'package',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'corrupt.elpx',
        ], 'this is not a zip archive at all');

        $result = (new package($file))->detect_gradable_idevices();
        // Moodle's zip packer reports "Not a zip archive." for the bad file.
        $this->assertDebuggingCalled();
        $this->assertNull($result);
    }

    /**
     * A reasonably large manifest (hundreds of gradable iDevices) is parsed fully:
     * the DOM parser handles real-world package sizes without truncation.
     */
    public function test_large_manifest_detected(): void {
        $this->resetAfterTest();

        $rows = [];
        for ($i = 1; $i <= 250; $i++) {
            $rows[] = ["page{$i}", "idevice-{$i}", 'trueorfalse', "<answer>{$i}</answer>\n", 1];
        }
        $detected = $this->detect($rows);

        $this->assertCount(250, $detected);
        $this->assertArrayHasKey('idevice-1', $detected);
        $this->assertArrayHasKey('idevice-250', $detected);
    }
}
