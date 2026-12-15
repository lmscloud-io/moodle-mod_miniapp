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
use mod_miniapp\import;

/**
 * Implementation of web service mod_miniapp_import_submissions
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_submissions extends external_api {
    /**
     * Describes the parameters for mod_miniapp_import_submissions
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id of the Mini app activity'),
            'entries' => new external_multiple_structure(
                new external_single_structure([
                    'userid' => new external_value(PARAM_INT, 'The student whose work it is'),
                    'groupid' => new external_value(
                        PARAM_INT,
                        'The group of the board that receives the work, one of the student\'s groups; 0 for none',
                        VALUE_DEFAULT,
                        0
                    ),
                    'time' => new external_value(PARAM_INT, 'When the student made the work, 0 for now', VALUE_DEFAULT, 0),
                    'data' => new external_value(PARAM_RAW, self::get_data_description()),
                ]),
                'The work of students. Each entry adds new work and never changes the work that is stored',
                VALUE_DEFAULT,
                []
            ),
            'grades' => new external_multiple_structure(
                new external_single_structure([
                    'userid' => new external_value(PARAM_INT, 'The student'),
                    'grade' => new external_value(
                        PARAM_FLOAT,
                        'The overall grade in points, from 0 to the maximum grade of the activity; null clears it',
                        VALUE_OPTIONAL,
                        null,
                        NULL_ALLOWED
                    ),
                    'comment' => new external_value(
                        PARAM_RAW,
                        'The comment of the teacher, plain text; null clears it',
                        VALUE_OPTIONAL,
                        null,
                        NULL_ALLOWED
                    ),
                    'graderdata' => new external_value(
                        PARAM_RAW,
                        'The app\'s grading data that only graders see, JSON text of an object; null clears it',
                        VALUE_OPTIONAL,
                        null,
                        NULL_ALLOWED
                    ),
                    'studentdata' => new external_value(
                        PARAM_RAW,
                        'The app\'s grading data that the student sees, JSON text of an object; null clears it',
                        VALUE_OPTIONAL,
                        null,
                        NULL_ALLOWED
                    ),
                    'released' => new external_value(
                        PARAM_BOOL,
                        'Whether the student sees the grade and it goes to the gradebook',
                        VALUE_OPTIONAL
                    ),
                ]),
                'Overall grades for the whole activity, which replace the grades of the attempts in the gradebook. ' .
                    'A field left out keeps its value.',
                VALUE_DEFAULT,
                []
            ),
        ]);
    }

    /**
     * The description of the data of an entry, with the format of each backend that accepts the import
     *
     * @return string
     */
    protected static function get_data_description(): string {
        $lines = [];
        foreach (backend::get_import_formats() as $name => $format) {
            $lines[] = '- ' . $name . ': ' . $format;
        }
        return "The work as JSON text. Its format depends on the backend of the activity, which mod_miniapp_pre_update " .
            "returns with its configuration:\n" . implode("\n", $lines);
    }

    /**
     * Stores the work and the overall grades of students in a Mini app activity, all or none
     *
     * @param int $cmid
     * @param array $entries
     * @param array $grades
     * @return array
     */
    public static function execute(int $cmid, array $entries = [], array $grades = []): array {
        ['cmid' => $cmid, 'entries' => $entries, 'grades' => $grades] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'entries' => $entries, 'grades' => $grades]
        );
        [$cm, , $miniapp] = helper::validate_cm($cmid);
        return import::run($cm, $miniapp, $entries, $grades);
    }

    /**
     * Describe the return structure for mod_miniapp_import_submissions
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'entries' => new external_value(PARAM_INT, 'How many entries were stored'),
            'grades' => new external_value(PARAM_INT, 'How many overall grades were saved'),
        ]);
    }
}
