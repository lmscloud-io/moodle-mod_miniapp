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

namespace miniappbackend_collaboration\external;

use core_external\external_api;
use miniappbackend_collaboration\backend;
use mod_miniapp\board_change;
use mod_miniapp\boards;
use mod_miniapp\constants;

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\external\sync::class)]
/**
 * Tests for the sync of a page: the changes of its board since a number
 *
 * @covers     \miniappbackend_collaboration\external\sync
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sync_test extends \advanced_testcase {
    /** @var string The collections of the tests */
    const CONFIG = '{"collections": [
        {"id": "notes", "fields": {"t": {"type": "text"}, "long": {"type": "text"}}, "preload": 2, "preloadfields": ["t"],
         "visible": ["t", "long"]},
        {"id": "votes", "fields": {"v": {"type": "int"}}, "visible": ["v"]}
    ]}';

    /**
     * Skips the tests on a site without tool_realtime 2026120900 or later
     */
    protected function setUp(): void {
        parent::setUp();
        $info = \core_plugin_manager::instance()->get_plugin_info('tool_realtime');
        if (!$info || $info->versiondb < backend::REALTIME_VERSION) {
            $this->markTestSkipped('The collaboration backend needs tool_realtime 2026120900 or later.');
        }
    }

    /**
     * Calls the web service as the current user
     *
     * @param int $cmid
     * @param int $groupid
     * @param int $since
     * @return array the changes, or the exception
     */
    private static function sync(int $cmid, int $groupid, int $since): array {
        $_POST['sesskey'] = sesskey();
        $response = external_api::call_external_function(
            'miniappbackend_collaboration_sync',
            ['cmid' => $cmid, 'groupid' => $groupid, 'since' => $since]
        );
        if ($response['error']) {
            return ['exception' => $response['exception']->errorcode];
        }
        return json_decode($response['data']['result'], true);
    }

    /**
     * The changes since a number: items, markers and cleared collections; a page too far behind gets the whole board
     */
    public function test_changes(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled', 'phppoll', 'tool_realtime');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'collaboration', 'backendconfig' => self::CONFIG]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $save = fn(string $collection, string $key, array $data) => boards::change($cm, 0, fn(board_change $change) =>
            $change->save_item($collection, $key, $data, $student->id));
        $this->setUser($student);

        // A board without a row has the number 0.
        $this->assertSame(
            ['seq' => 0, 'locked' => false, 'items' => [], 'deleted' => [], 'cleared' => []],
            self::sync($cm->id, 0, 0)
        );
        $a = $save('notes', 'a', ['t' => 'a', 'long' => 'text a']);
        $b = $save('notes', 'b', ['t' => 'b', 'long' => 'text b']);
        $save('votes', 'v', ['v' => 1]);
        boards::change($cm, 0, fn(board_change $change) => $change->set_state($a, constants::ITEM_DELETED, $student->id));

        // Without changes, the number only.
        $this->assertSame(
            ['seq' => 4, 'locked' => false, 'items' => [], 'deleted' => [], 'cleared' => []],
            self::sync($cm->id, 0, 4)
        );
        // Changes since 1: the items with the preloaded fields, by number, and the marker of the deleted item.
        $changes = self::sync($cm->id, 0, 1);
        $this->assertSame([4, false, []], [$changes['seq'], $changes['locked'], $changes['cleared']]);
        $this->assertSame(
            [[(int)$b->id, ['t' => 'b']], [(int)$this->get_item('votes')->id, ['v' => 1]]],
            array_map(fn($item) => [$item['id'], $item['values']], $changes['items'])
        );
        $this->assertSame(
            [['id' => (int)$a->id, 'collection' => 'notes', 'seq' => 4, 'deleted' => true, 'hidden' => false]],
            $changes['deleted']
        );

        // A cleared collection, and the lock.
        boards::change($cm, 0, fn(board_change $change) => $change->clear('votes'));
        boards::change($cm, 0, fn(board_change $change) => $change->set_locked(true));
        $changes = self::sync($cm->id, 0, 4);
        $this->assertSame(
            [6, true, ['votes'], [], []],
            [$changes['seq'], $changes['locked'], $changes['cleared'], $changes['items'], $changes['deleted']]
        );

        // A page behind the purge gets every collection as cleared and the items of the initial data.
        $DB->set_field('miniapp_board', 'purgedseq', 3, ['miniappid' => $cm->instance]);
        $changes = self::sync($cm->id, 0, 2);
        $this->assertSame(
            [6, true, ['notes', 'votes'], []],
            [$changes['seq'], $changes['locked'], $changes['cleared'], $changes['deleted']]
        );
        $this->assertSame([['t' => 'b']], array_column($changes['items'], 'values'));
    }

    /**
     * The item of a collection
     *
     * @param string $collection
     * @return \stdClass
     */
    private function get_item(string $collection): \stdClass {
        global $DB;
        return $DB->get_record('miniapp_item', ['collection' => $collection]);
    }

    /**
     * A board that the user cannot open is refused
     */
    public function test_access(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $groupa = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $groupb = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $student->id]);
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'collaboration', 'backendconfig' => self::CONFIG, 'groupmode' => SEPARATEGROUPS]);
        $this->setUser($student);
        $this->assertSame(0, self::sync($miniapp->cmid, $groupa->id, 0)['seq']);
        $this->assertSame(['exception' => 'noboardaccess'], self::sync($miniapp->cmid, $groupb->id, 0));
        $this->assertSame(['exception' => 'noboardaccess'], self::sync($miniapp->cmid, 0, 0));
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame(['exception' => 'requireloginerror'], self::sync($miniapp->cmid, $groupa->id, 0));
    }

    /**
     * The function does not wait for the session lock
     */
    public function test_declaration(): void {
        global $CFG;
        $functions = [];
        require($CFG->dirroot . '/mod/miniapp/backend/collaboration/db/services.php');
        $this->assertTrue($functions['miniappbackend_collaboration_sync']['readonlysession']);
        $this->assertTrue($functions['miniappbackend_collaboration_sync']['ajax']);
        $this->assertSame('read', $functions['miniappbackend_collaboration_sync']['type']);
    }
}
