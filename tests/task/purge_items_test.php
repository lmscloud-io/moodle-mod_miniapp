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

namespace mod_miniapp\task;

use mod_miniapp\board_change;
use mod_miniapp\boards;
use mod_miniapp\constants;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\task\purge_items::class)]
/**
 * Tests for the scheduled task that purges the deleted and hidden items
 *
 * @covers     \mod_miniapp\task\purge_items
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class purge_items_test extends \advanced_testcase {
    /**
     * The items deleted or hidden more than 30 days ago are purged, the others kept
     */
    public function test_execute(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $ids = [];
        foreach (['old' => 31, 'recent' => 29] as $key => $days) {
            $ids[$key] = boards::change($cm, 0, function (board_change $change) use ($key) {
                $item = $change->save_item('notes', $key, [], 5);
                return $change->set_state($item, constants::ITEM_HIDDEN, 9)->id;
            });
            $DB->set_field('miniapp_item', 'timestate', time() - $days * DAYSECS, ['id' => $ids[$key]]);
        }

        $task = new purge_items();
        $this->assertNotEmpty($task->get_name());
        $task->execute();
        $this->assertEquals([$ids['recent']], $DB->get_fieldset_select('miniapp_item', 'id', ''));
        $this->assertNotNull(\core\task\manager::get_scheduled_task(purge_items::class));
    }
}
