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

$string['activityclosed'] = 'The activity is closed, so the board cannot be unlocked.';
$string['boardlocked'] = 'The board is locked: it takes no changes.';
$string['cancelled'] = 'Cancelled by the user.';
$string['collectionduplicateid'] = 'another collection has the same id.';
$string['collectionfield'] = 'field "{$a->field}": {$a->error}';
$string['collectionfields'] = '"fields" must be a JSON object with the definition of each field.';
$string['collectionid'] = 'every collection needs an "id" of 1 to {$a} letters, digits, underscores and hyphens.';
$string['collectionkey'] = '"key" must be a non-empty list of different fields of the type "text", "int" or "choice".';
$string['collectionlog'] = '"log" must be a JSON object with "store" and, optionally, "visible".';
$string['collectionlogstore'] = '"log.store" must be a non-empty list of different fields that are not files, and "key", "action" and "time".';
$string['collectionlogvisible'] = '"log.visible" must be a list of different entries of "log.store", and "author".';
$string['collectionmaxitems'] = '"maxitems" must be a whole number from 1 to {$a}.';
$string['collectionnotobject'] = 'every collection must be a JSON object.';
$string['collectionpreload'] = '"preload" must be a whole number from 0 to "maxitems".';
$string['collectionpreloadfields'] = '"preloadfields" must be a list of different entries of "visible".';
$string['collectionratelimit'] = '"ratelimit" must be a JSON object with "count", a whole number from 1 to {$a->count}, and "seconds", a whole number from 1 to {$a->seconds}.';
$string['collectionrule'] = '"{$a}" must be "own", "any" or "none".';
$string['collectionunknownkey'] = 'unknown key "{$a->key}". The allowed keys are: {$a->allowed}.';
$string['collectionvisible'] = '"visible" is required: a list of different fields, with "author", "creator", "mine", "timecreated" and "timemodified" where the app uses them.';
$string['collectionwrite'] = '"write" must be a non-empty list of different entries: "participants", "contributors".';
$string['configautolock'] = '"autolock" must be a number of seconds from 0 to {$a}.';
$string['configautolockpush'] = 'With "live": "push", "autolock" must be a number of seconds from 1 to {$a}: a push reaches a user who lost access until the board locks.';
$string['configcollection'] = 'Collection {$a->collection}: {$a->error}';
$string['configcollections'] = '"collections" must be a list of collections.';
$string['configinitialdata'] = 'The initial data could have {$a->size} characters, more than {$a->max}: lower "preload" or the "limit" of the preloaded text fields, or leave fields out with "preloadfields".';
$string['configitems'] = 'The collection "{$a}" has items, so it keeps its fields, their types and its "key". Clear it on every board first.';
$string['configlive'] = '"live" must be one of "{$a}".';
$string['confignotobject'] = 'The configuration must be a JSON object.';
$string['configunknownkey'] = 'Unknown key "{$a->key}" in the configuration. The allowed keys are: {$a->allowed}.';
$string['configuserquota'] = '"userquota" must be a whole number of bytes from 1 to {$a}.';
$string['confirmclear'] = 'Delete these items from the board for everyone? This cannot be undone.';
$string['confirmclearbutton'] = 'Delete all';
$string['confirmcleartitle'] = 'Delete the items';
$string['confirmhideauthor'] = 'Hide the items of this author? Students no longer see them; you can show each again.';
$string['confirmhideauthorbutton'] = 'Hide all';
$string['confirmhideauthortitle'] = 'Hide the items of an author';
$string['fieldid'] = 'the id of a field must be letters, digits, underscores and hyphens, and not "author", "creator", "mine", "timecreated", "timemodified", "key", "action" or "time".';
$string['fieldlimit'] = '"limit" must be a whole number from 1 to {$a}.';
$string['fieldminmax'] = '"min" must not be greater than "max".';
$string['fieldnotobject'] = 'the definition must be a JSON object.';
$string['fieldoptions'] = '"options" must be a non-empty list of different strings.';
$string['fieldtype'] = '"type" must be "text", "html", "rawtext", "int", "number", "bool", "choice" or "file".';
$string['fieldunknownkey'] = 'unknown key "{$a->key}". The allowed keys for this type are: {$a->allowed}.';
$string['fieldvalue'] = 'Field "{$a->field}": {$a->error}';
$string['importboard'] = 'Give one of the user\'s groups when the activity has groups, and no group when it has none.';
$string['importitemexists'] = 'The collection "{$a}" already has an item with this key on the board: the import does not change items.';
$string['importnowrite'] = 'The user cannot write in the collection "{$a}".';
$string['invalidcall'] = 'The data of the call "{$a}" is not valid.';
$string['invalidimportdata'] = 'The data must be an object such as {"collection": "posts", "values": {"text": "Hello"}}.';
$string['itemchanged'] = 'Someone else changed this item meanwhile: read it again before you change it.';
$string['itemnotfound'] = 'The item was not found: it may have been deleted.';
$string['keychange'] = 'The values of the key fields of an item cannot change.';
$string['keyrequired'] = 'Field "{$a}" is a key field and needs a value.';
$string['maxitems'] = 'The collection "{$a->collection}" already has {$a->max} items on this board, its maximum.';
$string['mustbeinteger'] = '"{$a}" must be a whole number.';
$string['mustbenumber'] = '"{$a}" must be a number.';
$string['noauthorfilter'] = 'Authors are not visible in this collection: you can only read your own items by author.';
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
$string['nologauthorfilter'] = 'Authors are not visible in the log of this collection: you can only read your own changes by author.';
$string['nologtimefilter'] = 'Times are not visible in the log of this collection: you cannot filter it by time.';
$string['nowrite'] = 'You cannot write in the collection "{$a}".';
$string['pluginname'] = 'Collaboration';
$string['privacy:metadata'] = 'The Collaboration backend doesn\'t store any personal data: the boards, their items and their log are stored by Mini app.';
$string['quotaexceeded'] = 'Your files in this activity would take more than {$a}: delete some of your files first.';
$string['ratelimited'] = 'Too many changes in a short time: try again in {$a} seconds.';
$string['ratelimitedone'] = 'Too many changes in a short time: try again in a second.';
$string['realtimedisabled'] = 'Boards update only after a refresh, because the plugin Real time events (tool_realtime) has no backend that is selected and set up.';
$string['realtimemissing'] = 'Boards update only after a refresh, because they need the plugin Real time events (tool_realtime), version {$a} or later.';
$string['syncstopped'] = 'This board no longer updates by itself. Reload the page.';
$string['unknowncollection'] = 'Unknown collection "{$a}".';
$string['unknownfield'] = 'Unknown field "{$a}".';
$string['valuebool'] = 'expected true or false';
$string['valuechoice'] = 'expected one of: {$a}';
$string['valuefiles'] = 'expected a list of files';
$string['valueint'] = 'expected a whole number';
$string['valuenumber'] = 'expected a number';
