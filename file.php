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
 * URL: /mod/miniapp/file.php/CMID/KEY/path/to/file.ext, where KEY is a user key valid for this activity only.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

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
require_user_key_login(constants::USER_KEY_SCRIPT, (int)$cmid, clean_param($key, PARAM_ALPHANUM));

[$course, $cm] = get_course_and_cm_from_cmid((int)$cmid, 'miniapp');
require_login($course, false, $cm, false, true);
$context = context_module::instance($cm->id);
require_capability('mod/miniapp:view', $context);

if (!$file = files::get_file($context, $path)) {
    send_file_not_found();
}

// An HTML or SVG file opened directly must not run scripts on the Moodle origin.
header('Content-Security-Policy: sandbox');
header('X-Content-Type-Options: nosniff');
send_stored_file($file);
