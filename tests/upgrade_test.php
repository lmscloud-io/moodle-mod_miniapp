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

namespace mod_miniapp;

#[\PHPUnit\Framework\Attributes\CoversFunction('xmldb_miniapp_upgrade')]
/**
 * Tests for the upgrade steps of Mini app
 *
 * @covers     ::xmldb_miniapp_upgrade
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upgrade_test extends \advanced_testcase {
    /**
     * Upgrading adds the fields of teacher grading with their defaults, renames the table of the attempts to
     * miniapp_submission and moves their files into its file area, then adds the table of the grades and the tables of
     * the boards
     */
    public function test_upgrade(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/miniapp/db/upgrade.php');
        $this->resetAfterTest();
        // DDL commits the transaction on MySQL.
        $this->preventResetByRollback();
        $dbman = $DB->get_manager();
        foreach (['miniapp_itemlog', 'miniapp_item', 'miniapp_board', 'miniapp_grade'] as $name) {
            $dbman->drop_table(new \xmldb_table($name));
        }
        $dbman->rename_table(new \xmldb_table('miniapp_submission'), 'miniapp_attempt');
        $table = new \xmldb_table('miniapp_attempt');
        $dbman->drop_key($table, new \xmldb_key('graderid', XMLDB_KEY_FOREIGN, ['graderid'], 'user', ['id']));
        foreach (['needsgrading', 'feedback', 'graderid', 'timegraded'] as $name) {
            $dbman->drop_field($table, new \xmldb_field($name));
        }
        $id = $DB->insert_record('miniapp_attempt', [
            'miniappid' => 1,
            'userid' => 2,
            'attempt' => 1,
            'status' => constants::SUBMISSION_STATUS_FINISHED,
            'data' => '{"answers":{}}',
            'rawgrade' => 0.5,
            'timecreated' => 1,
            'timemodified' => 2,
            'timefinished' => 2,
        ]);
        $fs = get_file_storage();
        $contextid = \context_system::instance()->id;
        $fs->create_file_from_string(['contextid' => $contextid, 'component' => 'mod_miniapp', 'filearea' => 'attempt',
            'itemid' => $id, 'filepath' => '/', 'filename' => 'a.txt'], 'a');
        // The savepoint refuses a version that is not newer than the installed one.
        set_config('version', 2026120608, 'mod_miniapp');

        $this->assertTrue(xmldb_miniapp_upgrade(2026120608));
        $this->assertFalse($dbman->table_exists('miniapp_attempt'));
        $record = $DB->get_record('miniapp_submission', ['id' => $id]);
        $this->assertEquals(0, $record->needsgrading);
        $this->assertNull($record->feedback);
        $this->assertEquals(0, $record->graderid);
        $this->assertEquals(0, $record->timegraded);
        $this->assertEquals(0.5, $record->rawgrade);
        $this->assertFalse($fs->get_file($contextid, 'mod_miniapp', 'attempt', $id, '/', 'a.txt'));
        $this->assertSame('a', $fs->get_file($contextid, 'mod_miniapp', 'submission', $id, '/', 'a.txt')->get_content());
        $this->assertTrue($dbman->table_exists('miniapp_grade'));
        $this->assertTrue($dbman->index_exists(
            new \xmldb_table('miniapp_grade'),
            new \xmldb_index('miniappid-userid', XMLDB_INDEX_UNIQUE, ['miniappid', 'userid'])
        ));
        $this->assertTrue($dbman->table_exists('miniapp_itemlog'));
        $this->assertTrue($dbman->index_exists(
            new \xmldb_table('miniapp_board'),
            new \xmldb_index('miniappid-groupid', XMLDB_INDEX_UNIQUE, ['miniappid', 'groupid'])
        ));
        $this->assertTrue($dbman->index_exists(
            new \xmldb_table('miniapp_item'),
            new \xmldb_index('boardid-collection-itemkey', XMLDB_INDEX_UNIQUE, ['boardid', 'collection', 'itemkey'])
        ));
        $this->assertEquals(2026121000, get_config('mod_miniapp', 'version'));
    }

    /**
     * Upgrading the grades of teachers marks the existing grades as released, as they are in the gradebook, and adds
     * the data of the app and the time of change
     */
    public function test_upgrade_grade_release(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/miniapp/db/upgrade.php');
        $this->resetAfterTest();
        // DDL commits the transaction on MySQL.
        $this->preventResetByRollback();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('miniapp_grade');
        foreach (['released', 'graderdata', 'studentdata', 'timemodified'] as $name) {
            $dbman->drop_field($table, new \xmldb_field($name));
        }
        $dbman->change_field_notnull(
            $table,
            new \xmldb_field('grade', XMLDB_TYPE_NUMBER, '10, 7', null, XMLDB_NOTNULL, null, null, 'userid')
        );
        $id = $DB->insert_record('miniapp_grade', ['miniappid' => 1, 'userid' => 2, 'grade' => 0.5, 'feedback' => 'Good',
            'graderid' => 3, 'timegraded' => 100]);
        // The savepoint refuses a version that is not newer than the installed one.
        set_config('version', 2026120802, 'mod_miniapp');

        $this->assertTrue(xmldb_miniapp_upgrade(2026120802));
        $record = $DB->get_record('miniapp_grade', ['id' => $id]);
        $this->assertEquals(1, $record->released);
        $this->assertEquals(100, $record->timemodified);
        $this->assertNull($record->graderdata);
        $this->assertNull($record->studentdata);
        $this->assertEquals(0.5, $record->grade);
        $this->assertSame('Good', $record->feedback);
        $other = $DB->insert_record('miniapp_grade', ['miniappid' => 1, 'userid' => 3, 'grade' => null]);
        $this->assertNull($DB->get_field('miniapp_grade', 'grade', ['id' => $other]));
        $this->assertEquals(0, $DB->get_field('miniapp_grade', 'released', ['id' => $other]));
        $this->assertEquals(2026121000, get_config('mod_miniapp', 'version'));
    }

    /**
     * Upgrading deletes the keys of file.php that do not expire, and keeps the other keys
     */
    public function test_upgrade_file_keys(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/miniapp/db/upgrade.php');
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        create_user_key('mod_miniapp', $user->id, 1);
        create_user_key('mod_miniapp', $user->id, 2);
        $key = create_user_key(constants::FILES_KEY_SCRIPT, $user->id, 1, null, time() + DAYSECS);
        $other = create_user_key('core_files', $user->id, 1);
        // The savepoint refuses a version that is not newer than the installed one.
        set_config('version', 2026120901, 'mod_miniapp');

        $this->assertTrue(xmldb_miniapp_upgrade(2026120901));
        $this->assertFalse($DB->record_exists('user_private_key', ['script' => 'mod_miniapp']));
        $this->assertEqualsCanonicalizing([$key, $other], $DB->get_fieldset('user_private_key', 'value', []));
        $this->assertEquals(2026121000, get_config('mod_miniapp', 'version'));
    }

    /**
     * Upgrading sets the time of the existing boards, from which autolock counts, to their last change
     */
    public function test_upgrade_board_times(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/miniapp/db/upgrade.php');
        $this->resetAfterTest();
        $old = $DB->insert_record('miniapp_board', ['miniappid' => 1, 'groupid' => 0, 'timemodified' => 500]);
        $new = $DB->insert_record('miniapp_board', ['miniappid' => 1, 'groupid' => 1, 'timemodified' => 500,
            'timeopened' => 300]);
        set_config('version', 2026120902, 'mod_miniapp');

        $this->assertTrue(xmldb_miniapp_upgrade(2026120902));
        $this->assertEquals([$old => 500, $new => 300], $DB->get_records_menu('miniapp_board', [], 'id', 'id, timeopened'));
        $this->assertEquals(2026121000, get_config('mod_miniapp', 'version'));
    }
}
