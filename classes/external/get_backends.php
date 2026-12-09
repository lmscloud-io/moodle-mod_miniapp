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
use mod_miniapp\backend;

/**
 * Implementation of web service mod_miniapp_get_backends
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_backends extends external_api {
    /**
     * Describes the parameters for mod_miniapp_get_backends
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    /**
     * List the backends available on the site with their instructions
     *
     * Mini app must be enabled on the site, and the user must be able to add or manage activities in some course.
     *
     * @return array
     */
    public static function execute(): array {
        $context = \context_system::instance();
        self::validate_context($context);
        backend::require_can_view_instructions();
        return ['backends' => backend::get_installed_backends_instructions()];
    }

    /**
     * Describe the return structure for mod_miniapp_get_backends
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'backends' => new external_multiple_structure(
                new external_single_structure([
                    'name' => new external_value(PARAM_PLUGIN, 'Name to use in the backend parameter'),
                    'displayname' => new external_value(PARAM_TEXT, 'Name of the backend as the activity form shows it'),
                    'instructions' => new external_value(
                        PARAM_RAW,
                        'Instructions for writing an app that uses this backend, in Markdown: what the backend does, ' .
                        'its configuration and how the app sends data to it. Empty if it has none.'
                    ),
                ]),
                'The backends available on the site. With no backend (empty backend parameter) the app only displays its content.'
            ),
        ]);
    }
}
