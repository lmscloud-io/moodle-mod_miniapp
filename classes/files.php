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
 * file.php with a user key that is valid only for the files of one activity and expires, see app_files::get_key().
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

    /** @var string Key in the URLs of file.php that store_urls() takes the key out of, which no user has */
    protected const NO_KEY = 'nokey';

    /**
     * Gives the content the URLs of file.php with the key of the current user
     *
     * See rewrite_urls_in_data().
     *
     * @param string $content student or teacher content
     * @param \cm_info $cm
     * @return string
     */
    public static function rewrite_urls(string $content, \cm_info $cm): string {
        return self::rewrite_urls_in_data($content, $cm);
    }

    /**
     * Gives all strings of the data the URLs of file.php with the key of the current user
     *
     * The placeholder of the files of the activity becomes the URL of the files, the placeholder of stored values the
     * URL of file.php of the activity, and a URL of file.php of the activity with the key of another user gets the key
     * of the current user, both only at the start of a string, see store_urls().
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
            if (!is_string($value)) {
                return $value;
            }
            $value = self::store_urls($value, $cm);
            if (!str_contains($value, constants::FILES_PLACEHOLDER) && !str_contains($value, constants::FILE_URL_PLACEHOLDER)) {
                return $value;
            }
            $url ??= self::get_base_url($cm);
            return str_replace(
                [constants::FILES_PLACEHOLDER, constants::FILE_URL_PLACEHOLDER],
                [$url . '/' . constants::FILEAREA, $url],
                $value
            );
        };
        return $rewrite($data);
    }

    /**
     * Replaces the URL of file.php of the activity, with any key, with the placeholder at the start of all strings of a
     * value to store, and takes the key out of these URLs and placeholders elsewhere in the strings
     *
     * A URL of file.php that an app stores has the key of the user who wrote it, and the key logs in as that user. The
     * stored value has the placeholder instead, which every reader gets with their own key, see rewrite_urls_in_data().
     * Only a URL at the start of a string surely points at this site: elsewhere, such as in the query of another URL,
     * it would send the key of each reader wherever the value points.
     *
     * @param mixed $data data that JSON can encode, with arrays or \stdClass for objects
     * @param \cm_info $cm
     * @return mixed
     */
    public static function store_urls(mixed $data, \cm_info $cm): mixed {
        if (is_array($data)) {
            return array_map(fn($value) => self::store_urls($value, $cm), $data);
        }
        if ($data instanceof \stdClass) {
            return (object)self::store_urls((array)$data, $cm);
        }
        if (
            !is_string($data)
            || (!str_contains($data, '/mod/miniapp/file.php') && !str_contains($data, constants::FILE_URL_PLACEHOLDER))
        ) {
            return $data;
        }
        $prefix = \moodle_url::make_file_url('/mod/miniapp/file.php', '/' . $cm->id . '/')->out(false);
        $pattern = preg_quote($prefix, '~') . '[a-zA-Z0-9]+(?=/|%2F)|' . preg_quote(constants::FILE_URL_PLACEHOLDER, '~');
        $start = preg_match('~^(?:' . $pattern . ')~', $data, $match) ? constants::FILE_URL_PLACEHOLDER : '';
        $rest = $start === '' ? $data : substr($data, strlen($match[0]));
        return $start . preg_replace_callback('~' . $pattern . '~', fn() => $prefix . self::NO_KEY, $rest);
    }

    /**
     * Removes the placeholders from all strings of data that an app sends
     *
     * Every reader gets the placeholders replaced with URLs that have their own key, see rewrite_urls_in_data(). A
     * placeholder that a user typed into a value would send the key of each reader wherever the value points.
     *
     * @param mixed $data data that JSON decoded, with arrays or \stdClass for objects
     * @param bool $keepfileurls whether to keep the placeholder of stored values, as values that were stored have it:
     *     a reader gets it with their key only at the start of a string, see store_urls()
     * @return mixed
     */
    public static function remove_placeholders(mixed $data, bool $keepfileurls = false): mixed {
        if (is_array($data)) {
            return array_map(fn($value) => self::remove_placeholders($value, $keepfileurls), $data);
        }
        if ($data instanceof \stdClass) {
            return (object)self::remove_placeholders((array)$data, $keepfileurls);
        }
        if (!is_string($data)) {
            return $data;
        }
        $placeholders = [constants::FILES_PLACEHOLDER];
        if (!$keepfileurls) {
            $placeholders[] = constants::FILE_URL_PLACEHOLDER;
        }
        do {
            $before = $data;
            $data = str_replace($placeholders, '', $data);
        } while ($data !== $before);
        return $data;
    }

    /**
     * URL of file.php of the activity with the key of the current user, which replaces the placeholders
     *
     * @param \cm_info $cm
     * @return string
     */
    public static function get_base_url(\cm_info $cm): string {
        $path = '/' . $cm->id . '/' . app_files::get_key($cm);
        return \moodle_url::make_file_url('/mod/miniapp/file.php', $path)->out(false);
    }

    /**
     * Logs in the user of a key of file.php, the guest account included, and checks their access to the activity
     *
     * As require_user_key_login(), except for the guest account, which views the activity in a course that allows
     * guests. require_login() then checks the access to the activity, of guests too.
     *
     * @param int $cmid
     * @param string $keyvalue
     * @return \cm_info
     */
    public static function require_key_login(int $cmid, string $keyvalue): \cm_info {
        global $DB;
        $key = validate_user_key($keyvalue, constants::FILES_KEY_SCRIPT, $cmid);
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
     * Deletes the user keys of file.php in an activity
     *
     * @param int $cmid
     */
    public static function delete_user_keys(int $cmid): void {
        global $DB;
        $DB->delete_records('user_private_key', ['script' => constants::FILES_KEY_SCRIPT, 'instance' => $cmid]);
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
     * @throws api_exception if the draft area has more than one file, or a file that is not an SVG image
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
            throw new api_exception('The icon must be one SVG file.');
        }
    }

    /**
     * The files of the activity at the given paths
     *
     * @param \context_module $context
     * @param string[] $paths paths of the files, as they follow the placeholder
     * @return \stored_file[]
     * @throws \moodle_exception filenotfound if one of them is not found
     */
    public static function get_files(\context_module $context, array $paths): array {
        return array_map(
            fn(string $path) => self::get_file($context, $path)
                ?? throw new \moodle_exception('filenotfound', 'mod_miniapp', '', $path),
            $paths
        );
    }

    /**
     * Adds files from a draft area of the current user and deletes files, keeping the other files
     *
     * @param \context_module $context
     * @param int $draftitemid draft area with the files to add; a file replaces the file with the same path; 0 for none
     * @param \stored_file[] $delete the files to delete, see get_files()
     */
    public static function update(\context_module $context, int $draftitemid, array $delete): void {
        global $USER;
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
