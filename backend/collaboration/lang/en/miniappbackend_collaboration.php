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
 * English language pack for Collaboration backend
 *
 * @package    miniappbackend_collaboration
 * @category   string
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['boardlocked'] = 'The board is locked: it takes no changes.';
$string['confirmclear'] = 'Delete these items from the board for everyone? This cannot be undone.';
$string['confirmhideauthor'] = 'Hide the items of this author? Students no longer see them; you can show each again.';
$string['itemchanged'] = 'Someone else changed this item meanwhile: read it again before you change it.';
$string['itemnotfound'] = 'The item was not found: it may have been deleted.';
$string['maxitems'] = 'The collection "{$a->collection}" already has {$a->max} items on this board, its maximum.';
$string['noboard'] = 'There is no board on this page: select a group.';
$string['noboardaccess'] = 'You cannot open the board of this group.';
$string['noclear'] = 'You cannot clear the board.';
$string['nodelete'] = 'You cannot delete this item.';
$string['nodeleted'] = 'Only users who can view all submissions can read the deleted and hidden items.';
$string['noedit'] = 'You cannot change this item.';
$string['nohide'] = 'You cannot hide items or show them again.';
$string['nohideauthor'] = 'Authors are not visible in this collection: you cannot hide the items of an author.';
$string['nokey'] = 'The collection "{$a}" has no key.';
$string['nolock'] = 'You cannot lock or unlock the board.';
$string['nolog'] = 'The collection "{$a}" has no log.';
$string['nologaccess'] = 'You cannot read the log of the collection "{$a}".';
$string['nowrite'] = 'You cannot write in the collection "{$a}".';
$string['pluginname'] = 'Collaboration';
$string['privacy:metadata'] = 'The Collaboration backend doesn\'t store any personal data: the boards, their items and their log are stored by Mini app.';
$string['quotaexceeded'] = 'Your files in this activity would take more than {$a}: delete some of your files first.';
$string['ratelimited'] = 'Too many changes in a short time. Try again in a moment.';
$string['realtimeunavailable'] = 'Boards update only after a refresh, because they need the plugin Real time events (tool_realtime), version {$a} or later, with a backend that is selected and set up.';
$string['syncstopped'] = 'This board no longer updates by itself. Reload the page.';
