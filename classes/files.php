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
 * Files that the content of a mini app can use
 *
 * The content runs in a sandboxed frame that has no access to the Moodle session, so the files are served by
 * file.php with a user key that is valid only for the files of one activity. The files of the app, see app_files,
 * have another key, which expires.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class files {
    /** @var array Options of the file area, for the file manager and file_save_draft_area_files() */
    public const OPTIONS = ['subdirs' => 1, 'maxfiles' => -1, 'maxbytes' => 0];

    /** @var array Options of the icon file area, for the file manager and file_save_draft_area_files() */
    public const ICON_OPTIONS = ['subdirs' => 0, 'maxfiles' => 1, 'maxbytes' => 0, 'accepted_types' => ['.svg']];

    /**
     * Replaces the placeholder in the content with the URL of the files for the current user
     *
     * @param string $content student or teacher content
     * @param \cm_info $cm
     * @return string
     */
    public static function rewrite_urls(string $content, \cm_info $cm): string {
        if (!str_contains($content, constants::FILES_PLACEHOLDER)) {
            return $content;
        }
        return str_replace(constants::FILES_PLACEHOLDER, self::get_base_url($cm), $content);
    }

    /**
     * Replaces the placeholder with the URL of the files in all strings of the data
     *
     * @param mixed $data data that JSON can encode, with arrays or \stdClass for objects
     * @param \cm_info $cm
     * @return mixed
     */
    public static function rewrite_urls_in_data(mixed $data, \cm_info $cm): mixed {
        $url = null;
        $rewrite = function (mixed $value) use (&$rewrite, &$url, $cm): mixed {
            if (is_array($value)) {
                return array_map($rewrite, $value);
            }
            if ($value instanceof \stdClass) {
                return (object)array_map($rewrite, (array)$value);
            }
            if (!is_string($value) || !str_contains($value, constants::FILES_PLACEHOLDER)) {
                return $value;
            }
            $url ??= self::get_base_url($cm);
            return str_replace(constants::FILES_PLACEHOLDER, $url, $value);
        };
        return $rewrite($data);
    }

    /**
     * URL of the files for the current user, that replaces the placeholder
     *
     * @param \cm_info $cm
     * @return string
     */
    protected static function get_base_url(\cm_info $cm): string {
        global $USER;
        $key = get_user_key(constants::USER_KEY_SCRIPT, $USER->id, $cm->id);
        $path = '/' . $cm->id . '/' . $key . '/' . constants::FILEAREA;
        return \moodle_url::make_file_url('/mod/miniapp/file.php', $path)->out(false);
    }

    /**
     * Logs in the user of a key of file.php, the guest account included, and checks their access to the activity
     *
     * As require_user_key_login(), except for the guest account, which views the activity in a course that allows
     * guests. require_login() then checks the access to the activity, of guests too.
     *
     * @param string $script constants::USER_KEY_SCRIPT or constants::APP_FILES_KEY_SCRIPT
     * @param int $cmid
     * @param string $keyvalue
     * @return \cm_info
     */
    public static function require_key_login(string $script, int $cmid, string $keyvalue): \cm_info {
        global $DB;
        $key = validate_user_key($keyvalue, $script, $cmid);
        $user = $DB->get_record('user', ['id' => $key->userid]);
        if (!$user) {
            throw new \moodle_exception('invaliduserid');
        }
        if (!isguestuser($user)) {
            \core_user::require_active_user($user, true, true);
        }
        enrol_check_plugins($user, false);
        \core\session\manager::set_user($user);
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'miniapp');
        require_login($course, false, $cm, false, true);
        require_capability('mod/miniapp:view', $cm->context);
        return $cm;
    }

    /**
     * Deletes the user keys of an activity: of its files and of the files of its app
     *
     * @param int $cmid
     */
    public static function delete_user_keys(int $cmid): void {
        global $DB;
        foreach ([constants::USER_KEY_SCRIPT, constants::APP_FILES_KEY_SCRIPT] as $script) {
            $DB->delete_records('user_private_key', ['script' => $script, 'instance' => $cmid]);
        }
    }

    /**
     * The files of an activity
     *
     * @param \context_module $context
     * @return array[] each with path (as it follows the placeholder), size and mimetype, sorted by folder and name
     */
    public static function get_list(\context_module $context): array {
        $files = get_file_storage()->get_area_files(
            $context->id,
            'mod_miniapp',
            constants::FILEAREA,
            0,
            'filepath, filename',
            false
        );
        $result = [];
        foreach ($files as $file) {
            $result[] = [
                'path' => ltrim($file->get_filepath(), '/') . $file->get_filename(),
                'size' => (int)$file->get_filesize(),
                'mimetype' => (string)$file->get_mimetype(),
            ];
        }
        return $result;
    }

    /**
     * Finds a file of an activity by its path
     *
     * @param \context_module $context
     * @param string $path path of the file as it follows the placeholder, for example "images/cat.png"
     * @return \stored_file|null
     */
    public static function get_file(\context_module $context, string $path): ?\stored_file {
        $parts = explode('/', trim($path, '/'));
        $filename = array_pop($parts);
        $filepath = $parts ? '/' . implode('/', $parts) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'mod_miniapp', constants::FILEAREA, 0, $filepath, $filename);
        return ($file && !$file->is_directory()) ? $file : null;
    }

    /**
     * The icon of an activity
     *
     * @param \context_module $context
     * @return \stored_file|null
     */
    public static function get_icon(\context_module $context): ?\stored_file {
        $files = get_file_storage()->get_area_files($context->id, 'mod_miniapp', constants::ICON_FILEAREA, 0, 'id', false);
        return $files ? reset($files) : null;
    }

    /**
     * URL of the icon of an activity, which changes when the icon changes
     *
     * @param \context_module $context
     * @return \moodle_url|null
     */
    public static function get_icon_url(\context_module $context): ?\moodle_url {
        if (!$file = self::get_icon($context)) {
            return null;
        }
        return \moodle_url::make_pluginfile_url(
            $context->id,
            'mod_miniapp',
            constants::ICON_FILEAREA,
            $file->get_timemodified(),
            '/',
            $file->get_filename()
        );
    }

    /**
     * Checks that a draft area of the current user has at most one file, an SVG image, to become the icon
     *
     * @param int $draftitemid
     * @throws \moodle_exception invalidicon
     */
    public static function check_icon_draft(int $draftitemid): void {
        global $USER;
        $files = get_file_storage()->get_area_files(
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            $draftitemid,
            'id',
            false
        );
        $file = reset($files);
        if (count($files) > 1 || ($file && !file_is_svg_image_from_mimetype($file->get_mimetype()))) {
            throw new \moodle_exception('invalidicon', 'mod_miniapp');
        }
    }

    /**
     * Adds files from a draft area of the current user and deletes files, keeping the other files
     *
     * @param \context_module $context
     * @param int $draftitemid draft area with the files to add; a file replaces the file with the same path; 0 for none
     * @param string[] $deletepaths paths of the files to delete, as they follow the placeholder; if one of them is
     *     not found, nothing changes
     */
    public static function update(\context_module $context, int $draftitemid, array $deletepaths): void {
        global $USER;
        $delete = [];
        foreach ($deletepaths as $path) {
            if (!$file = self::get_file($context, $path)) {
                throw new \moodle_exception('filenotfound', 'mod_miniapp', '', $path);
            }
            $delete[] = $file;
        }
        foreach ($delete as $file) {
            $file->delete();
        }
        if (!$draftitemid) {
            return;
        }
        $fs = get_file_storage();
        $usercontext = \context_user::instance($USER->id);
        $target = ['contextid' => $context->id, 'component' => 'mod_miniapp', 'filearea' => constants::FILEAREA, 'itemid' => 0];
        foreach ($fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'filepath, filename', false) as $file) {
            if ($file->get_filepath() !== '/') {
                $fs->create_directory($context->id, 'mod_miniapp', constants::FILEAREA, 0, $file->get_filepath());
            }
            $existing = $fs->get_file(
                $context->id,
                'mod_miniapp',
                constants::FILEAREA,
                0,
                $file->get_filepath(),
                $file->get_filename()
            );
            if ($existing) {
                $existing->delete();
            }
            $fs->create_file_from_storedfile($target, $file);
        }
    }
}
