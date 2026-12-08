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
 * Serves the files of a mini app to its content, which runs in a sandboxed frame without the Moodle session
 *
 * URLs, where KEY is a user key valid for this activity only:
 * - /mod/miniapp/file.php/CMID/KEY/files/path/to/file.ext for a file of the activity, with the key from
 *   files::rewrite_urls();
 * - /mod/miniapp/file.php/CMID/KEY/AREA/ITEMID/FILENAME for a file of the app, in one of constants::APP_FILEAREAS,
 *   for example submission/SUBMISSIONID/FILENAME, and /mod/miniapp/file.php/CMID/KEY/draft/DRAFTID/FILENAME for a file that
 *   the user uploaded and that is not saved yet, with the key from app_files::get_key(), which expires. Of these,
 *   images, audio and video are sent inline, other files as attachments.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_miniapp\app_files;
use mod_miniapp\constants;
use mod_miniapp\files;

// Disable the use of sessions/cookies - we recreate $USER for every call.
define('NO_MOODLE_COOKIES', true);

// Disable debugging for this script, it is typically used to display images.
define('NO_DEBUG_DISPLAY', true);

require('../../config.php');
require_once($CFG->libdir . '/filelib.php');

// Allow CORS requests: the frame has an opaque origin.
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: range');
header('Access-Control-Expose-Headers: Content-Range');

$args = explode('/', ltrim((string)get_file_argument(), '/'), 3);
if (count($args) < 3) {
    send_file_not_found();
}
[$cmid, $key, $path] = $args;
$prefix = constants::FILEAREA . '/';
$appfile = !str_starts_with($path, $prefix);
$script = $appfile ? constants::APP_FILES_KEY_SCRIPT : constants::USER_KEY_SCRIPT;
require_user_key_login($script, (int)$cmid, clean_param($key, PARAM_ALPHANUM));

[$course, $cm] = get_course_and_cm_from_cmid((int)$cmid, 'miniapp');
require_login($course, false, $cm, false, true);
$context = context_module::instance($cm->id);
require_capability('mod/miniapp:view', $context);

$file = $appfile ? app_files::get_served_file($cm, $path) : files::get_file($context, substr($path, strlen($prefix)));
if (!$file) {
    send_file_not_found();
}

// An HTML or SVG file opened directly must not run scripts on the Moodle origin.
header('Content-Security-Policy: sandbox');
header('X-Content-Type-Options: nosniff');
if ($appfile) {
    $inline = preg_match('~^(image|audio|video)/~', (string)$file->get_mimetype());
    send_stored_file($file, 0, 0, !$inline);
} else {
    send_stored_file($file);
}
