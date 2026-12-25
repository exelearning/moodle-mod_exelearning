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

namespace mod_exelearning\local;

use advanced_testcase;

/**
 * Unit tests for the package manager extracted from lib.php (DEC-71-01).
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_exelearning\local\package_manager
 */
final class package_manager_test extends advanced_testcase {
    /**
     * Stores a built ZIP in the 'package' filearea at a chosen itemid.
     *
     * @param int $contextid
     * @param string[] $entries Map of zip entry name => string content.
     * @param int $itemid
     * @param string $filename
     * @return \stored_file
     */
    private function store_zip(int $contextid, array $entries, int $itemid, string $filename): \stored_file {
        $stage = make_request_directory();
        $files = [];
        foreach ($entries as $name => $content) {
            $abs = $stage . '/' . $name;
            check_dir_exists(dirname($abs));
            file_put_contents($abs, $content);
            $files[$name] = $abs;
        }
        $zip = make_request_directory() . '/' . $filename;
        get_file_packer('application/zip')->archive_to_pathname($files, $zip);

        return get_file_storage()->create_file_from_pathname([
            'contextid' => $contextid,
            'component' => 'mod_exelearning',
            'filearea'  => 'package',
            'itemid'    => $itemid,
            'filepath'  => '/',
            'filename'  => $filename,
        ], $zip);
    }

    /**
     * validate_content_xml() accepts a ZIP that carries content.xml at its root and
     * rejects one that does not (DEC-16-01).
     */
    public function test_validate_content_xml(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $contextid = (int) \context_module::instance($cm->cmid)->id;

        $valid = $this->store_zip($contextid, ['content.xml' => '<ode/>'], 0, 'valid.elpx');
        $this->assertTrue(package_manager::validate_content_xml($valid));

        $invalid = $this->store_zip($contextid, ['index.html' => '<html></html>'], 5, 'invalid.zip');
        $this->assertFalse(package_manager::validate_content_xml($invalid));
    }

    /**
     * upload_error() names the reason an upload cannot be used. A project saved by an
     * older eXeLearning (it carries contentv3.xml instead of content.xml) gets its own
     * reason, so the form can say how to convert it (exelearning issue 2729).
     */
    public function test_upload_error_tells_a_legacy_project_from_any_other_file(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $contextid = (int) \context_module::instance($cm->cmid)->id;

        $valid = $this->store_zip($contextid, ['content.xml' => '<ode/>'], 0, 'valid.elpx');
        $this->assertNull(package_manager::upload_error($valid));

        $legacy = $this->store_zip($contextid, ['contentv3.xml' => '<instance/>', 'content.data' => ''], 1, 'old.zip');
        $this->assertSame('err_legacyelp', package_manager::upload_error($legacy));

        $other = $this->store_zip($contextid, ['index.html' => '<html></html>'], 2, 'other.zip');
        $this->assertSame('err_nocontentxml', package_manager::upload_error($other));

        $notzip = get_file_storage()->create_file_from_string([
            'contextid' => $contextid, 'component' => 'mod_exelearning', 'filearea' => 'package',
            'itemid' => 3, 'filepath' => '/', 'filename' => 'notes.zip',
        ], 'not an archive');
        $this->assertSame('err_nocontentxml', package_manager::upload_error($notzip));
        // Core's zip reader leaves a developer notice about a file that is no archive.
        $this->resetDebugging();
    }

    /**
     * Packages at the limits of what they may unpack to, and just past each one.
     *
     * @return array[] Size of the file, its entries as name => size, and the expected reason.
     */
    public static function unpack_limits_provider(): array {
        $content = ['content.xml' => 0];
        $many = $content + array_fill_keys(array_map(fn($i) => "f$i", range(1, 9999)), 0);
        $folders = $content + array_fill_keys(array_map(fn($i) => $i . str_repeat('/a', 10), range(1, 1000)), 0);
        return [
            'a normal package' => [500000, $content + ['index.html' => 9000, 'libs/a.js' => 700000], null],
            '10 MB in a small file' => [1, $content + ['a' => 10 * 1048576], null],
            'one byte over 10 MB' => [1, $content + ['a' => 10 * 1048576 + 1], 'migrateextractfailed'],
            '100 times the size of the file' => [200000, $content + ['a' => 15000000, 'b' => 5000000], null],
            'one byte over 100 times' => [200000, $content + ['a' => 15000000, 'b' => 5000001], 'migrateextractfailed'],
            'a negative size' => [1, $content + ['a' => -1], 'migrateextractfailed'],
            '10,000 folders' => [1, $folders, null],
            '10,001 folders' => [1, $folders + ['last/a' => 0], 'migrateextractfailed'],
            'folders of 253 characters' => [1, $content + [str_repeat('ñ', 253) . '/a' => 0], null],
            'folders of 254 characters' => [1, $content + [str_repeat('ñ', 254) . '/a' => 0], 'migrateextractfailed'],
            'a name of 255 characters' => [1, $content + ['content/resources/' . str_repeat('ñ', 255) => 0], null],
            'a name of 256 characters' => [1, $content + [str_repeat('ñ', 256) => 0], 'migrateextractfailed'],
            'an entry without a name' => [1, $content + ['' => 0], null],
            '10,000 entries' => [1, $many, null],
            '10,001 entries' => [1, $many + ['last' => 0], 'migrateextractfailed'],
            'over a limit, but a legacy project' => [1, ['contentv3.xml' => 11 * 1048576], 'err_legacyelp'],
            'over a limit, without content.xml' => [1, ['index.html' => 11 * 1048576], 'err_nocontentxml'],
        ];
    }

    /**
     * A package that would unpack to more than any real one is refused in the form. A
     * file that is no package keeps its own reason.
     *
     * @dataProvider unpack_limits_provider
     * @param int $filesize Size of the file.
     * @param int[] $sizes Declared size of each entry, by name.
     * @param string|null $error The expected reason.
     */
    public function test_upload_error_limits_what_a_package_unpacks_to(int $filesize, array $sizes, ?string $error): void {
        $file = $this->createStub(\stored_file::class);
        $file->method('get_filesize')->willReturn($filesize);
        $file->method('list_files')->willReturn(array_map(
            fn($name, $size) => (object) ['pathname' => $name, 'size' => $size],
            array_keys($sizes),
            $sizes
        ));

        $this->assertSame($error, package_manager::upload_error($file));
    }

    /**
     * get_stored_package() finds the stored archive regardless of its itemid and
     * returns the most recent one (highest itemid) when several exist — the form
     * stores at 0, the editor at the revision, the Playground at 1.
     */
    public function test_get_stored_package_scans_all_itemids(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $contextid = (int) \context_module::instance($cm->cmid)->id;

        // Nothing stored yet.
        $this->assertNull(package_manager::get_stored_package($contextid));

        // Stored at a non-zero itemid (editor/Playground style): still located.
        $this->store_zip($contextid, ['content.xml' => '<ode/>'], 7, 'editor.elpx');
        $found = package_manager::get_stored_package($contextid);
        $this->assertInstanceOf(\stored_file::class, $found);
        $this->assertSame('editor.elpx', $found->get_filename());

        // With several itemids the most recent (highest itemid) wins.
        $this->store_zip($contextid, ['content.xml' => '<ode/>'], 0, 'form.elpx');
        $latest = package_manager::get_stored_package($contextid);
        $this->assertSame(7, (int) $latest->get_itemid());
    }
}
