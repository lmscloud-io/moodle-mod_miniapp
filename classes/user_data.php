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

namespace mod_miniapp;

/**
 * The data that users create in an activity, which only its backend understands
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class user_data {
    /**
     * Whether an activity has user data, see constants::USER_DATA_TABLES
     *
     * @param int $miniappid
     * @return bool
     */
    public static function exists(int $miniappid): bool {
        global $DB;
        foreach (constants::USER_DATA_TABLES as $table) {
            if ($DB->record_exists($table, ['miniappid' => $miniappid])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Refuses to change the backend of an activity that has user data
     *
     * @param int $miniappid
     * @param string $oldbackend
     * @param string $newbackend
     * @throws \moodle_exception backendlocked
     */
    public static function check_backend_change(int $miniappid, string $oldbackend, string $newbackend): void {
        if ($oldbackend !== $newbackend && self::exists($miniappid)) {
            throw new \moodle_exception('backendlocked', 'mod_miniapp');
        }
    }
}
