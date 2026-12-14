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

namespace mod_exelearning\fixtures;

/**
 * A lock factory that lets something else take a lock first, once.
 *
 * Set as `$CFG->lock_factory` in a test, with a callback in $first: the next request
 * for a lock runs it before the lock is granted, as a request that won the lock would
 * have run. It extends a core factory so that it keeps whatever the lock_factory
 * interface asks of the Moodle version under test.
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class interrupting_lock_factory extends \core\lock\file_lock_factory {
    /** @var callable|null Called with the resource by the next request for a lock. */
    public static $first = null;

    /**
     * Runs the callback waiting for a lock, then grants the lock.
     *
     * @param string $resource Resource to lock.
     * @param int $timeout Seconds to wait.
     * @param int $maxlifetime Unused.
     * @return \core\lock\lock|false
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        $first = self::$first;
        self::$first = null;
        if ($first !== null) {
            $first($resource);
        }
        return parent::get_lock($resource, $timeout, $maxlifetime);
    }
}
