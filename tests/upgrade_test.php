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
     * The fields of teacher grading are added to the attempts that exist, with their defaults
     */
    public function test_upgrade_adds_grading_fields(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/miniapp/db/upgrade.php');
        $this->resetAfterTest();
        // DDL commits the transaction on MySQL.
        $this->preventResetByRollback();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('miniapp_attempt');
        $dbman->drop_key($table, new \xmldb_key('graderid', XMLDB_KEY_FOREIGN, ['graderid'], 'user', ['id']));
        foreach (['needsgrading', 'feedback', 'graderid', 'timegraded'] as $name) {
            $dbman->drop_field($table, new \xmldb_field($name));
        }
        $id = $DB->insert_record('miniapp_attempt', [
            'miniappid' => 1,
            'userid' => 2,
            'attempt' => 1,
            'status' => constants::ATTEMPT_STATUS_FINISHED,
            'data' => '{"answers":{}}',
            'rawgrade' => 0.5,
            'timecreated' => 1,
            'timemodified' => 2,
            'timefinished' => 2,
        ]);
        // The savepoint refuses a version that is not newer than the installed one.
        set_config('version', 2026120608, 'mod_miniapp');

        $this->assertTrue(xmldb_miniapp_upgrade(2026120608));
        $record = $DB->get_record('miniapp_attempt', ['id' => $id]);
        $this->assertEquals(0, $record->needsgrading);
        $this->assertNull($record->feedback);
        $this->assertEquals(0, $record->graderid);
        $this->assertEquals(0, $record->timegraded);
        $this->assertEquals(0.5, $record->rawgrade);
        $this->assertEquals(2026120800, get_config('mod_miniapp', 'version'));
    }
}
