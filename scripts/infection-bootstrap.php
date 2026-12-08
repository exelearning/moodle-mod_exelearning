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
 * PHPUnit bootstrap for mutation testing runs (Infection) only.
 *
 * Infection swaps in a mutant by registering a userspace `file://` stream wrapper
 * that stays active for the whole PHPUnit process. PHP returns at most one 8 KiB
 * chunk per fread() from a userspace stream, and Moodle's zip_archive reads a
 * ZIP's central directory with a single fread(), so every test that unpacks a
 * real package fails with core warnings while the wrapper is active. Those
 * failures would count as killed mutants even when the mutation changed nothing.
 *
 * After Moodle boots, the mutated file is therefore loaded once through the
 * wrapper, so its mutated definition is the one PHP keeps, and the native
 * `file://` wrapper is restored before any test runs. Normal PHPUnit runs never
 * load this file: scripts/mutation-test.sh points only the plugin's generated
 * component configuration at it.
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
// Moodle is not loaded yet: this file is what loads it.
require_once(__DIR__ . '/../../../lib/phpunit/bootstrap.php');

// Scoped class name of the interceptor inside the pinned Infection PHAR.
$interceptor = 'Infected\Infection\StreamWrapper\IncludeInterceptor';
if (class_exists($interceptor, false)) {
    // The interceptor keeps the intercepted path in a private static property;
    // the pinned Infection version (see Makefile) is what makes this safe.
    $mutatedfile = (new ReflectionProperty($interceptor, 'intercept'))->getValue();
    if (!is_string($mutatedfile) || !is_file($mutatedfile)) {
        throw new RuntimeException('Infection interceptor exposes no file to mutate; check the pinned Infection version.');
    }
    require_once($mutatedfile);
    $interceptor::disable();
}
