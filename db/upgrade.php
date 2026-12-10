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
 * Upgrade steps for Mini app
 *
 * Documentation: {@link https://moodledev.io/docs/guides/upgrade}
 *
 * @package    mod_miniapp
 * @category   upgrade
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Execute the plugin upgrade steps from the given old version.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_miniapp_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026120800) {
        // Define the fields of teacher grading to be added to miniapp_attempt.
        $table = new xmldb_table('miniapp_attempt');
        $fields = [
            new xmldb_field('needsgrading', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'timefinished'),
            new xmldb_field('feedback', XMLDB_TYPE_TEXT, null, null, null, null, null, 'needsgrading'),
            new xmldb_field('graderid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'feedback'),
            new xmldb_field('timegraded', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'graderid'),
        ];

        // Conditionally launch add fields.
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
                if ($field->getName() === 'graderid') {
                    // Launch add key graderid.
                    $key = new xmldb_key('graderid', XMLDB_KEY_FOREIGN, ['graderid'], 'user', ['id']);
                    $dbman->add_key($table, $key);
                }
            }
        }

        // Miniapp savepoint reached.
        upgrade_mod_savepoint(true, 2026120800, 'miniapp');
    }

    if ($oldversion < 2026120801) {
        // Rename the table of the attempts to miniapp_submission.
        $table = new xmldb_table('miniapp_attempt');
        if ($dbman->table_exists($table)) {
            $dbman->rename_table($table, 'miniapp_submission');
        }

        // Move their files into the file area submission.
        $files = $DB->get_recordset(
            'files',
            ['component' => 'mod_miniapp', 'filearea' => 'attempt'],
            '',
            'id, contextid, itemid, filepath, filename'
        );
        foreach ($files as $file) {
            $DB->update_record('files', [
                'id' => $file->id,
                'filearea' => 'submission',
                'pathnamehash' => file_storage::get_pathname_hash(
                    $file->contextid,
                    'mod_miniapp',
                    'submission',
                    $file->itemid,
                    $file->filepath,
                    $file->filename
                ),
            ]);
        }
        $files->close();

        // Miniapp savepoint reached.
        upgrade_mod_savepoint(true, 2026120801, 'miniapp');
    }

    if ($oldversion < 2026120802) {
        // Define table miniapp_grade to be created.
        $table = new xmldb_table('miniapp_grade');

        // Adding fields to table miniapp_grade.
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('miniappid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('grade', XMLDB_TYPE_NUMBER, '10, 7', null, XMLDB_NOTNULL, null, null);
        $table->add_field('feedback', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('graderid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timegraded', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        // Adding keys to table miniapp_grade.
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('miniappid', XMLDB_KEY_FOREIGN, ['miniappid'], 'miniapp', ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('graderid', XMLDB_KEY_FOREIGN, ['graderid'], 'user', ['id']);

        // Adding indexes to table miniapp_grade.
        $table->add_index('miniappid-userid', XMLDB_INDEX_UNIQUE, ['miniappid', 'userid']);

        // Conditionally launch create table for miniapp_grade.
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Miniapp savepoint reached.
        upgrade_mod_savepoint(true, 2026120802, 'miniapp');
    }

    if ($oldversion < 2026120803) {
        $table = new xmldb_table('miniapp_grade');

        // Changing nullability of field grade on table miniapp_grade to null.
        $field = new xmldb_field('grade', XMLDB_TYPE_NUMBER, '10, 7', null, null, null, null, 'userid');
        $dbman->change_field_notnull($table, $field);

        // Define fields released, graderdata, studentdata and timemodified to be added to miniapp_grade.
        $fields = [
            new xmldb_field('released', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'feedback'),
            new xmldb_field('graderdata', XMLDB_TYPE_TEXT, null, null, null, null, null, 'released'),
            new xmldb_field('studentdata', XMLDB_TYPE_TEXT, null, null, null, null, null, 'graderdata'),
            new xmldb_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timegraded'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // The grades saved so far went to the gradebook at once.
        $DB->execute('UPDATE {miniapp_grade} SET released = 1, timemodified = timegraded');

        // Miniapp savepoint reached.
        upgrade_mod_savepoint(true, 2026120803, 'miniapp');
    }

    if ($oldversion < 2026120900) {
        // Define table miniapp_board to be created.
        $table = new xmldb_table('miniapp_board');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('miniappid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('seq', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('locked', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('cleared', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('purgedseq', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('miniappid', XMLDB_KEY_FOREIGN, ['miniappid'], 'miniapp', ['id']);
        $table->add_key('groupid', XMLDB_KEY_FOREIGN, ['groupid'], 'groups', ['id']);
        $table->add_index('miniappid-groupid', XMLDB_INDEX_UNIQUE, ['miniappid', 'groupid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Define table miniapp_item to be created.
        $table = new xmldb_table('miniapp_item');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('miniappid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('boardid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('collection', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('itemkey', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('data', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('creatorid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('authorid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('seq', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('state', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('stateuserid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timestate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('loghiddenseq', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('miniappid', XMLDB_KEY_FOREIGN, ['miniappid'], 'miniapp', ['id']);
        $table->add_key('boardid', XMLDB_KEY_FOREIGN, ['boardid'], 'miniapp_board', ['id']);
        $table->add_key('creatorid', XMLDB_KEY_FOREIGN, ['creatorid'], 'user', ['id']);
        $table->add_key('authorid', XMLDB_KEY_FOREIGN, ['authorid'], 'user', ['id']);
        $table->add_key('stateuserid', XMLDB_KEY_FOREIGN, ['stateuserid'], 'user', ['id']);
        $table->add_index('boardid-collection-itemkey', XMLDB_INDEX_UNIQUE, ['boardid', 'collection', 'itemkey']);
        $table->add_index('boardid-seq', XMLDB_INDEX_NOTUNIQUE, ['boardid', 'seq']);
        $table->add_index('boardid-collection-authorid', XMLDB_INDEX_NOTUNIQUE, ['boardid', 'collection', 'authorid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Define table miniapp_itemlog to be created.
        $table = new xmldb_table('miniapp_itemlog');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('miniappid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('boardid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('collection', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('itemid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('seq', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('action', XMLDB_TYPE_CHAR, '10', null, null, null, null);
        $table->add_field('data', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('miniappid', XMLDB_KEY_FOREIGN, ['miniappid'], 'miniapp', ['id']);
        $table->add_key('boardid', XMLDB_KEY_FOREIGN, ['boardid'], 'miniapp_board', ['id']);
        $table->add_key('itemid', XMLDB_KEY_FOREIGN, ['itemid'], 'miniapp_item', ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('miniappid-userid', XMLDB_INDEX_NOTUNIQUE, ['miniappid', 'userid']);
        $table->add_index('boardid-collection', XMLDB_INDEX_NOTUNIQUE, ['boardid', 'collection']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Miniapp savepoint reached.
        upgrade_mod_savepoint(true, 2026120900, 'miniapp');
    }

    if ($oldversion < 2026120902) {
        // Delete the keys of file.php that do not expire.
        $DB->delete_records('user_private_key', ['script' => 'mod_miniapp']);

        // Miniapp savepoint reached.
        upgrade_mod_savepoint(true, 2026120902, 'miniapp');
    }

    if ($oldversion < 2026121000) {
        // Define fields timeopen, timeclose and channelversion to be added to miniapp.
        $table = new xmldb_table('miniapp');
        $fields = [
            new xmldb_field('timeopen', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'completionsubmit'),
            new xmldb_field('timeclose', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timeopen'),
            new xmldb_field('channelversion', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timeclose'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Define fields channelversion and timeopened to be added to miniapp_board.
        $table = new xmldb_table('miniapp_board');
        $fields = [
            new xmldb_field('channelversion', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'purgedseq'),
            new xmldb_field('timeopened', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'channelversion'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // The first change of an existing board is not known: its last change is the closest time.
        $DB->execute('UPDATE {miniapp_board} SET timeopened = timemodified WHERE timeopened = 0');

        // Miniapp savepoint reached.
        upgrade_mod_savepoint(true, 2026121000, 'miniapp');
    }

    return true;
}
