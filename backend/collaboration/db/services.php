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
 * External functions of the Collaboration backend
 *
 * @package    miniappbackend_collaboration
 * @category   webservice
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    // The page module calls it after each ping of tool_realtime and when the app asks for it. It never writes to the
    // session, so it does not wait for the other requests of the user.
    'miniappbackend_collaboration_sync' => [
        'classname' => miniappbackend_collaboration\external\sync::class,
        'description' => 'The changes of the board of a Mini app activity with the Collaboration backend since a number.',
        'type' => 'read',
        'capabilities' => 'mod/miniapp:view',
        'ajax' => true,
        'readonlysession' => true,
    ],
    // The page module calls it to join the channel of the board. It registers the channel in the session, which must
    // be writable.
    'miniappbackend_collaboration_subscribe' => [
        'classname' => miniappbackend_collaboration\external\subscribe::class,
        'description' => 'Lets the page of a Mini app activity with the Collaboration backend receive the changes of its board.',
        'type' => 'read',
        'capabilities' => 'mod/miniapp:view',
        'ajax' => true,
    ],
];
