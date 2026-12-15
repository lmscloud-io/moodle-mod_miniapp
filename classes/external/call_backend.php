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

namespace mod_miniapp\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_miniapp\api_exception;
use mod_miniapp\backend;
use mod_miniapp\constants;
use mod_miniapp\error_codes;
use mod_miniapp\files;

/**
 * Implementation of web service mod_miniapp_call_backend
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class call_backend extends external_api {
    /**
     * Describes the parameters for mod_miniapp_call_backend
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id of the Mini app activity'),
            'view' => new external_value(PARAM_ALPHA, 'The view that makes the calls: "student" or "teacher"'),
            'calls' => new external_multiple_structure(
                new external_single_structure([
                    'action' => new external_value(PARAM_ALPHANUMEXT, 'Name of the action'),
                    'data' => new external_value(PARAM_RAW, 'Data of the call, JSON'),
                ]),
                'Calls of the app, handled in order'
            ),
            'groupid' => new external_value(PARAM_INT, 'The group of the page, see backend::get_page_group()', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Pass the calls of a mini app to its backend
     *
     * @param int $cmid
     * @param string $view
     * @param array $calls
     * @param int $groupid
     * @return array
     */
    public static function execute(int $cmid, string $view, array $calls, int $groupid = 0): array {
        ['cmid' => $cmid, 'view' => $view, 'calls' => $calls, 'groupid' => $groupid] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'view' => $view, 'calls' => $calls, 'groupid' => $groupid]
        );
        [$cm, $context, $miniapp] = helper::validate_cm($cmid);
        require_capability('mod/miniapp:view', $context);
        backend::check_enabled($miniapp);
        if ($view === constants::VIEW_TEACHER) {
            require_capability('mod/miniapp:viewsubmissions', $context);
        } else if ($view !== constants::VIEW_STUDENT) {
            throw api_exception::invalid_value('view');
        }
        $groups = $groupid && groups_get_activity_groupmode($cm) ? groups_get_activity_allowed_groups($cm) : [];
        if ($groupid && !array_key_exists($groupid, $groups)) {
            throw new \moodle_exception('groupnotamember', 'group');
        }

        foreach ($calls as $i => $call) {
            $data = json_decode($call['data'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw api_exception::invalid_value('data');
            }
            $calls[$i]['data'] = files::remove_placeholders($data);
        }

        $backend = backend::create($miniapp);
        $results = $backend->handle_calls($cm, $view, $calls, $groupid);
        if (!array_is_list($results) || count($results) !== count($calls)) {
            throw new \coding_exception('The backend must return one result for each call');
        }
        foreach ($results as $i => $result) {
            if (is_array($result) && array_key_exists('result', $result)) {
                $json = json_encode(files::rewrite_urls_in_data($result['result'], $cm));
                if ($json === false) {
                    throw new \coding_exception('The backend returned a result that JSON cannot encode');
                }
                $results[$i] = ['result' => $json, 'error' => '', 'code' => ''];
            } else if (is_array($result) && is_string($result['error'] ?? null) && $result['error'] !== '') {
                $code = is_string($result['code'] ?? null) && $result['code'] !== '' ? $result['code'] : error_codes::ERROR;
                $results[$i] = ['result' => '', 'error' => $result['error'], 'code' => $code];
            } else {
                throw new \coding_exception('Each result of the backend must have a result or an error');
            }
        }
        return ['results' => $results];
    }

    /**
     * Describe the return structure for mod_miniapp_call_backend
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'results' => new external_multiple_structure(
                new external_single_structure([
                    'result' => new external_value(PARAM_RAW, 'Result of the call, JSON; empty if the call failed'),
                    'error' => new external_value(PARAM_RAW, 'Error message, to show as text; empty if the call succeeded'),
                    'code' => new external_value(PARAM_ALPHA, 'Code of the error for the app, see error_codes; empty if ' .
                        'the call succeeded'),
                ]),
                'Results of the calls, in the order of the calls'
            ),
        ]);
    }
}
