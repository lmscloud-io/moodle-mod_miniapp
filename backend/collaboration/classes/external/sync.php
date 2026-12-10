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

namespace miniappbackend_collaboration\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use miniappbackend_collaboration\access;
use miniappbackend_collaboration\backend;
use mod_miniapp\boards;

/**
 * The changes of the board of a page since a number, for the page module
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync extends external_api {
    /**
     * Describes the parameters
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id of the Mini app activity'),
            'groupid' => new external_value(PARAM_INT, 'The group of the page, 0 without groups'),
            'since' => new external_value(PARAM_INT, 'The number up to which the page has every change'),
        ]);
    }

    /**
     * The changes of the board since a number
     *
     * The board's row is read first: when its number is the page's, nothing else is loaded.
     *
     * @param int $cmid
     * @param int $groupid
     * @param int $since
     * @return array result: JSON of the changes, see backend::get_changes()
     */
    public static function execute(int $cmid, int $groupid, int $since): array {
        ['cmid' => $cmid, 'groupid' => $groupid, 'since' => $since] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'groupid' => $groupid, 'since' => $since]
        );
        [$cm, $context, $miniapp] = \mod_miniapp\external\helper::validate_cm($cmid);
        require_capability('mod/miniapp:view', $context);
        backend::check_enabled($miniapp);
        $access = new access($cm, $groupid);
        $backend = backend::create($miniapp);
        if (!$backend instanceof backend) {
            throw new \moodle_exception('backendactionnotsupported', 'mod_miniapp', '', 'sync');
        }
        $board = boards::get_board($cm->instance, $groupid);
        if ((int)($board->seq ?? 0) === $since) {
            $changes = ['seq' => $since, 'locked' => $backend->is_locked($board), 'items' => new \stdClass(),
                'deleted' => new \stdClass(), 'cleared' => []];
        } else {
            $changes = $backend->get_changes($cm, $access, $since);
        }
        return ['result' => json_encode(\mod_miniapp\files::rewrite_urls_in_data($changes, $cm))];
    }

    /**
     * Describes the result
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'result' => new external_value(PARAM_RAW, 'JSON of the changes: seq, locked, items, deleted and cleared'),
        ]);
    }
}
