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
use core_external\external_multiple_structure;
use core_external\external_value;
use mod_miniapp\api_exception;
use mod_miniapp\backend;
use mod_miniapp\constants;
use mod_miniapp\user_data;

/**
 * Parameter definitions and checks shared by the Mini app web service functions
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class helper {
    /**
     * Load a Mini app course module by its id and validate its context
     *
     * @param int $cmid Course module id
     * @return array [cm_info, \context_module, \stdClass miniapp record]
     */
    public static function validate_cm(int $cmid): array {
        global $DB;
        [, $cm] = get_course_and_cm_from_cmid($cmid, 'miniapp');
        $context = \context_module::instance($cm->id);
        external_api::validate_context($context);
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST);
        return [$cm, $context, $miniapp];
    }

    /**
     * A warning for one item of a batch that failed
     *
     * @param string $item What the item is, for example 'module'
     * @param int $itemid Its id, or its index in the batch
     * @param \Throwable $e
     * @return array In the external_warnings structure, whose warningcode allows letters and digits only
     */
    public static function warning(string $item, int $itemid, \Throwable $e): array {
        $code = $e instanceof \moodle_exception ? $e->errorcode : 'exception';
        return [
            'item' => $item,
            'itemid' => $itemid,
            'warningcode' => clean_param(str_replace('_', '', $code), PARAM_ALPHANUM),
            'message' => $e->getMessage(),
        ];
    }

    /**
     * Set the visibility fields of a module from the visible parameter (1, 0 or -1), as the module form does
     *
     * @param \stdClass $moduleinfo
     * @param int $visible
     */
    public static function apply_visibility(\stdClass $moduleinfo, int $visible): void {
        global $CFG;
        if ($visible === -1 && empty($CFG->allowstealth)) {
            throw new api_exception('An activity can be available but not shown on the course page only if the site ' .
                'allows it (allowstealth).');
        }
        $moduleinfo->visible = $visible === 0 ? 0 : 1;
        $moduleinfo->visibleoncoursepage = $visible === -1 ? 0 : 1;
    }

    /**
     * Description of the backend parameter, listing the available backends
     *
     * @return string
     */
    public static function backend_description(): string {
        $backends = ['"" (none: the app only displays its content, with no grades, completion or stored data)'];
        foreach (backend::get_available_backends() as $name => $displayname) {
            $backends[] = '"' . $name . '" (' . $displayname . ')';
        }
        return 'Backend that receives the data the app sends to the server and calculates grades and completion. ' .
            'One of: ' . implode(', ', $backends) . '.';
    }

    /**
     * Check the settings given to create_modules or update_module and copy them to the module data
     *
     * @param \stdClass $moduleinfo Module data for add_moduleinfo() or update_moduleinfo()
     * @param array $params Validated parameters; a missing or null setting is not changed
     * @param int $courseid
     */
    public static function apply_settings(\stdClass $moduleinfo, array $params, int $courseid): void {
        $params = array_filter($params, fn($value) => $value !== null);

        foreach (['width' => constants::WIDTH_REGEX, 'height' => constants::HEIGHT_REGEX] as $field => $regex) {
            if (array_key_exists($field, $params)) {
                $params[$field] = trim($params[$field]);
                if (!preg_match($regex, $params[$field])) {
                    throw api_exception::invalid_value($field);
                }
            }
        }

        $backendname = $params['backend'] ?? '';
        if ($backendname !== '' && !array_key_exists($backendname, backend::get_installed_backends())) {
            throw new api_exception('The backend "' . $backendname . '" is not installed.');
        }
        if ($backendname !== '' && $backendname !== (string)($moduleinfo->backend ?? '')) {
            if (!isset(\mod_miniapp\plugininfo\miniappbackend::get_enabled_plugins()[$backendname])) {
                throw new api_exception('The backend "' . $backendname . '" is disabled on this site.');
            }
        }
        if (array_key_exists('backend', $params) && !empty($moduleinfo->instance)) {
            user_data::check_backend_change((int)$moduleinfo->instance, (string)($moduleinfo->backend ?? ''), $backendname);
        }
        if (array_key_exists('backend', $params) || array_key_exists('backendconfig', $params)) {
            $backend = backend::create((object)['backend' => $params['backend'] ?? $moduleinfo->backend ?? '']);
            $error = $backend->validate_config(
                $params['backendconfig'] ?? (string)($moduleinfo->backendconfig ?? ''),
                (int)($moduleinfo->instance ?? 0)
            );
            if ($error !== null) {
                throw new api_exception($error);
            }
        }

        if (array_key_exists('grade', $params) && $params['grade'] < 0) {
            $scale = \grade_scale::fetch(['id' => -$params['grade']]);
            if (!$scale || ($scale->courseid && $scale->courseid != $courseid)) {
                throw new api_exception('The scale with id ' . -$params['grade'] . ' is not available in this course.');
            }
        }
        if (array_key_exists('gradepass', $params)) {
            $grade = (int)($params['grade'] ?? $moduleinfo->grade ?? 0);
            if ($params['gradepass'] < 0 || ($grade >= 0 && $params['gradepass'] > $grade)) {
                throw new api_exception('The passing grade must be between 0 and the maximum grade.');
            }
        }

        if (array_key_exists('groupmode', $params) && !in_array($params['groupmode'], [NOGROUPS, SEPARATEGROUPS, VISIBLEGROUPS])) {
            throw api_exception::invalid_value('groupmode');
        }
        $timeopen = (int)($params['timeopen'] ?? $moduleinfo->timeopen ?? 0);
        $timeclose = (int)($params['timeclose'] ?? $moduleinfo->timeclose ?? 0);
        if ($timeopen < 0 || $timeclose < 0 || ($timeopen && $timeclose && $timeclose <= $timeopen)) {
            throw new \moodle_exception('closebeforeopen', 'mod_miniapp');
        }

        foreach (array_keys(self::settings_parameters(true)) as $field) {
            if (array_key_exists($field, $params)) {
                $moduleinfo->$field = $params[$field];
            }
        }
    }

    /**
     * Description of the activity settings shared by create_modules, update_module and pre_update
     *
     * @param bool $forupdate Whether the description is for update_module, where every default is null
     *     ("not given"): a top-level VALUE_OPTIONAL would shift the arguments core passes to execute()
     * @return external_value[]
     */
    public static function settings_parameters(bool $forupdate): array {
        $optional = VALUE_DEFAULT;
        $default = fn($value) => $forupdate ? null : $value;
        $sandbox = 'It runs in a sandboxed iframe: scripts, forms, alert() and pop-ups work, but it has no access ' .
            'to the Moodle page, cookies, localStorage or sessionStorage. ' . (get_config('mod_miniapp', 'allowexternal') ?
            'Inline CSS and JavaScript, or load them from absolute URLs or from the files of the activity ' .
            '(see filesdraftitemid) as @@PLUGINFILE@@/filename.ext, such as <script src="@@PLUGINFILE@@/name.js">.' :
            'This site blocks everything that the app loads from other servers, and the requests it sends to them: ' .
            'inline CSS and JavaScript, or load them from the files of the activity (see filesdraftitemid) as ' .
            '@@PLUGINFILE@@/filename.ext, such as <script src="@@PLUGINFILE@@/name.js">, and put images, sounds and ' .
            'fonts there too.');
        return [
            'content' => new external_value(
                PARAM_RAW,
                'Complete HTML document that students see. ' . $sandbox,
                $optional,
                $default('')
            ),
            'teachercontent' => new external_value(
                PARAM_RAW,
                'Complete HTML document that teachers see, usually to review the results; they can switch to the ' .
                'student view. ' . $sandbox . ' Empty to show the student view to everybody.',
                $optional,
                $default('')
            ),
            'backend' => new external_value(
                PARAM_PLUGIN,
                self::backend_description(),
                $optional,
                $default('')
            ),
            'backendconfig' => new external_value(
                PARAM_RAW,
                'Configuration of the backend, JSON. Students cannot see it. Empty for none.',
                $optional,
                $default('')
            ),
            'width' => new external_value(
                PARAM_RAW,
                'Width of the frame: a number with px, % or vw, for example "100%" or "800px".',
                $optional,
                $default(constants::DEFAULT_WIDTH)
            ),
            'height' => new external_value(
                PARAM_RAW,
                'Height of the frame: "auto" to make it as high as the document of the app, or a number with px or ' .
                'vh, for example "600px" or "80vh".',
                $optional,
                $default(constants::DEFAULT_HEIGHT)
            ),
            'studentviewlabel' => new external_value(
                PARAM_TEXT,
                'Text of the button that switches to the student view, which only teachers see. Empty for ' .
                '"Student view".',
                $optional,
                $default('')
            ),
            'teacherviewlabel' => new external_value(
                PARAM_TEXT,
                'Text of the button that switches to the teacher view, which only teachers see. Empty for ' .
                '"Teacher view".',
                $optional,
                $default('')
            ),
            'grade' => new external_value(
                PARAM_INT,
                'Maximum grade in points. 0 = not graded. A negative number grades with a scale: -5 uses the scale ' .
                'with id 5.',
                $optional,
                $default(0)
            ),
            'gradepass' => new external_value(
                PARAM_FLOAT,
                'Grade needed to pass, used by the completion condition "receive a passing grade". 0 = none.',
                $optional,
                $default(0)
            ),
            'groupmode' => new external_value(
                PARAM_INT,
                'Group mode: 0 = no groups, 1 = separate groups, 2 = visible groups.' .
                ($forupdate ? '' : ' Default: the default group mode of the course.'),
                $optional,
                null
            ),
            'timeopen' => new external_value(
                PARAM_INT,
                'When the activity opens, as a Unix timestamp. Before it, the activity takes no answers and its boards ' .
                'are locked; students can still view it. 0 = no opening time.',
                $optional,
                $default(0)
            ),
            'timeclose' => new external_value(
                PARAM_INT,
                'When the activity closes, as a Unix timestamp, after the opening time. From then on, the activity ' .
                'takes no answers and its boards are locked; students can still view it. 0 = no closing time.',
                $optional,
                $default(0)
            ),
        ];
    }

    /**
     * Description of the parameters that change the files of the activity in create_modules and update_module
     *
     * @param bool $forupdate Whether the description is for update_module, which adds and deletes files
     * @return \core_external\external_description[]
     */
    public static function files_parameters(bool $forupdate): array {
        $params = [
            'filesdraftitemid' => new external_value(
                PARAM_INT,
                'Draft file area id with files that the HTML can use, such as images, sounds, fonts or data (JSON, ' .
                'CSV). Refer to a file as @@PLUGINFILE@@/filename.ext, or @@PLUGINFILE@@/folder/filename.ext, anywhere ' .
                'in the HTML, CSS or JavaScript, also with fetch(). Every user who can view the activity can open any ' .
                'of these files if they know its name.' .
                ($forupdate ? ' A file replaces the file with the same path; the other files stay.' : ''),
                VALUE_DEFAULT,
                $forupdate ? null : 0
            ),
            'icondraftitemid' => new external_value(
                PARAM_INT,
                'Draft file area id with one SVG file, the icon of the activity. The icon is displayed to the ' .
                'students next to activity name on the course page. One simple shape in an SVG document with ' .
                'viewBox="0 0 24 24", between 2 and 22 on both axes and recognizable at 24 pixels, with everything ' .
                'inside the document. Outlines in #212529 with stroke-width="1" and round caps and joins, like ' .
                'Moodle\'s own activity icons. Fill only small details, or use fill-opacity from 0.2 to 0.4 for a ' .
                'lighter area: Moodle repaints every colour in the colour of the activity type and keeps only the ' .
                'opacity.' .
                ($forupdate ? ' It replaces the icon the activity has now; an empty draft area removes it.' : ''),
                VALUE_DEFAULT,
                $forupdate ? null : 0
            ),
        ];
        if ($forupdate) {
            $params['deletefiles'] = new external_multiple_structure(
                new external_value(PARAM_PATH, 'Path of the file as it follows @@PLUGINFILE@@/, for example "images/cat.png"'),
                'Files to delete. mod_miniapp_pre_update lists the files. If one of them is not found, nothing changes.',
                VALUE_DEFAULT,
                null,
                NULL_ALLOWED
            );
        }
        return $params;
    }

    /**
     * Description of the common module fields shared by create_modules and update_module
     *
     * @param bool $forupdate Whether the description is for update_module, where every default is null
     * @return \core_external\external_description[]
     */
    public static function common_parameters(bool $forupdate): array {
        $optional = VALUE_DEFAULT;
        $default = fn($value) => $forupdate ? null : $value;
        return [
            'intro' => new external_value(
                PARAM_RAW,
                'Description of the activity (HTML), which students open from a line above the app. Files from ' .
                'introdraftitemid can be embedded as @@PLUGINFILE@@/filename.ext.',
                $optional,
                $default('')
            ),
            'introformat' => new external_value(
                PARAM_INT,
                'Format of intro: 1 = HTML, 0 = Moodle auto-format, 2 = plain text, 4 = Markdown.',
                $optional,
                $default(FORMAT_HTML)
            ),
            'introdraftitemid' => new external_value(
                PARAM_INT,
                'Draft file area id with the files embedded in intro.' .
                ($forupdate ? ' It replaces the files the description has now.' : ''),
                $optional,
                $default(0)
            ),
            'visible' => new external_value(
                PARAM_INT,
                'Availability: 1 = shown on the course page, 0 = hidden, ' .
                '-1 = available but not shown on the course page (if the site allows it).',
                $optional,
                $default(1)
            ),
            'showdescription' => new external_value(
                PARAM_BOOL,
                'Whether the course page shows the description (intro) below the link to the activity.',
                $optional,
                $default(false)
            ),
            'idnumber' => new external_value(PARAM_RAW, 'ID number of the activity.', $optional, $default('')),
            'lang' => new external_value(
                PARAM_LANG,
                'Language to force for the activity, for example "de". Empty for no forced language.',
                $optional,
                $default('')
            ),
            'tags' => new external_multiple_structure(
                new external_value(PARAM_TAG, 'Tag name'),
                'Tags of the activity.' . ($forupdate ? ' They replace the current tags.' : ''),
                $optional,
                $default([]),
                $forupdate ? NULL_ALLOWED : NULL_NOT_ALLOWED
            ),
        ];
    }
}
