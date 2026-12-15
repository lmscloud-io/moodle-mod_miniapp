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

/**
 * Receives a file that a mini app uploads, through the page (amd/src/bridge.js), into a new draft area of the user
 *
 * The parameters are in the URL, so that they arrive even when the file is larger than post_max_size. The response
 * is the file as \mod_miniapp\app_files::export() returns it, or an object with the error.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_miniapp\app_files;
use mod_miniapp\constants;

define('AJAX_SCRIPT', true);

require('../../config.php');

$cmid = required_param('cmid', PARAM_INT);
$view = required_param('view', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'miniapp');
require_login($course, false, $cm, false, true);
require_sesskey();
$context = context_module::instance($cm->id);
require_capability('mod/miniapp:view', $context);
if ($view === constants::VIEW_TEACHER) {
    require_capability('mod/miniapp:viewsubmissions', $context);
} else if ($view !== constants::VIEW_STUDENT) {
    throw \mod_miniapp\api_exception::invalid_value('view');
}

echo $OUTPUT->header();
try {
    \mod_miniapp\backend::check_enabled($DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST));
    $upload = $_FILES['file'] ?? null;
    $toolarge = new moodle_exception(
        'dndmaxbytes',
        'error',
        '',
        ['size' => display_size(get_max_upload_file_size($CFG->maxbytes, $course->maxbytes))]
    );
    if (!is_array($upload) || !is_int($upload['error'] ?? null)) {
        // PHP drops the whole request body when it is larger than post_max_size.
        $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        throw ($length > get_real_size(ini_get('post_max_size')) ? $toolarge
            : new moodle_exception('uploadfailed', 'mod_miniapp'));
    }
    if ($upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE) {
        throw $toolarge;
    }
    if ($upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
        throw new moodle_exception('uploadfailed', 'mod_miniapp');
    }
    $result = app_files::upload($cm, $view, $upload['tmp_name'], (string)$upload['name']);
} catch (moodle_exception $e) {
    $result = ['error' => $e->getMessage(), 'code' => \mod_miniapp\error_codes::get($e)];
}
echo json_encode($result);
