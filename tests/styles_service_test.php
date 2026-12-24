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
use mod_exelearning\local\styles_service;

/**
 * Tests for the styles service safety guards and slug/upload helpers.
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_exelearning\local\styles_service
 */
final class styles_service_test extends advanced_testcase {
    /**
     * is_unsafe_zip_entry() rejects traversal, absolute, scheme and backslash
     * entries (the shared zip-slip guard).
     */
    public function test_is_unsafe_zip_entry(): void {
        // Safe relative paths inside the archive.
        $this->assertFalse(styles_service::is_unsafe_zip_entry('index.html'));
        $this->assertFalse(styles_service::is_unsafe_zip_entry('app/main.js'));
        $this->assertFalse(styles_service::is_unsafe_zip_entry('files/icons/a.svg'));

        // Unsafe: empty, parent traversal, absolute, backslash and URL schemes.
        $this->assertTrue(styles_service::is_unsafe_zip_entry(''));
        $this->assertTrue(styles_service::is_unsafe_zip_entry('../escape.txt'));
        $this->assertTrue(styles_service::is_unsafe_zip_entry('a/../../b'));
        $this->assertTrue(styles_service::is_unsafe_zip_entry('/etc/passwd'));
        $this->assertTrue(styles_service::is_unsafe_zip_entry('a\\b.txt'));
        $this->assertTrue(styles_service::is_unsafe_zip_entry('file:///etc/passwd'));
    }

    /**
     * is_allowed_filename() enforces the extension allow-list and permits
     * directory entries.
     */
    public function test_is_allowed_filename(): void {
        $this->assertTrue(styles_service::is_allowed_filename('style.css'));
        $this->assertTrue(styles_service::is_allowed_filename('app.js'));
        // The extension match is case-insensitive.
        $this->assertTrue(styles_service::is_allowed_filename('icon.PNG'));
        // A directory entry (trailing slash) is allowed.
        $this->assertTrue(styles_service::is_allowed_filename('fonts/'));

        // Disallowed extensions and extensionless files are blocked.
        $this->assertFalse(styles_service::is_allowed_filename('evil.php'));
        $this->assertFalse(styles_service::is_allowed_filename('nested.zip'));
        $this->assertFalse(styles_service::is_allowed_filename('noextension'));
    }

    /**
     * normalize_slug() lowercases, collapses unsafe characters to hyphens and
     * falls back to a safe default when nothing usable remains.
     */
    public function test_normalize_slug(): void {
        $this->assertSame('my-theme', styles_service::normalize_slug('My Theme!'));
        $this->assertSame('foo-bar-2', styles_service::normalize_slug('  Foo_Bar 2  '));
        $this->assertSame('already-good', styles_service::normalize_slug('already-good'));
        // Nothing usable falls back to the default slug.
        $this->assertSame('style', styles_service::normalize_slug('!!!'));
        $this->assertSame('style', styles_service::normalize_slug('   '));
    }

    /**
     * get_max_zip_size() returns the built-in default unless an admin override
     * is configured.
     */
    public function test_get_max_zip_size_default_and_override(): void {
        $this->resetAfterTest();

        $this->assertSame(styles_service::DEFAULT_MAX_ZIP_SIZE, styles_service::get_max_zip_size());

        set_config('styles_max_zip_size', 1234, 'exelearning');
        $this->assertSame(1234, styles_service::get_max_zip_size());
    }

    /**
     * parse_config_xml() reads the style metadata and normalises the slug.
     */
    public function test_parse_config_xml_reads_metadata(): void {
        $xml = '<config><name>My Style</name><title>My Style</title>'
            . '<version>1.2</version><author>ATE</author></config>';

        $meta = styles_service::parse_config_xml($xml);

        $this->assertSame('my-style', $meta['name']);
        $this->assertSame('My Style', $meta['title']);
        $this->assertSame('1.2', $meta['version']);
        $this->assertSame('ATE', $meta['author']);
    }

    /**
     * parse_config_xml() rejects a config that declares no name.
     */
    public function test_parse_config_xml_rejects_missing_name(): void {
        $this->expectException(\moodle_exception::class);
        styles_service::parse_config_xml('<config><name></name></config>');
    }

