<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace miniappbackend_collaboration;

use mod_miniapp\app_files;
use mod_miniapp\boards;
use mod_miniapp\constants;
use mod_miniapp\import;

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
/**
 * Tests for the import of items on the boards
 *
 * @covers     \miniappbackend_collaboration\backend
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class import_test extends \advanced_testcase {
    /** @var string Notes with a file, a rate limit and a log; pins with a key; a collection that students cannot write */
    const CONFIG = '{"collections": [
        {"id": "notes", "fields": {"t": {"type": "text"}, "f": {"type": "file", "accept": [".txt"]}}, "maxitems": 3,
         "ratelimit": {"count": 1, "seconds": 60}, "visible": ["t", "f", "author"],
         "log": {"store": ["t", "action", "time"], "visible": ["t", "time"]}},
        {"id": "pins", "key": ["x"], "fields": {"x": {"type": "int"}}, "visible": ["x"]},
        {"id": "staff", "fields": {"t": {"type": "text"}}, "write": ["contributors"], "visible": ["t"]}
    ]}';

    /** @var \stdClass */
    protected \stdClass $course;

    /** @var \stdClass the teacher who imports */
    protected \stdClass $teacher;

    /**
     * Creates the course and the teacher, who may import
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        // A refused change rolls back its transaction.
        $this->preventResetByRollback();
        set_config('enabled', 'phppoll', 'tool_realtime');
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/miniapp:importsubmissions', CAP_ALLOW, $roleid, \context_course::instance($this->course->id));
    }

    /**
     * Creates the activity
     *
     * @param int $groupmode
     * @return array [\cm_info, record from the miniapp table]
     */
    protected function create_activity(int $groupmode): array {
        global $DB;
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'backend' => 'collaboration', 'backendconfig' => self::CONFIG, 'groupmode' => $groupmode, 'grade' => 10]);
        return [get_fast_modinfo($this->course)->get_cm($miniapp->cmid), $DB->get_record('miniapp', ['id' => $miniapp->id])];
    }

    /**
     * An entry of the import
     *
     * @param int $userid
     * @param string $collection
     * @param array $values
     * @param array $more groupid or time
     * @return array
     */
    protected static function entry(int $userid, string $collection, array $values, array $more = []): array {
        return ['userid' => $userid, 'data' => json_encode(['collection' => $collection, 'values' => $values])]
            + $more + ['groupid' => 0, 'time' => 0];
    }

    /**
     * The message of the exception of an import that must fail
     *
     * @param \cm_info $cm
     * @param \stdClass $miniapp
     * @param array[] $entries
     * @return string
     */
    protected function refused(\cm_info $cm, \stdClass $miniapp, array $entries): string {
        try {
            import::run($cm, $miniapp, $entries, []);
        } catch (\moodle_exception $e) {
            return $e->getMessage();
        }
        $this->fail('The import must fail');
    }

    /**
     * Each entry becomes an item of its user on the board of its group, at its time, whatever the lock of the board
     * and the rate limit; the items count as writes of the user, and the open pages hear of them
     */
    public function test_import_items(): void {
        global $DB, $USER;
        [$cm, $miniapp] = $this->create_activity(SEPARATEGROUPS);
        $groupa = (int)$this->getDataGenerator()->create_group(['courseid' => $this->course->id])->id;
        $groupb = (int)$this->getDataGenerator()->create_group(['courseid' => $this->course->id])->id;
        $one = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $two = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa, 'userid' => $one->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb, 'userid' => $two->id]);
        $this->setUser($this->teacher);
        $backend = backend::create($miniapp);
        $backend->handle_calls($cm, constants::VIEW_TEACHER, [['action' => 'lock', 'data' => ['locked' => true]]], $groupa);
        $DB->delete_records('realtimeplugin_phppoll');

        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid, 'filepath' => '/',
            'filename' => 'a.txt'], 'abc');
        $events = $this->redirectEvents();
        $result = import::run($cm, $miniapp, [
            self::entry(
                $one->id,
                'notes',
                ['t' => 'One', 'f' => [['draftid' => $draftid, 'filename' => 'a.txt']]],
                ['groupid' => $groupa, 'time' => 1700000000]
            ),
            self::entry($one->id, 'notes', ['t' => 'Two'], ['groupid' => $groupa, 'time' => 1700000100]),
            self::entry($two->id, 'pins', ['x' => 5], ['groupid' => $groupb]),
        ], []);
        $this->assertSame(['entries' => 3, 'grades' => 0], $result);

        $boarda = boards::get_board($miniapp->id, $groupa);
        $items = array_values($DB->get_records('miniapp_item', ['boardid' => $boarda->id], 'id'));
        $this->assertSame(
            [[(string)$one->id, (string)$one->id, '1700000000', ['t' => 'One', 'f' => [['filename' => 'a.txt']]]],
            [(string)$one->id, (string)$one->id, '1700000100', ['t' => 'Two']]],
            array_map(fn($item) => [$item->creatorid, $item->authorid, $item->timecreated, json_decode($item->data, true)], $items)
        );
        $this->assertSame(['a.txt'], array_keys(app_files::get_files($cm, (int)$items[0]->id, constants::ITEM_FILEAREA)));
        $this->assertNull(app_files::get_draft_file($draftid, 'a.txt'));
        $log = $DB->get_records('miniapp_itemlog', ['boardid' => $boarda->id], 'id');
        $this->assertSame(
            [['One', 'create', '1700000000'], ['Two', 'create', '1700000100']],
            array_values(array_map(fn($entry) => [json_decode($entry->data, true)['t'], $entry->action, $entry->timecreated], $log))
        );

        $submission = $DB->get_record('miniapp_submission', ['miniappid' => $miniapp->id, 'userid' => $one->id]);
        $this->assertSame(constants::SUBMISSION_STATUS_FINISHED, $submission->status);
        $this->assertEquals(1, $submission->needsgrading);
        $counts = json_decode($submission->data, true)['collections']['notes'];
        $this->assertSame([2, 1700000000, 1700000100], [$counts['writes'], $counts['first'], $counts['last']]);

        $imported = array_values(array_filter($events->get_events(), fn($event) => $event->component === 'mod_miniapp'));
        $this->assertSame(array_fill(0, 3, '\\mod_miniapp\\event\\item_imported'), array_map(fn($e) => $e->eventname, $imported));
        $this->assertSame(
            [[(int)$one->id, $groupa], [(int)$one->id, $groupa], [(int)$two->id, $groupb]],
            array_map(fn($e) => [$e->relateduserid, $e->other['groupid']], $imported)
        );

        // The locked board has no open pages to tell.
        $pings = $DB->get_records('realtimeplugin_phppoll', ['component' => realtime::COMPONENT]);
        $this->assertSame([$groupb], array_values(array_map(fn($ping) => (int)$ping->itemid, $pings)));
    }

    /**
     * Every entry is checked as a write of its user before anything is stored, counting the entries before it
     */
    public function test_checks(): void {
        global $DB;
        [$cm, $miniapp] = $this->create_activity(NOGROUPS);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
        $this->setUser($this->teacher);
        import::run($cm, $miniapp, [self::entry($student->id, 'notes', ['t' => 'a']),
            self::entry($student->id, 'pins', ['x' => 1])], []);
        $seq = (int)boards::get_board($miniapp->id, 0)->seq;

        $board = 'Give one of the user\'s groups when the activity has groups, and no group when it has none.';
        $exists = 'The collection "pins" already has an item with this key on the board';
        $cases = [
            [[self::entry($student->id, 'notes', ['t' => 'b'], ['groupid' => (int)$group->id])], 1, $board],
            [[self::entry($student->id, 'nope', [])], 1, 'Unknown collection "nope".'],
            [[['userid' => $student->id, 'data' => '{"collection": "notes"}']], 1, 'The data must be an object such as'],
            [[self::entry($student->id, 'staff', ['t' => 'b'])], 1, 'The user cannot write in the collection "staff".'],
            [[self::entry($student->id, 'notes', ['f' => [['filename' => 'a.txt']]])], 1,
                get_string('valuefilenotfound', 'mod_miniapp', 'a.txt')],
            [[self::entry($student->id, 'pins', ['x' => 1])], 1, $exists],
            [[self::entry($student->id, 'pins', ['x' => 2]), self::entry($student->id, 'pins', ['x' => 2])], 2, $exists],
            [[self::entry($student->id, 'notes', ['t' => 'b']), self::entry($student->id, 'notes', ['t' => 'c']),
                self::entry($student->id, 'notes', ['t' => 'd'])], 3,
                get_string('maxitems', 'miniappbackend_collaboration', ['collection' => 'notes', 'max' => 3])],
        ];
        foreach ($cases as $i => [$entries, $number, $message]) {
            $this->assertStringStartsWith("Entry $number: $message", $this->refused($cm, $miniapp, $entries), "Case $i");
        }
        $this->assertSame($seq, (int)boards::get_board($miniapp->id, 0)->seq);
        $this->assertSame(2, $DB->count_records('miniapp_item'));
    }

    /**
     * With groups, an entry needs the group of its board
     */
    public function test_group_required(): void {
        [$cm, $miniapp] = $this->create_activity(VISIBLEGROUPS);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($this->teacher);
        $error = $this->refused($cm, $miniapp, [self::entry($student->id, 'notes', ['t' => 'a'])]);
        $this->assertSame('Entry 1: Give one of the user\'s groups when the activity has groups, and no group when it ' .
            'has none.', $error);
    }
}
