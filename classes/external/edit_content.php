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

/**
 * Implementation of web service mod_miniapp_edit_content
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class edit_content extends external_api {
    /**
     * Describes the parameters for mod_miniapp_edit_content
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id of the Mini app activity'),
            'field' => new external_value(
                PARAM_ALPHA,
                'Which HTML document to edit: "content" (what students see) or "teachercontent" (what teachers see).',
                VALUE_DEFAULT,
                'content'
            ),
            'edits' => new external_multiple_structure(
                new external_single_structure([
                    'oldtext' => new external_value(
                        PARAM_RAW,
                        'Exact text to replace. It must occur exactly once in the document as it is after the ' .
                        'previous edits: include enough surrounding text to make it unique.'
                    ),
                    'newtext' => new external_value(PARAM_RAW, 'Text to put in its place, empty to delete it'),
                ]),
                'Replacements, applied in order. If any of them cannot be applied, nothing is saved.'
            ),
        ]);
    }

    /**
     * Replace pieces of text in the student or teacher HTML of a Mini app activity
     *
     * @param int $cmid
     * @param string $field
     * @param array $edits
     * @return array
     */
    public static function execute(int $cmid, string $field, array $edits): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/modlib.php');

        ['cmid' => $cmid, 'field' => $field, 'edits' => $edits] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'field' => $field, 'edits' => $edits]
        );
        if (!in_array($field, ['content', 'teachercontent'])) {
            throw api_exception::invalid_value('field');
        }
        [$cm, $context, $miniapp] = helper::validate_cm($cmid);
        require_capability('moodle/course:manageactivities', $context);

        $text = str_replace("\r\n", "\n", (string)$miniapp->$field);
        foreach (array_values($edits) as $index => $edit) {
            $oldtext = str_replace("\r\n", "\n", $edit['oldtext']);
            $count = $oldtext === '' ? 0 : substr_count($text, $oldtext);
            if ($count === 0) {
                throw new api_exception('Edit ' . ($index + 1) . ': the old text was not found in the document. Read the ' .
                    'current document and try again.');
            } else if ($count > 1) {
                throw new api_exception('Edit ' . ($index + 1) . ': the old text occurs ' . $count . ' times in the document. ' .
                    'Include more surrounding text so that it occurs once.');
            }
            $text = str_replace($oldtext, str_replace("\r\n", "\n", $edit['newtext']), $text);
        }

        $course = get_course($cm->course);
        [$cm, , , $data] = \get_moduleinfo_data(get_coursemodule_from_id('miniapp', $cm->id, 0, false, MUST_EXIST), $course);
        unset($data->gradepass);
        $data->$field = $text;
        \update_moduleinfo($cm, $data, $course);
        return [];
    }

    /**
     * Describe the return structure for mod_miniapp_edit_content
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([]);
    }
}
