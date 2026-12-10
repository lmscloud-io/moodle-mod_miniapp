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
use mod_miniapp\constants;
use mod_miniapp\files;

/**
 * Implementation of web service mod_miniapp_pre_update
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pre_update extends external_api {
    /**
     * Describes the parameters for mod_miniapp_pre_update
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id of the Mini app activity'),
            'includehtml' => new external_value(
                PARAM_BOOL,
                'Whether to return content and teachercontent, which can be long. Set it only when they must change.',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * The settings of a Mini app activity as they are stored, named as mod_miniapp_update_module takes them
     *
     * @param int $cmid
     * @param bool $includehtml
     * @return array
     */
    public static function execute(int $cmid, bool $includehtml = false): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        ['cmid' => $cmid, 'includehtml' => $includehtml] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'includehtml' => $includehtml]
        );
        [$cm, $context, $miniapp] = helper::validate_cm($cmid);
        require_capability('moodle/course:manageactivities', $context);

        $displayconfig = json_decode($miniapp->displayconfig ?? '', true) ?: [];
        $gradeitem = \grade_item::fetch([
            'itemtype' => 'mod',
            'itemmodule' => 'miniapp',
            'iteminstance' => $miniapp->id,
            'itemnumber' => 0,
            'courseid' => $cm->course,
        ]);

        $result = [
            'cmid' => $cm->id,
            'miniappid' => $miniapp->id,
            'courseid' => $cm->course,
            'name' => $miniapp->name,
            'intro' => $miniapp->intro,
            'introformat' => (int)$miniapp->introformat,
            'visible' => !$cm->visible ? 0 : ($cm->visibleoncoursepage ? 1 : -1),
            'showdescription' => (bool)$cm->showdescription,
            'idnumber' => (string)$cm->idnumber,
            'lang' => (string)$cm->lang,
            'tags' => array_values(\core_tag_tag::get_item_tags_array('core', 'course_modules', $cm->id)),
            'backend' => (string)$miniapp->backend,
            'backendconfig' => (string)$miniapp->backendconfig,
            'width' => (string)($displayconfig['width'] ?? constants::DEFAULT_WIDTH),
            'height' => (string)($displayconfig['height'] ?? constants::DEFAULT_HEIGHT),
            'studentviewlabel' => (string)($displayconfig['studentviewlabel'] ?? ''),
            'teacherviewlabel' => (string)($displayconfig['teacherviewlabel'] ?? ''),
            'grade' => (int)$miniapp->grade,
            'gradepass' => $gradeitem ? (float)$gradeitem->gradepass : 0.0,
            'groupmode' => (int)$cm->groupmode,
            'timeopen' => (int)$miniapp->timeopen,
            'timeclose' => (int)$miniapp->timeclose,
            'files' => files::get_list($context),
        ];
        if ($icon = files::get_icon($context)) {
            $result['icon'] = [
                'filename' => $icon->get_filename(),
                'size' => (int)$icon->get_filesize(),
                'mimetype' => (string)$icon->get_mimetype(),
            ];
        }
        if ($includehtml) {
            $result['content'] = (string)$miniapp->content;
            $result['teachercontent'] = (string)$miniapp->teachercontent;
        }
        return $result;
    }

    /**
     * Describe the return structure for mod_miniapp_pre_update
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'miniappid' => new external_value(PARAM_INT, 'Mini app instance id'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'name' => new external_value(PARAM_TEXT, 'Activity name'),
            'intro' => new external_value(PARAM_RAW, 'Description as stored, with @@PLUGINFILE@@ for embedded files'),
            'introformat' => new external_value(PARAM_INT, 'Format of intro'),
            'visible' => new external_value(
                PARAM_INT,
                '1 = shown on the course page, 0 = hidden, -1 = available but not shown on the course page'
            ),
            'showdescription' => new external_value(PARAM_BOOL, 'Whether the course page shows the description'),
            'idnumber' => new external_value(PARAM_RAW, 'ID number'),
            'lang' => new external_value(PARAM_RAW, 'Forced language, empty when none'),
            'tags' => new external_multiple_structure(new external_value(PARAM_TAG, 'Tag name'), 'Tags'),
            'content' => new external_value(PARAM_RAW, 'HTML that students see', VALUE_OPTIONAL),
            'teachercontent' => new external_value(PARAM_RAW, 'HTML that teachers see', VALUE_OPTIONAL),
            'backend' => new external_value(PARAM_RAW, 'Backend, empty when none'),
            'backendconfig' => new external_value(PARAM_RAW, 'Configuration of the backend, JSON'),
            'width' => new external_value(PARAM_RAW, 'Width of the frame'),
            'height' => new external_value(PARAM_RAW, 'Height of the frame'),
            'studentviewlabel' => new external_value(PARAM_TEXT, 'Text of the student view button, empty for the default'),
            'teacherviewlabel' => new external_value(PARAM_TEXT, 'Text of the teacher view button, empty for the default'),
            'grade' => new external_value(PARAM_INT, 'Maximum grade, 0 when not graded, negative for a scale'),
            'gradepass' => new external_value(PARAM_FLOAT, 'Grade needed to pass, 0 when none'),
            'groupmode' => new external_value(PARAM_INT, '0 = no groups, 1 = separate groups, 2 = visible groups'),
            'timeopen' => new external_value(PARAM_INT, 'When the activity opens, 0 for no opening time'),
            'timeclose' => new external_value(PARAM_INT, 'When the activity closes, 0 for no closing time'),
            'files' => new external_multiple_structure(
                new external_single_structure([
                    'path' => new external_value(PARAM_PATH, 'Path of the file as it follows @@PLUGINFILE@@/ in the HTML'),
                    'size' => new external_value(PARAM_INT, 'Size in bytes'),
                    'mimetype' => new external_value(PARAM_RAW, 'MIME type'),
                ]),
                'Files that the HTML can use. Change them with filesdraftitemid and deletefiles of ' .
                'mod_miniapp_update_module, not by sending this list back.'
            ),
            'icon' => new external_single_structure([
                'filename' => new external_value(PARAM_FILE, 'File name'),
                'size' => new external_value(PARAM_INT, 'Size in bytes'),
                'mimetype' => new external_value(PARAM_RAW, 'MIME type'),
            ], 'Icon of the activity, missing for the standard icon. Change it with icondraftitemid of ' .
                'mod_miniapp_update_module.', VALUE_OPTIONAL),
        ]);
    }
}
