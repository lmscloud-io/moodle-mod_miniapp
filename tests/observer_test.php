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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\observer::class)]
/**
 * Tests for the observers of Mini app
 *
 * @covers     \mod_miniapp\observer
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class observer_test extends \advanced_testcase {
    /**
     * Deleting a group deletes its boards with their items, log and files, and keeps the boards of the other groups
     */
    public function test_group_deleted(): void {
        global $DB;
        $this->resetAfterTest();
        // The observer is external: it runs only outside transactions, so the test must not run in one.
        $this->preventResetByRollback();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $itemids = [];
        foreach ([$group1->id, $group2->id] as $groupid) {
            $itemids[$groupid] = boards::change($cm, $groupid, function (board_change $change) use ($cm) {
                $item = $change->save_item('notes', 'k1', ['text' => 'a'], 5);
                $change->add_log($item->id, 'notes', 5, 'create', 100, null);
                get_file_storage()->create_file_from_string(['contextid' => $cm->context->id, 'component' => 'mod_miniapp',
                    'filearea' => constants::ITEM_FILEAREA, 'itemid' => $item->id, 'filepath' => '/', 'filename' => 'a.txt'], 'a');
                return $item->id;
            });
        }

        groups_delete_group($group1->id);
        $this->assertEquals([$group2->id], $DB->get_fieldset_select('miniapp_board', 'groupid', ''));
        $this->assertEquals([$itemids[$group2->id]], $DB->get_fieldset_select('miniapp_item', 'id', ''));
        $this->assertEquals([$itemids[$group2->id]], $DB->get_fieldset_select('miniapp_itemlog', 'itemid', ''));
        $fs = get_file_storage();
        $this->assertTrue($fs->is_area_empty($cm->context->id, 'mod_miniapp', constants::ITEM_FILEAREA, $itemids[$group1->id]));
        $this->assertFalse($fs->is_area_empty($cm->context->id, 'mod_miniapp', constants::ITEM_FILEAREA, $itemids[$group2->id]));
    }
}
