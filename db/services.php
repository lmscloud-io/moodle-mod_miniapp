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
 * External functions and service declaration for Mini app
 *
 * Documentation: {@link https://moodledev.io/docs/apis/subsystems/external/description}
 *
 * @package    mod_miniapp
 * @category   webservice
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [

    // Functions for any client, including the AI agent (tool_aiagent) and MCP servers. The 'tool_aiagent' key is
    // read only by tool_aiagent: AIAGENT_WS_GUIDE.md in that plugin documents it.
    'mod_miniapp_create_modules' => [
        'classname' => mod_miniapp\external\create_modules::class,
        'description' => 'Create (add, build, generate) one or more Mini app activities in a course: interactive ' .
            'HTML pages such as games, quizzes, polls or feedback forms, with an optional backend for grades.',
        'type' => 'write',
        'capabilities' => 'mod/miniapp:addinstance',
        'tool_aiagent' => ['relevancescore' => 8, 'tags' => ['teacher', 'create', 'content', 'grading']],
    ],

    'mod_miniapp_pre_update' => [
        'classname' => mod_miniapp\external\pre_update::class,
        'description' => 'Read (get) the settings and HTML of a Mini app activity as they are stored, before changing ' .
            'them with mod_miniapp_update_module.',
        'type' => 'read',
        'capabilities' => 'moodle/course:manageactivities',
        'tool_aiagent' => ['relevancescore' => 7, 'tags' => ['teacher', 'content']],
    ],

    'mod_miniapp_update_module' => [
        'classname' => mod_miniapp\external\update_module::class,
        'description' => 'Edit (update, rewrite, fix, rename, hide, configure) a Mini app activity: its HTML, ' .
            'backend, size, grade and other settings. Call mod_miniapp_pre_update first.',
        'type' => 'write',
        'capabilities' => 'moodle/course:manageactivities',
        'tool_aiagent' => ['relevancescore' => 8, 'tags' => ['teacher', 'update', 'content', 'grading']],
    ],

    'mod_miniapp_edit_content' => [
        'classname' => mod_miniapp\external\edit_content::class,
        'description' => 'Edit (change, fix, restyle) part of the HTML of a Mini app activity by replacing exact ' .
            'pieces of text, without sending the whole document. Use it for small changes.',
        'type' => 'write',
        'capabilities' => 'moodle/course:manageactivities',
        'tool_aiagent' => ['relevancescore' => 8, 'tags' => ['teacher', 'update', 'content']],
    ],

    'mod_miniapp_import_submissions' => [
        'classname' => mod_miniapp\external\import_submissions::class,
        'description' => 'Import (add, upload, transfer) the work and the grades of students into a Mini app activity, ' .
            'for example answers collected on paper or in another tool: new attempts or new items on boards, and ' .
            'overall grades. Read the import format in the instructions of the backend from mod_miniapp_get_backends.',
        'type' => 'write',
        'capabilities' => 'mod/miniapp:importsubmissions',
        'tool_aiagent' => [
            'relevancescore' => 6,
            'tags' => ['teacher', 'create', 'update', 'send', 'participation', 'grading'],
        ],
    ],

    // Called by the page that displays the mini app, with the calls that the app in its frame makes.
    'mod_miniapp_call_backend' => [
        'classname' => mod_miniapp\external\call_backend::class,
        'description' => 'Pass the calls that a Mini app makes in its frame to the backend of the activity.',
        'type' => 'write',
        'capabilities' => 'mod/miniapp:view',
        'ajax' => true,
    ],

    'mod_miniapp_get_backends' => [
        'classname' => mod_miniapp\external\get_backends::class,
        'description' => 'List (get) the backends that Mini app activities can use on this site, with instructions ' .
            'for writing apps that send data to them.',
        'type' => 'read',
        'capabilities' => 'mod/miniapp:addinstance, moodle/course:manageactivities',
        'tool_aiagent' => ['relevancescore' => 6, 'tags' => ['teacher', 'content', 'grading']],
    ],
];
