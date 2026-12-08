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

    return true;
}
