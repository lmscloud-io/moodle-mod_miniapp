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
 * English language pack for Mini app
 *
 * @package    mod_miniapp
 * @category   string
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['backend'] = 'Backend';
$string['backend_help'] = 'Processes the data that the mini app sends to the server: stores the responses, calculates grades and completion. With "None" the mini app only displays the content.';
$string['backendconfig'] = 'Backend configuration';
$string['backendconfig_help'] = 'Configuration of the backend in JSON format. It is usually created together with the content. Students cannot see it.';
$string['completiondetail:submit'] = 'Make a submission';
$string['completionsubmit'] = 'Make a submission';
$string['content'] = 'Student view (HTML)';
$string['content_help'] = 'The page that students see. It is displayed in a sandboxed frame and can use any JavaScript and CSS.';
$string['height'] = 'Height';
$string['height_help'] = 'Height of the frame in px or vh (percent of the browser window height), for example 600px or 80vh.';
$string['invalidbackendconfig'] = 'The configuration is not valid JSON: {$a}';
$string['invalidheight'] = 'Enter a height such as 600px or 80vh.';
$string['invalidwidth'] = 'Enter a width such as 100%, 800px or 90vw.';
$string['miniapp:addinstance'] = 'Add a new Mini app';
$string['miniapp:view'] = 'View Mini app';
$string['miniapp:viewsubmissions'] = 'View Mini app submissions';
$string['modulename'] = 'Mini app';
$string['modulenameplural'] = 'Mini apps';
$string['nobackend'] = 'None';
$string['nocontent'] = 'This mini app has no content yet.';
$string['pluginadministration'] = 'Mini app administration';
$string['pluginname'] = 'Mini app';
$string['privacy:metadata'] = 'The Mini app plugin doesn\'t store any personal data.';
$string['studentview'] = 'Student view';
$string['subplugintype_miniappbackend'] = 'Mini app backend';
$string['subplugintype_miniappbackend_plural'] = 'Mini app backends';
$string['teachercontent'] = 'Teacher view (HTML)';
$string['teachercontent_help'] = 'The page that teachers see, usually to review the results. It is displayed in a sandboxed frame and can use any JavaScript and CSS. Leave empty to display the student view to everybody.';
$string['teacherview'] = 'Teacher view';
$string['viewmode'] = 'View';
$string['width'] = 'Width';
$string['width_help'] = 'Width of the frame in px, % or vw (percent of the browser window width), for example 100% or 800px.';
