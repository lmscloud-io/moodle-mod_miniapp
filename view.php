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
 * View Mini app instance
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use mod_miniapp\constants;

// Course module id.
$id = optional_param('id', 0, PARAM_INT);

// Activity instance id.
$m = optional_param('m', 0, PARAM_INT);

// Student or teacher view, the default depends on the capabilities.
$view = optional_param('view', '', PARAM_ALPHA);

if ($id) {
    [$course, $cm] = get_course_and_cm_from_cmid($id, 'miniapp');
} else {
    [$course, $cm] = get_course_and_cm_from_instance($m, 'miniapp');
}
$moduleinstance = $DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/miniapp:view', $context);

$canswitch = trim((string)$moduleinstance->teachercontent) !== ''
    && has_capability('mod/miniapp:viewsubmissions', $context);
if (!$canswitch) {
    $view = constants::VIEW_STUDENT;
} else if ($view !== constants::VIEW_STUDENT) {
    $view = constants::VIEW_TEACHER;
}

\mod_miniapp\event\course_module_viewed::create_from_record($moduleinstance, $cm, $course)->trigger();
$completion = new completion_info($course);
$completion->set_module_viewed($cm);

$PAGE->set_url('/mod/miniapp/view.php', ['id' => $cm->id] + ($canswitch ? ['view' => $view] : []));
$PAGE->set_title(format_string($moduleinstance->name));
$PAGE->set_heading(format_string($course->fullname));
// The description and the completion are on one line above the frame, see \mod_miniapp\output\view.
$PAGE->activityheader->set_description('');
$PAGE->activityheader->set_hidecompletion(true);

echo $OUTPUT->header();
echo $OUTPUT->render(new \mod_miniapp\output\view($moduleinstance, $cm, $view, $canswitch));
echo $OUTPUT->footer();