    /**
     * parse_config_xml() rejects malformed XML.
     */
    public function test_parse_config_xml_rejects_malformed_xml(): void {
        $this->expectException(\moodle_exception::class);
        styles_service::parse_config_xml('<config><name>x');
    }

    /**
     * parse_config_xml() rejects internal entity declarations (billion-laughs
     * style entity expansion) per the hardened parser policy (DEC-26-01).
     */
    public function test_parse_config_xml_rejects_entity_declarations(): void {
        $this->expectException(\moodle_exception::class);
        styles_service::parse_config_xml(
            '<?xml version="1.0"?><!DOCTYPE config [<!ENTITY x "y">]><config><name>&x;</name></config>'
        );
    }

    /**
     * parse_config_xml() rejects a DOCTYPE declaration outright (DEC-26-01).
     */
    public function test_parse_config_xml_rejects_doctype(): void {
        $this->expectException(\moodle_exception::class);
        styles_service::parse_config_xml(
            '<!DOCTYPE config SYSTEM "config.dtd"><config><name>ok</name></config>'
        );
    }

    /**
     * parse_config_xml() reads a config in UTF-16, and rejects a DOCTYPE in it too.
     */
    public function test_parse_config_xml_rejects_doctype_in_utf16(): void {
        $config = '<config><name>ok</name></config>';
        $utf16 = fn(string $xml): string => "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
        $this->assertSame('ok', styles_service::parse_config_xml($utf16($config))['name']);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('stylesupload_badxml', 'mod_exelearning'));
        styles_service::parse_config_xml($utf16('<!DOCTYPE config SYSTEM "config.dtd">' . $config));
    }

    /**
     * An error of the parser that does not stop it gives no PHP warning.
     */
    public function test_parse_config_xml_gives_no_warnings(): void {
        $config = '<config xml:id="1"><name>ok</name></config>';
        $this->assertSame('ok', styles_service::parse_config_xml($config)['name']);
    }

    /**
     * The errors of the parser are not kept: only whether it could read the document matters.
     *
     * @requires PHP 8.2
     */
    public function test_parse_config_xml_does_not_keep_parser_errors(): void {
        $source = '<theme>' . str_repeat("\x01", 100000);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        try {
            styles_service::parse_config_xml($source);
            $this->fail('A config.xml that is not well-formed must throw');
        } catch (\moodle_exception $e) {
            $this->assertSame('stylesupload_badxml', $e->errorcode);
        }

        $this->assertLessThan(5 * 1048576, memory_get_peak_usage() - $before);
    }

    /**
     * Build a minimal valid style ZIP (config.xml + one CSS) and return its path.
     *
     * @param string $name Style name for config.xml.
     * @return string
     */
    private function make_style_zip(string $name): string {
        $zippath = make_temp_directory('mod_exelearning') . '/style-' . random_string(6) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zippath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.xml', '<config><name>' . $name . '</name><title>' . $name
            . '</title><version>1.0</version></config>');
        $zip->addFromString('style.css', 'body { color: red; }');
        $zip->close();
        return $zippath;
    }

    /**
     * Build a ZIP that can declare sizes ZipArchive would never write, and return its path.
     *
     * @param array $files [contents, declared size] by name; without a declared size, the real one.
     * @return string
     */
    private function make_zip64(array $files): string {
        $body = '';
        $index = '';
        foreach ($files as $name => $file) {
            $packed = gzdeflate($file[0]);
            $extra = pack('vvPP', 1, 16, $file[1] ?? strlen($file[0]), strlen($packed));
            $header = pack('v5V3v2', 45, 0, 8, 0, 33, crc32($file[0]), 0xffffffff, 0xffffffff, strlen($name), strlen($extra));
            $index .= "PK\x01\x02" . pack('v', 45) . $header . pack('v3V2', 0, 0, 0, 0, strlen($body)) . $name . $extra;
            $body .= "PK\x03\x04" . $header . $name . $extra . $packed;
        }
        $end = pack('v4V2v', 0, 0, count($files), count($files), strlen($index), strlen($body), 0);
        $zippath = make_temp_directory('mod_exelearning') . '/zip64-' . random_string(6) . '.zip';
        file_put_contents($zippath, $body . $index . "PK\x05\x06" . $end);
        return $zippath;
    }

    /**
     * install_from_zip() extracts the style, records it in the registry and lists it.
     */
    public function test_install_from_zip_registers_style(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $entry = styles_service::install_from_zip($this->make_style_zip('My Style'), 'My Style.zip');

        $this->assertSame('my-style', $entry['id']);
        $this->assertSame('My Style', $entry['title']);
        $this->assertTrue($entry['enabled']);
        $this->assertNotEmpty($entry['css_files']);

        $this->assertArrayHasKey('my-style', styles_service::get_registry()['uploaded']);
        $slugs = array_column(styles_service::list_uploaded_styles(), 'id');
        $this->assertContains('my-style', $slugs);
    }

    /**
     * The registry round-trips through plugin config.
     */
    public function test_registry_roundtrip(): void {
        $this->resetAfterTest();

        $empty = styles_service::get_registry();
        $this->assertSame([], $empty['uploaded']);
        $this->assertSame([], $empty['disabled_builtins']);

        styles_service::save_registry([
            'uploaded' => ['foo' => ['title' => 'Foo']],
            'disabled_builtins' => ['bar'],
        ]);

        $loaded = styles_service::get_registry();
        $this->assertArrayHasKey('foo', $loaded['uploaded']);
        $this->assertSame(['bar'], $loaded['disabled_builtins']);
    }

    /**
     * allocate_unique_slug() avoids colliding with an already-registered slug.
     */
    public function test_allocate_unique_slug(): void {
        $this->resetAfterTest();

        $this->assertSame('my-style', styles_service::allocate_unique_slug('My Style'));

        styles_service::save_registry(['uploaded' => ['my-style' => []], 'disabled_builtins' => []]);
        $this->assertNotSame('my-style', styles_service::allocate_unique_slug('My Style'));
    }

    /**
     * The storage path and public URL builders use the normalised slug.
     */
    public function test_path_builders(): void {
        $this->assertStringEndsWith('/mod_exelearning/styles', styles_service::get_storage_dir());
        $this->assertStringEndsWith('/mod_exelearning/styles/my-style', styles_service::get_style_dir('My Style'));
        $this->assertStringContainsString(
            '/mod/exelearning/editor/styles.php/my-style',
            styles_service::get_style_url('My Style')
        );
    }

    /**
     * set_uploaded_enabled() toggles the flag and reports unknown slugs.
     */
    public function test_set_uploaded_enabled(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        styles_service::install_from_zip($this->make_style_zip('Theme A'), 'a.zip');

        $this->assertTrue(styles_service::set_uploaded_enabled('theme-a', false));
        $this->assertFalse(styles_service::get_registry()['uploaded']['theme-a']['enabled']);
        $this->assertTrue(styles_service::set_uploaded_enabled('theme-a', true));
        $this->assertTrue(styles_service::get_registry()['uploaded']['theme-a']['enabled']);

        $this->assertFalse(styles_service::set_uploaded_enabled('does-not-exist', false));
    }

    /**
     * set_builtin_enabled() adds/removes the id from disabled_builtins.
     */
    public function test_set_builtin_enabled(): void {
        $this->resetAfterTest();

        styles_service::set_builtin_enabled('intef', false);
        $this->assertContains('intef', styles_service::get_registry()['disabled_builtins']);

        styles_service::set_builtin_enabled('intef', true);
        $this->assertNotContains('intef', styles_service::get_registry()['disabled_builtins']);
    }

    /**
     * delete_uploaded() removes the registry entry and the extracted files.
     */
    public function test_delete_uploaded(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        styles_service::install_from_zip($this->make_style_zip('Theme B'), 'b.zip');
        $dir = styles_service::get_style_dir('theme-b');
        $this->assertDirectoryExists($dir);

        $this->assertTrue(styles_service::delete_uploaded('theme-b'));
        $this->assertArrayNotHasKey('theme-b', styles_service::get_registry()['uploaded']);
        $this->assertDirectoryDoesNotExist($dir);

        $this->assertFalse(styles_service::delete_uploaded('does-not-exist'));
    }

    /**
     * is_import_blocked() defaults to false and follows the admin setting.
     */
    public function test_is_import_blocked(): void {
        $this->resetAfterTest();

        $this->assertFalse(styles_service::is_import_blocked());
        set_config('stylesblockimport', 1, 'exelearning');
        $this->assertTrue(styles_service::is_import_blocked());
    }

    /**
     * build_theme_registry_override() lists enabled uploaded styles and omits
     * disabled ones.
     */
    public function test_build_theme_registry_override(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        styles_service::install_from_zip($this->make_style_zip('Theme C'), 'c.zip');

        $override = styles_service::build_theme_registry_override();
        $this->assertArrayHasKey('disabledBuiltins', $override);
        $this->assertArrayHasKey('blockImportInstall', $override);
        $this->assertSame('base', $override['fallbackTheme']);
        $this->assertContains('theme-c', array_column($override['uploaded'], 'id'));

        // A disabled style drops out of the override.
        styles_service::set_uploaded_enabled('theme-c', false);
        $this->assertNotContains(
            'theme-c',
            array_column(styles_service::build_theme_registry_override()['uploaded'], 'id')
        );
    }

    /**
     * validate_zip() rejects an empty file and a non-ZIP file.
     */
    public function test_validate_zip_rejects_bad_archives(): void {
        $this->resetAfterTest();

        $empty = make_temp_directory('mod_exelearning') . '/empty-' . random_string(6) . '.zip';
        file_put_contents($empty, '');
        try {
            styles_service::validate_zip($empty);
            $this->fail('Expected an exception for an empty archive.');
        } catch (\moodle_exception $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $notzip = make_temp_directory('mod_exelearning') . '/bad-' . random_string(6) . '.zip';
        file_put_contents($notzip, 'this is not a zip archive');
        $this->expectException(\moodle_exception::class);
        styles_service::validate_zip($notzip);
    }

    /**
     * validate_zip() requires a config.xml and rejects disallowed file types.
     */
    public function test_validate_zip_rejects_missing_config_and_bad_ext(): void {
        $this->resetAfterTest();

        // No config.xml.
        $noconf = make_temp_directory('mod_exelearning') . '/noconf-' . random_string(6) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($noconf, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('style.css', 'body{}');
        $zip->close();
        try {
            styles_service::validate_zip($noconf);
            $this->fail('Expected an exception for a missing config.xml.');
        } catch (\moodle_exception $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Disallowed extension.
        $badext = make_temp_directory('mod_exelearning') . '/badext-' . random_string(6) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($badext, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.xml', '<config><name>X</name></config>');
        $zip->addFromString('evil.php', '<?php echo 1;');
        $zip->close();
        $this->expectException(\moodle_exception::class);
        styles_service::validate_zip($badext);
    }

    /**
     * install_from_zip() rejects a package with no CSS file.
     */
    public function test_install_from_zip_requires_css(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $nocss = make_temp_directory('mod_exelearning') . '/nocss-' . random_string(6) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($nocss, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.xml', '<config><name>No CSS</name></config>');
        $zip->addFromString('readme.txt', 'just text');
        $zip->close();

        $this->expectException(\moodle_exception::class);
        styles_service::install_from_zip($nocss, 'nocss.zip');
    }

    /**
     * list_uploaded_files() and list_uploaded_styles() surface an installed style.
     */
    public function test_list_uploaded_files_and_styles(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        styles_service::install_from_zip($this->make_style_zip('Listed'), 'listed.zip');

        $this->assertContains('style.css', styles_service::list_uploaded_files('listed'));
        $this->assertContains('listed', array_column(styles_service::list_uploaded_styles(), 'id'));
    }

    /**
     * get_registry() tolerates a malformed persisted value.
     */
    public function test_get_registry_tolerates_malformed_json(): void {
        $this->resetAfterTest();
        set_config(styles_service::CONFIG_REGISTRY, 'not valid json', 'exelearning');

        $registry = styles_service::get_registry();
        $this->assertSame([], $registry['uploaded']);
        $this->assertSame([], $registry['disabled_builtins']);
    }

    /**
     * validate_zip() rejects an archive over the configured size cap.
     */
    public function test_validate_zip_rejects_oversize(): void {
        $this->resetAfterTest();
        $zippath = $this->make_style_zip('Too Big');
        $size = filesize($zippath);
        set_config('styles_max_zip_size', $size, 'exelearning');
        $this->assertSame('', styles_service::validate_zip($zippath)['prefix']);

        // One byte less, so that only the cap on the ZIP itself can refuse it.
        set_config('styles_max_zip_size', $size - 1, 'exelearning');
        $this->expectExceptionMessage(get_string('stylesupload_toolarge', 'mod_exelearning', display_size($size - 1)));
        styles_service::validate_zip($zippath);
    }

    /**
     * validate_zip() also limits what the archive unpacks to: five times the
     * allowed ZIP size.
     */
    public function test_validate_zip_limits_the_unpacked_size(): void {
        $this->resetAfterTest();
        set_config('styles_max_zip_size', 2000, 'exelearning');
        $config = '<config><name>Acme</name></config>';
        $room = 5 * 2000 - strlen($config);

        $fits = $this->make_zip64(['config.xml' => [$config], 'img/' => [''], 'style.css' => [str_repeat(' ', $room)]]);
        $this->assertSame('', styles_service::validate_zip($fits)['prefix']);

        $toomuch = $this->make_zip64(['config.xml' => [$config], 'style.css' => [str_repeat(' ', $room + 1)]]);
        $this->expectExceptionMessage(get_string('stylesupload_toolarge', 'mod_exelearning', display_size(10000)));
        styles_service::validate_zip($toomuch);
    }

    /**
     * A crafted entry can declare a negative size. It must not make room for the others.
     */
    public function test_validate_zip_rejects_a_negative_size(): void {
        $this->resetAfterTest();
        set_config('styles_max_zip_size', 2000, 'exelearning');

        $zippath = $this->make_zip64([
            'config.xml' => ['<config><name>Acme</name></config>'],
            'readme.txt' => ['x', -100000],
            'style.css' => [str_repeat(' ', 20000)],
        ]);
        $this->expectExceptionMessage(get_string('stylesupload_toolarge', 'mod_exelearning', display_size(10000)));
        styles_service::validate_zip($zippath);
    }

    /**
     * Parsing XML takes many times its size in memory, so a config.xml may weigh up to 64 KB.
     */
    public function test_validate_zip_limits_the_size_of_config_xml(): void {
        $this->resetAfterTest();
        $config = str_pad('<config><name>Acme</name></config>', 65536);
        $this->assertSame('', styles_service::validate_zip($this->make_zip64(['config.xml' => [$config]]))['prefix']);

        $this->expectExceptionMessage(get_string('stylesupload_badxml', 'mod_exelearning'));
        styles_service::validate_zip($this->make_zip64(['config.xml' => [$config . ' ']]));
    }

    /**
     * validate_zip() rejects an archive with more than one config.xml.
     */
    public function test_validate_zip_rejects_multiple_config(): void {
        $this->resetAfterTest();
        $zippath = make_temp_directory('mod_exelearning') . '/multi-' . random_string(6) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zippath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.xml', '<config><name>A</name></config>');
        $zip->addFromString('sub/config.xml', '<config><name>B</name></config>');
        $zip->addFromString('style.css', 'body{}');
        $zip->close();

        $this->expectException(\moodle_exception::class);
        styles_service::validate_zip($zippath);
    }

    /**
     * A style with an icons/ folder and a subdirectory exercises icon scanning,
     * recursive CSS discovery and recursive deletion.
     */
    public function test_style_with_icons_and_subdir(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $zippath = make_temp_directory('mod_exelearning') . '/rich-' . random_string(6) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zippath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('config.xml', '<config><name>Rich</name></config>');
        $zip->addFromString('style.css', 'body{}');
        $zip->addFromString('sub/extra.css', '.x{}');
        $zip->addFromString('icons/icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $zip->close();

        styles_service::install_from_zip($zippath, 'rich.zip');

        // The registry override scans the icons/ folder.
        $override = styles_service::build_theme_registry_override();
        $entry = null;
        foreach ($override['uploaded'] as $u) {
            if ($u['id'] === 'rich') {
                $entry = $u;
            }
        }
        $this->assertNotNull($entry);
        $this->assertNotEmpty($entry['icons']);

        // Deletion recurses into icons/ and sub/.
        $this->assertTrue(styles_service::delete_uploaded('rich'));
        $this->assertDirectoryDoesNotExist(styles_service::get_style_dir('rich'));
    }

    /**
     * validate_zip() rejects an archive whose files do not share the config.xml
     * root directory.
     */
    public function test_validate_zip_rejects_mixed_roots(): void {
        $this->resetAfterTest();
        $zippath = make_temp_directory('mod_exelearning') . '/mixed-' . random_string(6) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zippath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('theme/config.xml', '<config><name>X</name></config>');
        $zip->addFromString('rogue.css', 'body{}');
        $zip->close();

        $this->expectException(\moodle_exception::class);
        styles_service::validate_zip($zippath);
    }

    /**
     * Build a bundled editor whose layout matches the release ZIP: themes live
     * under files/perm/themes/base/ and data/ only ships bundle.json.zst.
     *
     * @param array $themes Map of theme directory name to config.xml contents (null writes no config.xml).
     * @return string The bundled editor directory.
     */
    private function make_bundled_editor(array $themes): string {
        global $CFG;
        $src = make_temp_directory('mod_exelearning/bt-' . random_string(6)) . '/static';
        make_writable_directory($src . '/app');
        make_writable_directory($src . '/data');
        file_put_contents($src . '/index.html', 'x');
        file_put_contents($src . '/data/bundle.json.zst', "\x28\xb5\x2f\xfd");
        foreach ($themes as $dir => $xml) {
            make_writable_directory($src . '/files/perm/themes/base/' . $dir);
            if ($xml !== null) {
                file_put_contents($src . '/files/perm/themes/base/' . $dir . '/config.xml', $xml);
            }
        }
        $CFG->mod_exelearning_bundled_editor_dir = $src;
        return $src;
    }

    /**
     * list_builtin_themes() reads each bundled theme's config.xml, so it works
     * with editor builds that only ship the compressed bundle.json.zst.
     */
    public function test_list_builtin_themes_reads_bundled_theme_configs(): void {
        $this->resetAfterTest();
        $this->make_bundled_editor([
            'base' => '<theme><name>base</name><title>Default</title><version>20260913</version>'
                . '<author>eXeLearning.net</author></theme>',
            'neo' => '<theme><name>neo</name><title>Neo</title></theme>',
        ]);

        $themes = styles_service::list_builtin_themes();

        $this->assertSame(['base', 'neo'], array_column($themes, 'id'));
        $this->assertSame('Default', $themes[0]['title']);
        $this->assertSame('20260913', $themes[0]['version']);
        $this->assertSame('eXeLearning.net', $themes[0]['author']);
    }

    /**
     * list_builtin_themes() skips theme directories without a readable config.xml.
     */
    public function test_list_builtin_themes_skips_invalid_theme_dirs(): void {
        $this->resetAfterTest();
        $this->make_bundled_editor([
            'broken' => '<theme><title>No name</title></theme>',
            'empty' => null,
            'zen' => '<theme><name>zen</name><title>Zen</title></theme>',
        ]);

        $this->assertSame(['zen'], array_column(styles_service::list_builtin_themes(), 'id'));
    }

    /**
     * list_builtin_themes() returns nothing when the bundled editor is absent.
     */
    public function test_list_builtin_themes_without_editor(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->mod_exelearning_bundled_editor_dir = make_temp_directory('mod_exelearning/none-' . random_string(6));

        $this->assertSame([], styles_service::list_builtin_themes());
    }
}
