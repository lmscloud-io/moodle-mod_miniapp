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
 * Files of the app, which users upload from the app and the backend keeps with its records
 *
 * The file areas are listed in constants::APP_FILEAREAS. The app uploads a file into a new draft area of the user
 * (upload.php). The backend moves it into a file area, for example of the attempt when it saves the attempt, and its
 * data keeps the filename: filenames are unique in an item. The app gets the files with a URL of file.php, with the
 * key from get_key().
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class app_files {
    /** @var string[] The sizes of the user pictures that file.php serves, as core names them: 100, 35 and 512 pixels */
    public const USER_PICTURE_SIZES = ['f1', 'f2', 'f3'];

    /**
     * The files of a record, such as an attempt
     *
     * @param \cm_info $cm
     * @param int $itemid the id of the record
     * @param string $filearea one of constants::APP_FILEAREAS
     * @return \stored_file[] filename => file, by filename
     */
    public static function get_files(\cm_info $cm, int $itemid, string $filearea = constants::SUBMISSION_FILEAREA): array {
        $files = get_file_storage()->get_area_files($cm->context->id, 'mod_miniapp', $filearea, $itemid, 'filename', false);
        $result = [];
        foreach ($files as $file) {
            $result[$file->get_filename()] = $file;
        }
        return $result;
    }

    /**
     * The files of several records, in one query
     *
     * @param \cm_info $cm
     * @param string $filearea one of constants::APP_FILEAREAS
     * @param int[] $itemids the ids of the records
     * @return \stored_file[][] item id => filename => file, by filename, for the records that have files
     */
    public static function get_files_for_records(\cm_info $cm, string $filearea, array $itemids): array {
        global $DB;
        if (!$itemids) {
            return [];
        }
        [$sql, $params] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED);
        $records = $DB->get_records_select(
            'files',
            "contextid = :contextid AND component = :component AND filearea = :filearea AND itemid $sql AND filename <> '.'",
            $params + ['contextid' => $cm->context->id, 'component' => 'mod_miniapp', 'filearea' => $filearea],
            'itemid, filename'
        );
        $fs = get_file_storage();
        $result = [];
        foreach ($records as $record) {
            $result[(int)$record->itemid][$record->filename] = $fs->get_file_instance($record);
        }
        return $result;
    }

    /**
     * A file in a draft area of the current user, wherever it was uploaded
     *
     * For a draft id that the app gives, use get_uploaded_file().
     *
     * @param int $draftid
     * @param string $filename
     * @return \stored_file|null null if the current user has no such draft file
     */
    public static function get_draft_file(int $draftid, string $filename): ?\stored_file {
        global $USER;
        if (!isloggedin() || $draftid <= 0 || $filename === '' || $filename === '.') {
            return null;
        }
        $file = get_file_storage()->get_file(
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            $draftid,
            '/',
            $filename
        );
        return $file ?: null;
    }

    /**
     * A file that the current user uploaded from the app of an activity, still in the draft area
     *
     * The author of the activity writes the app, so the app may only use the drafts that it uploaded itself, and not
     * the other draft files of the user, such as those of a form or of another activity.
     *
     * @param \cm_info $cm
     * @param int $draftid
     * @param string $filename
     * @return \stored_file|null null if the current user has no such draft file, or did not upload it in this activity
     */
    public static function get_uploaded_file(\cm_info $cm, int $draftid, string $filename): ?\stored_file {
        $file = self::get_draft_file($draftid, $filename);
        return $file && $file->get_source() === self::get_upload_source($cm) ? $file : null;
    }

    /**
     * The source of the draft files that upload() creates, which tells the activity that received them
     *
     * @param \cm_info $cm
     * @return string
     */
    protected static function get_upload_source(\cm_info $cm): string {
        return 'mod_miniapp/' . $cm->id;
    }

    /**
     * Moves a draft file of the current user into a record, such as an attempt
     *
     * The copy writes no file content, so it can run inside a transaction; the deletion of the draft cannot, as it may
     * move the content to the trash: a caller in a transaction keeps the draft and deletes it after the commit.
     *
     * The caller checks that the draft may be used in the activity, see field_types::check_draft().
     *
     * @param \cm_info $cm
     * @param int $itemid the id of the record
     * @param int $draftid
     * @param string $filename name of the draft file
     * @param string $filearea one of constants::APP_FILEAREAS
     * @param bool $deletedraft whether to delete the draft file
     * @return \stored_file the file of the record, owned by the current user, renamed if the record has a file with
     *     this name
     * @throws \moodle_exception filenotfound if the current user has no such draft file
     */
    public static function add_from_draft(
        \cm_info $cm,
        int $itemid,
        int $draftid,
        string $filename,
        string $filearea = constants::SUBMISSION_FILEAREA,
        bool $deletedraft = true
    ): \stored_file {
        global $USER;
        $draft = self::get_draft_file($draftid, $filename);
        if (!$draft) {
            throw new \moodle_exception('filenotfound', 'mod_miniapp', '', $filename);
        }
        $fs = get_file_storage();
        $record = self::get_file_record($cm, $itemid, $filearea) + ['userid' => $USER->id, 'source' => null];
        $record['filename'] = $fs->get_unused_filename(
            $record['contextid'],
            $record['component'],
            $record['filearea'],
            $record['itemid'],
            $record['filepath'],
            $filename
        );
        $file = $fs->create_file_from_storedfile($record, $draft);
        if ($deletedraft) {
            $draft->delete();
        }
        return $file;
    }

    /**
     * Copies files from one attempt to another, for example when a new attempt builds on the last one
     *
     * @param \cm_info $cm
     * @param int $fromattemptid
     * @param int $toattemptid
     * @param string[] $filenames the files to copy; those that the attempt does not have are skipped
     */
    public static function copy(\cm_info $cm, int $fromattemptid, int $toattemptid, array $filenames): void {
        $files = self::get_files($cm, $fromattemptid);
        $record = self::get_file_record($cm, $toattemptid);
        foreach (array_unique($filenames) as $filename) {
            if (isset($files[$filename])) {
                get_file_storage()->create_file_from_storedfile($record, $files[$filename]);
            }
        }
    }

    /**
     * Deletes the files of an attempt that are not listed
     *
     * @param \cm_info $cm
     * @param int $attemptid
     * @param string[] $filenames the files to keep
     */
    public static function delete_unlisted(\cm_info $cm, int $attemptid, array $filenames): void {
        foreach (self::get_files($cm, $attemptid) as $filename => $file) {
            if (!in_array((string)$filename, $filenames, true)) {
                $file->delete();
            }
        }
    }

    /**
     * A file as the app receives it
     *
     * @param \cm_info $cm
     * @param \stored_file $file a file in one of constants::APP_FILEAREAS, or a draft file of the current user
     * @param bool $forall for any user: the URL has the placeholder in place of file.php and a key, which the page
     *     fills in, see files::store_urls()
     * @return array with draftid (a draft file only), filename, filesize, mimetype and url
     */
    public static function export(\cm_info $cm, \stored_file $file, bool $forall = false): array {
        $isdraft = $file->get_component() === 'user';
        $key = $forall ? 'key' : self::get_key($cm);
        $area = $isdraft ? 'draft' : $file->get_filearea();
        $path = '/' . $cm->id . '/' . $key . '/' . $area . '/' . $file->get_itemid() . '/' . $file->get_filename();
        $url = \moodle_url::make_file_url('/mod/miniapp/file.php', $path)->out(false);
        return ($isdraft ? ['draftid' => (int)$file->get_itemid()] : []) + [
            'filename' => $file->get_filename(),
            'filesize' => (int)$file->get_filesize(),
            'mimetype' => (string)$file->get_mimetype(),
            'url' => $forall ? files::store_urls($url, $cm) : $url,
        ];
    }

    /**
     * The key of the current user in the URLs of file.php: of the files of the activity and of the app
     *
     * The key is valid until the end of the next day (UTC), so a page that stays open overnight keeps its files, and
     * the user gets the same key all day. Creating a key deletes the expired ones. The key is read once in a request.
     *
     * @param \cm_info $cm
     * @return string
     */
    public static function get_key(\cm_info $cm): string {
        global $DB, $USER;
        $validuntil = (intdiv(time(), DAYSECS) + 2) * DAYSECS;
        $cache = \cache::make_from_params(\cache_store::MODE_REQUEST, 'mod_miniapp', 'appfileskeys');
        $cachekey = $USER->id . '_' . $cm->id . '_' . $validuntil;
        if ($key = $cache->get($cachekey)) {
            return $key;
        }
        $params = ['script' => constants::FILES_KEY_SCRIPT, 'userid' => $USER->id, 'instance' => $cm->id,
            'iprestriction' => null, 'validuntil' => $validuntil];
        if (!$key = $DB->get_field('user_private_key', 'value', $params)) {
            $DB->delete_records_select(
                'user_private_key',
                'script = :script AND validuntil < :now',
                ['script' => constants::FILES_KEY_SCRIPT, 'now' => time()]
            );
            $key = create_user_key(constants::FILES_KEY_SCRIPT, $USER->id, $cm->id, null, $validuntil);
        }
        $cache->set($cachekey, $key);
        return $key;
    }

    /**
     * The profile picture of a user that file.php serves, under the rules of the site for the current user
     *
     * As pluginfile.php, it takes a picture of 100 pixels for one of 512 that the user does not have.
     *
     * @param int $userid
     * @param string $size one of self::USER_PICTURE_SIZES
     * @return \stored_file|null null for an unknown size, a user without a picture, or a picture that the current
     *     user cannot view: file.php then serves the default picture of the theme
     */
    public static function get_user_picture(int $userid, string $size): ?\stored_file {
        if (!in_array($size, self::USER_PICTURE_SIZES, true) || !\core\output\user_picture::allow_view($userid)) {
            return null;
        }
        $context = \context_user::instance($userid, IGNORE_MISSING);
        if (!$context) {
            return null;
        }
        $fs = get_file_storage();
        foreach ($size === 'f3' ? ['f3', 'f1'] : [$size] as $name) {
            foreach (['png', 'jpg'] as $extension) {
                if ($file = $fs->get_file($context->id, 'user', 'icon', 0, '/', $name . '.' . $extension)) {
                    return $file;
                }
            }
        }
        return null;
    }

    /**
     * The file of the app or the draft file that file.php serves, if the current user can open it
     *
     * @param \cm_info $cm
     * @param string $path "AREA/ITEMID/FILENAME" for a file in one of constants::APP_FILEAREAS, where the item is a
     *     record of this activity that the backend lets the user open, or "draft/DRAFTID/FILENAME" for a file that the
     *     current user uploaded in this activity
     * @return \stored_file|null
     */
    public static function get_served_file(\cm_info $cm, string $path): ?\stored_file {
        global $DB;
        $parts = explode('/', trim($path, '/'), 3);
        if (count($parts) !== 3 || !ctype_digit($parts[1])) {
            return null;
        }
        [$area, $itemid, $filename] = $parts;
        if ($area === 'draft') {
            return self::get_uploaded_file($cm, (int)$itemid, $filename);
        }
        $table = constants::APP_FILEAREAS[$area] ?? null;
        if (!$table || !$DB->record_exists($table, ['id' => $itemid, 'miniappid' => $cm->instance])) {
            return null;
        }
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST);
        if (!backend::create($miniapp)->can_view_app_file($cm, $area, (int)$itemid, $filename)) {
            return null;
        }
        $file = get_file_storage()->get_file($cm->context->id, 'mod_miniapp', $area, (int)$itemid, '/', $filename);
        return $file ?: null;
    }

    /**
     * The largest file that the current user can upload in a view: the limit of the backend, the course and the site
     *
     * @param \cm_info $cm
     * @param string $view constants::VIEW_STUDENT or constants::VIEW_TEACHER
     * @param backend|null $backend the backend of the activity, if the caller has it
     * @return int the size in bytes
     * @throws \moodle_exception with the message to show when the user cannot upload: a guest, or a view without files
     */
    public static function get_upload_limit(\cm_info $cm, string $view, ?backend $backend = null): int {
        global $CFG, $DB;
        if (!isloggedin() || isguestuser()) {
            throw new \moodle_exception('uploadguest', 'mod_miniapp');
        }
        $backend = $backend ?? backend::create($DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST));
        $limit = $backend->get_upload_limit($cm, $view);
        if ($limit <= 0) {
            throw new \moodle_exception('uploadnotaccepted', 'mod_miniapp');
        }
        return (int)get_max_upload_file_size($CFG->maxbytes, $cm->get_course()->maxbytes, $limit);
    }

    /**
     * Stores an uploaded file in a new draft area of the current user
     *
     * The caller checks the capabilities and the session key; this checks that the backend accepts files in the view
     * and the size, and lets the antivirus scan the file. The backend checks the type when the app sends the file in a
     * call.
     *
     * @param \cm_info $cm
     * @param string $view constants::VIEW_STUDENT or constants::VIEW_TEACHER
     * @param string $path path of the uploaded file on the server
     * @param string $filename name of the file as the user's browser sent it
     * @return array the file, as export() returns it
     * @throws \moodle_exception uploadguest, uploadnotaccepted, dndmaxbytes or uploadlimitreached, or the error of the
     *     antivirus, which deletes a file with a virus
     */
    public static function upload(\cm_info $cm, string $view, string $path, string $filename): array {
        global $USER;
        $limit = self::get_upload_limit($cm, $view);
        if (filesize($path) > $limit) {
            throw new \moodle_exception('dndmaxbytes', 'error', '', ['size' => display_size($limit)]);
        }
        \core\antivirus\manager::scan_file($path, $filename, true);
        if (file_is_draft_areas_limit_reached($USER->id)) {
            throw new \moodle_exception('uploadlimitreached', 'mod_miniapp');
        }
        $filename = clean_param($filename, PARAM_FILE);
        if ($filename === '' || $filename === '.') {
            $filename = 'file';
        }
        $file = get_file_storage()->create_file_from_pathname([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => file_get_unused_draft_itemid(),
            'filepath' => '/',
            'filename' => $filename,
            'userid' => $USER->id,
            'source' => self::get_upload_source($cm),
        ], $path);
        return self::export($cm, $file);
    }

    /**
     * Deletes all files of the app in an activity
     *
     * @param \context_module $context
     */
    public static function delete_all(\context_module $context): void {
        foreach (array_keys(constants::APP_FILEAREAS) as $area) {
            get_file_storage()->delete_area_files($context->id, 'mod_miniapp', $area);
        }
    }

    /**
     * Deletes the files of attempts
     *
     * @param \context_module $context
     * @param int[] $attemptids
     */
    public static function delete_for_attempts(\context_module $context, array $attemptids): void {
        self::delete_for_records($context, constants::SUBMISSION_FILEAREA, $attemptids);
    }

    /**
     * Deletes the files of records, such as attempts or items
     *
     * @param \context_module $context
     * @param string $filearea one of constants::APP_FILEAREAS
     * @param int[] $itemids the ids of the records
     */
    public static function delete_for_records(\context_module $context, string $filearea, array $itemids): void {
        global $DB;
        if (!$itemids) {
            return;
        }
        [$sql, $params] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED);
        get_file_storage()->delete_area_files_select($context->id, 'mod_miniapp', $filearea, $sql, $params);
    }

    /**
     * The file record of a new file in a record, without the filename
     *
     * @param \cm_info $cm
     * @param int $itemid the id of the record
     * @param string $filearea one of constants::APP_FILEAREAS
     * @return array
     */
    protected static function get_file_record(\cm_info $cm, int $itemid, string $filearea = constants::SUBMISSION_FILEAREA): array {
        return [
            'contextid' => $cm->context->id,
            'component' => 'mod_miniapp',
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
        ];
    }
}
