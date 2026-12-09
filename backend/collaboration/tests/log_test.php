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

namespace miniappbackend_collaboration;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/miniapp/backend/collaboration/tests/fixtures/board_calls.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
/**
 * Tests for the log of the changes and the call "log"
 *
 * @covers     \miniappbackend_collaboration\backend
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class log_test extends \advanced_testcase {
    use board_calls;

    /** @var string A wiki that keeps revisions, a collection that counts actions, one whose log shows neither the
     * author nor the time, and one without a log */
    const CONFIG = '{"collections": [
        {"id": "wiki", "key": ["title"], "edit": "any", "delete": "any",
         "fields": {"title": {"type": "text"}, "content": {"type": "text", "limit": 1000}, "note": {"type": "text"}},
         "visible": ["title", "content", "note", "author"],
         "log": {"store": ["key", "content", "action", "time"], "visible": ["key", "content", "time", "author"]}},
        {"id": "counted", "fields": {"t": {"type": "text"}}, "visible": ["t"], "log": {"store": ["action", "time"]}},
        {"id": "history", "fields": {"t": {"type": "text"}}, "visible": ["t"],
         "log": {"store": ["t", "time"], "visible": ["t"]}},
        {"id": "plain", "fields": {"t": {"type": "text"}}, "visible": ["t"]}
    ]}';

    /** @var \stdClass */
    protected \stdClass $course;

    /** @var \cm_info */
    protected \cm_info $cm;

    /** @var backend */
    protected backend $backend;

    /**
     * Skips the tests on a site without tool_realtime 2026120900 or later; creates the activity
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $info = \core_plugin_manager::instance()->get_plugin_info('tool_realtime');
        if (!$info || $info->versiondb < backend::REALTIME_VERSION) {
            $this->markTestSkipped('The collaboration backend needs tool_realtime 2026120900 or later.');
        }
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('enabled', 'phppoll', 'tool_realtime');
        $this->course = $this->getDataGenerator()->create_course();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'backend' => 'collaboration', 'backendconfig' => self::CONFIG]);
        $this->cm = get_fast_modinfo($this->course)->get_cm($miniapp->cmid);
        $this->backend = backend::create($DB->get_record('miniapp', ['id' => $miniapp->id]));
    }

    /**
     * The stored rows of the log, oldest first
     *
     * @return array[] each with collection, userid, action, data (decoded) and whether a time is stored
     */
    protected function stored(): array {
        global $DB;
        return array_values(array_map(fn($row) => [$row->collection, (int)$row->userid, $row->action,
            json_decode((string)$row->data, true), $row->timecreated > 0], $DB->get_records('miniapp_itemlog', null, 'id')));
    }

    /**
     * Short form of entries of the log: seq, the values, the action and the author's id where the reader has them
     *
     * @param array $result the result of the call "log"
     * @return array[]
     */
    protected static function short(array $result): array {
        return array_map(fn($entry) => array_values(array_filter([$entry['seq'], $entry['values'] ?? null,
            $entry['action'] ?? null, $entry['author']['id'] ?? null], fn($value) => $value !== null)), $result['entries']);
    }

    /**
     * A write and a deletion store the user and the fields of "store" only
     */
    public function test_stored_fields(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $id = (int)$student->id;
        $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v1', 'note' => 'n']]);
        $page = $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v2']]);
        $this->ok('delete', ['collection' => 'wiki', 'id' => $page['id']]);
        $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v3']]);
        $this->ok('write', ['collection' => 'counted', 'values' => ['t' => 'x']]);
        $this->ok('write', ['collection' => 'history', 'values' => ['t' => 'y']]);
        $this->ok('write', ['collection' => 'plain', 'values' => ['t' => 'z']]);

        $this->assertSame([
            ['wiki', $id, 'create', ['title' => 'Home', 'content' => 'v1'], true],
            ['wiki', $id, 'update', ['title' => 'Home', 'content' => 'v2'], true],
            ['wiki', $id, 'delete', ['title' => 'Home'], true],
            ['wiki', $id, 'create', ['title' => 'Home', 'content' => 'v3'], true],
            ['counted', $id, 'create', null, true],
            ['history', $id, null, ['t' => 'y'], true],
        ], $this->stored());
    }

    /**
     * Users with mod/miniapp:viewsubmissions read everything stored, everyone else the entries of "visible"
     */
    public function test_who_reads(): void {
        $student1 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        [$id1, $id2] = [(int)$student1->id, (int)$student2->id];
        $this->setUser($student1);
        $page = $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v1', 'note' => 'n']]);
        $this->ok('write', ['collection' => 'counted', 'values' => ['t' => 'x']]);
        $this->ok('write', ['collection' => 'history', 'values' => ['t' => 'y']]);
        $this->setUser($student2);
        $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v2']]);
        $this->ok('write', ['collection' => 'history', 'values' => ['t' => 'w']]);

        $this->setUser($student1);
        $log = $this->ok('log', ['collection' => 'wiki']);
        $this->assertFalse($log['more']);
        $this->assertSame([
            [4, ['title' => 'Home', 'content' => 'v2'], $id2],
            [1, ['title' => 'Home', 'content' => 'v1'], $id1],
        ], self::short($log));
        $this->assertSame(['id', 'item', 'seq', 'values', 'time', 'author'], array_keys($log['entries'][0]));
        $this->assertSame($page['id'], $log['entries'][0]['item']);
        $this->assertSame(fullname($student2), $log['entries'][0]['author']['name']);
        $this->assertSame([[5, ['t' => 'w']], [3, ['t' => 'y']]], self::short($this->ok('log', ['collection' => 'history'])));
        $this->assertSame(self::str('nologaccess', 'counted'), $this->refused('log', ['collection' => 'counted']));
        $this->assertSame(self::str('nolog', 'plain'), $this->refused('log', ['collection' => 'plain']));

        // The filters, and those that need the author or the time to be visible.
        $this->assertSame(
            [[1, ['title' => 'Home', 'content' => 'v1'], $id1]],
            self::short($this->ok('log', ['collection' => 'wiki', 'author' => $id1]))
        );
        $first = $this->ok('log', ['collection' => 'wiki', 'limit' => 1]);
        $this->assertSame([true, 4], [$first['more'], $first['entries'][0]['seq']]);
        $this->assertSame([1], array_column($this->ok('log', ['collection' => 'wiki',
            'before' => $first['entries'][0]['id']])['entries'], 'seq'));
        $this->assertCount(2, $this->ok('log', ['collection' => 'wiki', 'key' => ['title' => 'Home']])['entries']);
        $this->assertSame([], $this->ok('log', ['collection' => 'wiki', 'key' => ['title' => 'Nowhere']])['entries']);
        $this->assertSame([], $this->ok('log', ['collection' => 'wiki', 'from' => time() + 100])['entries']);
        $this->assertCount(2, $this->ok('log', ['collection' => 'wiki', 'from' => time() - 100, 'to' => time() + 100])['entries']);
        $this->assertSame(self::str('nokey', 'history'), $this->refused('log', ['collection' => 'history', 'key' => ['t' => 'y']]));
        $this->assertCount(1, $this->ok('log', ['collection' => 'history', 'author' => $id1])['entries']);
        $this->assertSame(self::str('nologauthorfilter'), $this->refused('log', ['collection' => 'history', 'author' => $id2]));
        $this->assertSame(self::str('nologtimefilter'), $this->refused('log', ['collection' => 'history', 'from' => 0]));
        $this->assertSame(self::str('invalidcall', 'log'), $this->refused('log', ['collection' => 'wiki', 'limit' => 0]));

        // The teacher reads the action and the author too.
        $this->setUser($teacher);
        $this->assertSame([
            [4, ['title' => 'Home', 'content' => 'v2'], 'update', $id2],
            [1, ['title' => 'Home', 'content' => 'v1'], 'create', $id1],
        ], self::short($this->ok('log', ['collection' => 'wiki'])));
        $this->assertSame([[2, 'create', $id1]], self::short($this->ok('log', ['collection' => 'counted'])));
        $this->assertSame(
            [[5, ['t' => 'w'], $id2], [3, ['t' => 'y'], $id1]],
            self::short($this->ok('log', ['collection' => 'history']))
        );
        $this->assertCount(1, $this->ok('log', ['collection' => 'history', 'author' => $id2])['entries']);
        $this->assertCount(1, $this->ok('log', ['collection' => 'counted', 'to' => time() + 100])['entries']);
    }

    /**
     * A hidden item hides its earlier entries from users without mod/miniapp:viewsubmissions, until it is shown again
     */
    public function test_hidden_with_item(): void {
        $student1 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $this->setUser($student1);
        $home = $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v1']]);
        $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'bad']]);
        $other = $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Other', 'content' => 'p1']]);
        $seqs = fn() => array_column($this->ok('log', ['collection' => 'wiki'])['entries'], 'seq');

        $this->setUser($teacher);
        $this->ok('hide', ['collection' => 'wiki', 'id' => $home['id']]);
        $this->assertSame([3, 2, 1], $seqs());
        $this->setUser($student2);
        $this->assertSame([3], $seqs());

        // The page is written again: its new entries are visible, the earlier ones stay hidden.
        $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v1']]);
        $this->assertSame([5, 3], $seqs());
        $this->setUser($teacher);
        $this->assertSame([5, 3, 2, 1], $seqs());

        $this->ok('hide', ['collection' => 'wiki', 'id' => $other['id']]);
        $this->setUser($student2);
        $this->assertSame([5], $seqs());
        $this->setUser($teacher);
        $this->ok('unhide', ['collection' => 'wiki', 'id' => $other['id']]);
        $this->setUser($student2);
        $this->assertSame([5, 3], $seqs());
    }

    /**
     * The history that a moderator took out by hiding a page that was then written again stays hidden when the page is
     * hidden and shown again later
     */
    public function test_hidden_history_stays_hidden(): void {
        $student1 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $this->setUser($student1);
        $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v1']]);
        $home = $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'bad']]);
        $seqs = fn() => array_column($this->ok('log', ['collection' => 'wiki'])['entries'], 'seq');

        $this->setUser($teacher);
        $this->ok('hide', ['collection' => 'wiki', 'id' => $home['id']]);
        $this->setUser($student2);
        $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v1']]);
        $this->assertSame([4], $seqs());

        $this->setUser($teacher);
        $this->ok('hide', ['collection' => 'wiki', 'id' => $home['id']]);
        $this->setUser($student2);
        $this->assertSame([], $seqs());
        $this->setUser($teacher);
        $this->ok('unhide', ['collection' => 'wiki', 'id' => $home['id']]);
        $this->setUser($student2);
        $this->assertSame([4], $seqs());
        $this->setUser($teacher);
        $this->assertSame([4, 2, 1], $seqs());
    }

    /**
     * Deleting an item keeps its log, readable by its key
     */
    public function test_delete_keeps_log(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $page = $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v1']]);
        $this->ok('delete', ['collection' => 'wiki', 'id' => $page['id']]);
        $this->assertSame(
            [[2, ['title' => 'Home'], (int)$student->id], [1, ['title' => 'Home', 'content' => 'v1'], (int)$student->id]],
            self::short($this->ok('log', ['collection' => 'wiki', 'key' => ['title' => 'Home']]))
        );
    }

    /**
     * The counts of the entries by author and action, as far as the reader reads them
     */
    public function test_count(): void {
        $student1 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        [$id1, $id2] = [(int)$student1->id, (int)$student2->id];
        $this->setUser($student1);
        $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v1']]);
        $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Home', 'content' => 'v2']]);
        $this->setUser($student2);
        $page = $this->ok('write', ['collection' => 'wiki', 'values' => ['title' => 'Page', 'content' => 'p1']]);
        $this->ok('delete', ['collection' => 'wiki', 'id' => $page['id']]);
        $counts = function (array $data): array {
            $rows = $this->ok('log', $data + ['count' => true])['counts'];
            return array_map(fn($row) => array_values(array_filter(
                [$row['author']['id'] ?? null, $row['action'] ?? null, $row['count']],
                fn($value) => $value !== null
            )), $rows);
        };

        $this->setUser($teacher);
        $this->assertEqualsCanonicalizing(
            [[$id1, 'create', 1], [$id1, 'update', 1], [$id2, 'create', 1], [$id2, 'delete', 1]],
            $counts(['collection' => 'wiki'])
        );
        $this->assertEqualsCanonicalizing(
            [[$id1, 'create', 1], [$id1, 'update', 1]],
            $counts(['collection' => 'wiki', 'author' => $id1])
        );
        $this->setUser($student1);
        $this->assertEqualsCanonicalizing([[$id1, 2], [$id2, 2]], $counts(['collection' => 'wiki']));
        $this->assertSame([], $counts(['collection' => 'wiki', 'key' => ['title' => 'Nowhere']]));
        $this->assertSame([], $counts(['collection' => 'history', 'author' => $id1]));
        $this->setUser($student2);
        $this->ok('write', ['collection' => 'history', 'values' => ['t' => 'y']]);
        $this->setUser($student1);
        $this->assertSame([[1]], $counts(['collection' => 'history']));
    }
}
