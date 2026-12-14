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
 * Bootstrap for Infection's own process (infection.json5 "bootstrap").
 *
 * Infection reflects every class it mutates, so the Moodle classes they extend
 * (core_completion\activity_custom_completion, for example) must be loadable
 * there. ABORT_AFTER_CONFIG registers Moodle's class loader and stops before the
 * database connection; the tests themselves run in separate PHPUnit processes
 * with Moodle's normal PHPUnit bootstrap (see infection-bootstrap.php).
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
define('ABORT_AFTER_CONFIG', true);
require(__DIR__ . '/../../../config.php');
