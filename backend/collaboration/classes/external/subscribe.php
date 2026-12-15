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

/**
 * Registers the current channel of a board for a page that has loaded, so that the page joins it
 *
 * The session must be writable, because the channel is registered in it.
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class subscribe extends external_api {
    /**
     * Describes the parameters
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id of the Mini app activity'),
            'groupid' => new external_value(PARAM_INT, 'The group of the page, 0 without groups'),
        ]);
    }

    /**
     * Registers the board's current channel
     *
     * @param int $cmid
     * @param int $groupid
     * @return array channel, hash and subscription, see backend::register_subscription()
     */
    public static function execute(int $cmid, int $groupid): array {
        ['cmid' => $cmid, 'groupid' => $groupid] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'groupid' => $groupid]
        );
        [$cm, $context, $miniapp] = \mod_miniapp\external\helper::validate_cm($cmid);
        require_capability('mod/miniapp:view', $context);
        backend::check_enabled($miniapp);
        $access = new access($cm, $groupid);
        $backend = backend::create($miniapp);
        if (!$backend instanceof backend) {
            throw new \mod_miniapp\api_exception('The backend does not support the action "subscribe".');
        }
        $registered = $backend->register_subscription($cm, $access);
        $registered['subscription'] = json_encode($registered['subscription']);
        return $registered;
    }

    /**
     * Describes the result
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'channel' => new external_value(PARAM_RAW, 'The details of the channel'),
            'hash' => new external_value(
                PARAM_ALPHANUM,
                'The hash of the channel, null when the page cannot join it',
                VALUE_REQUIRED,
                null,
                NULL_ALLOWED
            ),
            'subscription' => new external_value(PARAM_RAW, 'JSON of the data for subscribe() of tool_realtime/api, '
                . 'null when the page cannot join the channel'),
        ]);
    }
}
