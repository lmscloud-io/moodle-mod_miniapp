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
use core_external\external_single_structure;
use core_external\external_value;
use mod_miniapp\files;

/**
 * Implementation of web service mod_miniapp_update_module
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class update_module extends external_api {
    /**
     * Describes the parameters for mod_miniapp_update_module
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(
                PARAM_INT,
                'Course module id of the Mini app activity. Pass only the fields that change; the others stay.'
            ),
            'name' => new external_value(PARAM_TEXT, 'Activity name', VALUE_DEFAULT, null),
        ] + helper::common_parameters(true) + helper::settings_parameters(true) + helper::files_parameters(true));
    }

    /**
     * Change the settings of a Mini app activity. Only the parameters given change.
     *
     * @param int $cmid
     * @param string|null $name
     * @param string|null $intro
     * @param int|null $introformat
     * @param int|null $introdraftitemid
     * @param int|null $visible
     * @param bool|null $showdescription
     * @param string|null $idnumber
     * @param string|null $lang
     * @param array|null $tags
     * @param string|null $content
     * @param string|null $teachercontent
     * @param string|null $backend
     * @param string|null $backendconfig
     * @param string|null $width
     * @param string|null $height
     * @param string|null $studentviewlabel
     * @param string|null $teacherviewlabel
     * @param int|null $grade
     * @param float|null $gradepass
     * @param int|null $groupmode
     * @param int|null $timeopen
     * @param int|null $timeclose
     * @param int|null $filesdraftitemid
     * @param int|null $icondraftitemid
     * @param array|null $deletefiles
     * @return array
     */
    public static function execute(
        int $cmid,
        ?string $name = null,
        ?string $intro = null,
        ?int $introformat = null,
        ?int $introdraftitemid = null,
        ?int $visible = null,
        ?bool $showdescription = null,
        ?string $idnumber = null,
        ?string $lang = null,
        ?array $tags = null,
        ?string $content = null,
        ?string $teachercontent = null,
        ?string $backend = null,
        ?string $backendconfig = null,
        ?string $width = null,
        ?string $height = null,
        ?string $studentviewlabel = null,
        ?string $teacherviewlabel = null,
        ?int $grade = null,
        ?float $gradepass = null,
        ?int $groupmode = null,
        ?int $timeopen = null,
        ?int $timeclose = null,
        ?int $filesdraftitemid = null,
        ?int $icondraftitemid = null,
        ?array $deletefiles = null
    ): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/gradelib.php');

        $params = array_filter(self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'name' => $name,
            'intro' => $intro,
            'introformat' => $introformat,
            'introdraftitemid' => $introdraftitemid,
            'visible' => $visible,
            'showdescription' => $showdescription,
            'idnumber' => $idnumber,
            'lang' => $lang,
            'tags' => $tags,
            'content' => $content,
            'teachercontent' => $teachercontent,
            'backend' => $backend,
            'backendconfig' => $backendconfig,
            'width' => $width,
            'height' => $height,
            'studentviewlabel' => $studentviewlabel,
            'teacherviewlabel' => $teacherviewlabel,
            'grade' => $grade,
            'gradepass' => $gradepass,
            'groupmode' => $groupmode,
            'timeopen' => $timeopen,
            'timeclose' => $timeclose,
            'filesdraftitemid' => $filesdraftitemid,
            'icondraftitemid' => $icondraftitemid,
            'deletefiles' => $deletefiles,
        ]), fn($value) => $value !== null);
        [$cm, $context] = helper::validate_cm($params['cmid']);
        require_capability('moodle/course:manageactivities', $context);

        $course = get_course($cm->course);
        [$cm, , , $data] = \get_moduleinfo_data(get_coursemodule_from_id('miniapp', $cm->id, 0, false, MUST_EXIST), $course);
        // The stored passing grade is formatted for display; leave it to the grade item unless it changes.
        unset($data->gradepass);
        foreach (['name', 'lang', 'tags'] as $field) {
            if (array_key_exists($field, $params)) {
                $data->$field = $params[$field];
            }
        }
        if (array_key_exists('idnumber', $params)) {
            $data->cmidnumber = $params['idnumber'];
            if (!grade_verify_idnumber($data->cmidnumber, $course->id, null, $cm)) {
                throw new \moodle_exception('idnumbertaken', 'error');
            }
        }
        if (array_key_exists('visible', $params)) {
            helper::apply_visibility($data, $params['visible']);
        }
        if (array_key_exists('showdescription', $params)) {
            $data->showdescription = (int)$params['showdescription'];
        }
        // The prepared editor keeps the stored files unless a new draft area replaces them.
        if (array_key_exists('intro', $params)) {
            $data->introeditor['text'] = $params['intro'];
        }
        if (array_key_exists('introformat', $params)) {
            $data->introeditor['format'] = $params['introformat'];
        }
        if (array_key_exists('introdraftitemid', $params)) {
            $data->introeditor['itemid'] = $params['introdraftitemid'];
        }
        helper::apply_settings($data, $params, $course->id);
        if (isset($params['icondraftitemid'])) {
            files::check_icon_draft($params['icondraftitemid']);
            $data->icon = $params['icondraftitemid'];
        }
        if (isset($params['filesdraftitemid']) || isset($params['deletefiles'])) {
            files::update($context, (int)($params['filesdraftitemid'] ?? 0), $params['deletefiles'] ?? []);
        }
        \update_moduleinfo($cm, $data, $course);
        return [];
    }

    /**
     * Describe the return structure for mod_miniapp_update_module
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([]);
    }
}
