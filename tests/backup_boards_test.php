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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/miniapp/tests/fixtures/backup_helper.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\backup_miniapp_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_miniapp_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\items::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\participation::class)]
/**
 * Tests for the backup and restore of the boards, their items and their log
 *
 * @covers     \backup_miniapp_activity_structure_step
 * @covers     \restore_miniapp_activity_structure_step
 * @covers     \miniappbackend_collaboration\backend
 * @covers     \miniappbackend_collaboration\items
 * @covers     \miniappbackend_collaboration\participation
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class backup_boards_test extends \advanced_testcase {
    use backup_helper;

    /**
     * The boards come back with their groups, items, files and log; without the groups, only the board of the whole
     * activity does
     */
    public function test_backup_restore(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student1 = $generator->create_and_enrol($course, 'student');
        $student2 = $generator->create_and_enrol($course, 'student');
        $group1 = $generator->create_group(['courseid' => $course->id, 'name' => 'G1']);
        $group2 = $generator->create_group(['courseid' => $course->id, 'name' => 'G2']);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id, 'groupmode' => SEPARATEGROUPS,
            'backend' => 'collaboration', 'backendconfig' => '{"collections": [{"id": "notes", "fields": {"text": {"type": "text"}},
            "visible": ["text"], "log": {"store": ["text", "action"]}}]}']);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);

        $board = fn(int $groupid, array $fields) => $DB->insert_record('miniapp_board', $fields + ['miniappid' => $miniapp->id,
            'groupid' => $groupid, 'timemodified' => 100]);
        $boards = [
            '' => $board(0, ['seq' => 2]),
            'G1' => $board($group1->id, ['seq' => 3, 'locked' => 1, 'cleared' => '{"notes":2}', 'purgedseq' => 1,
                'channelversion' => 4, 'timeopened' => 50]),
            'G2' => $board($group2->id, ['seq' => 1]),
        ];
        $item = function (string $board, string $key, array $fields) use ($DB, $miniapp, $boards, $cm): int {
            $id = $DB->insert_record('miniapp_item', $fields + ['miniappid' => $miniapp->id, 'boardid' => $boards[$board],
                'collection' => 'notes', 'itemkey' => $key, 'data' => '{"text":"' . $key . '"}', 'timecreated' => 10,
                'timemodified' => 20]);
            get_file_storage()->create_file_from_string(['contextid' => $cm->context->id, 'component' => 'mod_miniapp',
                'filearea' => constants::ITEM_FILEAREA, 'itemid' => $id, 'filepath' => '/', 'filename' => $key . '.txt'], $key);
            $DB->insert_record('miniapp_itemlog', ['miniappid' => $miniapp->id, 'boardid' => $boards[$board],
                'collection' => 'notes', 'itemid' => $id, 'userid' => $fields['authorid'], 'seq' => $fields['seq'],
                'action' => 'create', 'data' => '{"text":"' . $key . '"}', 'timecreated' => 10]);
            return $id;
        };
        $item('', 'a', ['creatorid' => $student1->id, 'authorid' => $student2->id, 'seq' => 2]);
        $item('G1', 'b', ['creatorid' => $student1->id, 'authorid' => $student1->id, 'seq' => 3,
            'state' => constants::ITEM_HIDDEN, 'stateuserid' => $student2->id, 'timestate' => 30, 'loghiddenseq' => 3]);
        $item('G2', 'c', ['creatorid' => $student2->id, 'authorid' => $student2->id, 'seq' => 1]);

        $backup = $this->backup($course);

        [$s1, $s2] = [(int)$student1->id, (int)$student2->id];
        $restored = $this->restore($backup, true);
        $this->assertSame(
            [
                '' => ['seq' => 2, 'locked' => 0, 'cleared' => null, 'purgedseq' => 0,
                    'channelversion' => 0, 'timeopened' => 0, 'items' => [['a', 'a', $s1, $s2, 0, 0, 0, 2, 'create', $s2]]],
                'G1' => ['seq' => 3, 'locked' => 1, 'cleared' => '{"notes":2}', 'purgedseq' => 1,
                    'channelversion' => 4, 'timeopened' => 50,
                    'items' => [['b', 'b', $s1, $s1, constants::ITEM_HIDDEN, $s2, 3, 3, 'create',
                        $s1]]],
                'G2' => ['seq' => 1, 'locked' => 0, 'cleared' => null, 'purgedseq' => 0,
                    'channelversion' => 0, 'timeopened' => 0, 'items' => [['c', 'c', $s2, $s2, 0, 0, 0, 1, 'create', $s2]]],
            ],
            $this->get_boards($restored)
        );

        $restored = $this->restore($backup, false);
        $this->assertSame(
            ['' => ['seq' => 2, 'locked' => 0, 'cleared' => null, 'purgedseq' => 0,
                'channelversion' => 0, 'timeopened' => 0, 'items' => [['a', 'a', $s1, $s2, 0, 0, 0, 2, 'create', $s2]]]],
            $this->get_boards($restored)
        );
        $cm = current(get_fast_modinfo($restored)->get_instances_of('miniapp'));
        $this->assertSame(['a.txt'], array_values(array_map(
            fn(\stored_file $file) => $file->get_filename(),
            get_file_storage()->get_area_files($cm->context->id, 'mod_miniapp', constants::ITEM_FILEAREA, false, 'filename', false)
        )));
    }

    /**
     * A restore stores only data that the backend can read: the values of a wrong type are dropped, the records that
     * do not fit are left out, and the restored activity works for the teacher and the students; limits are not
     * checked, since the configuration can change them while a collection has items
     */
    public function test_restore_checks_user_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student1 = $generator->create_and_enrol($course, 'student');
        $student2 = $generator->create_and_enrol($course, 'student');
        $group1 = $generator->create_group(['courseid' => $course->id, 'name' => 'G1']);
        $group2 = $generator->create_group(['courseid' => $course->id, 'name' => 'G2']);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student2->id]);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id, 'groupmode' => SEPARATEGROUPS,
            'backend' => 'collaboration', 'backendconfig' => '{"collections": [
                {"id": "notes", "fields": {"t": {"type": "text"}, "h": {"type": "html"}, "n": {"type": "int", "max": 10},
                 "f": {"type": "file", "accept": ["*"]}}, "visible": ["t", "h", "n", "f"],
                 "log": {"store": ["t", "n", "action"], "visible": ["t", "n", "action"]}},
                {"id": "pixels", "key": ["x"], "fields": {"x": {"type": "int"},
                 "c": {"type": "choice", "options": ["red", "blue"]}}, "visible": ["x", "c"]}]}']);

        $board1 = $DB->insert_record('miniapp_board', ['miniappid' => $miniapp->id, 'groupid' => $group1->id, 'seq' => 9,
            'purgedseq' => 20, 'cleared' => '{"notes": 20, "pixels": "x"}']);
        $board2 = $DB->insert_record('miniapp_board', ['miniappid' => $miniapp->id, 'groupid' => $group2->id, 'seq' => 1]);
        $item = function (int $boardid, string $collection, string $key, ?string $data, array $fields = []) use ($DB, $miniapp) {
            return $DB->insert_record('miniapp_item', $fields + ['miniappid' => $miniapp->id, 'boardid' => $boardid,
                'collection' => $collection, 'itemkey' => $key, 'data' => $data, 'state' => 0, 'seq' => 1]);
        };
        $log = fn(int $itemid, string $collection, ?string $action, ?string $data, int $seq = 1) => $DB->insert_record(
            'miniapp_itemlog',
            ['miniappid' => $miniapp->id, 'boardid' => $board1, 'collection' => $collection, 'itemid' => $itemid,
                'seq' => $seq, 'action' => $action, 'data' => $data]
        );
        $item($board1, 'notes', 'scalar', '5');
        $values = $item($board1, 'notes', 'values', '{"t": ["x"], "h": "<p>hi</p><script>alert(1)</script>", "n": "5",
            "f": "a.png", "zz": 1}');
        $filesdata = '{"t": "@@FILEURL@@/files/o@@PLUGINFILE@@k.png", "n": 50,
            "f": [{"filename": "a.png", "draftid": 5}, {"filename": "a.png"}, {"filename": "b.png"}]}';
        $files = $item($board1, 'notes', 'files', $filesdata, ['seq' => 50, 'loghiddenseq' => 60]);
        $unknownstate = $item($board1, 'notes', 'state', '{"t": "x"}', ['state' => 7]);
        $item($board1, 'ghost', 'ghost', '{"t": "x"}');
        $pixel = $item($board1, 'pixels', 'k1', '{"x": 1, "c": "red"}');
        $item($board1, 'pixels', 'k2', '{"x": 1, "c": "green"}');
        $item($board1, 'pixels', 'k3', '{"c": "red"}');
        $item($board2, 'notes', 'other', '{"t": "two"}');
        $log($values, 'notes', 'hack', '"x"');
        $log($files, 'notes', 'update', '{"t": "fine", "n": "30"}', 50);
        $log($unknownstate, 'notes', 'create', '{"t": "x"}');
        $log($pixel, 'pixels', 'create', null);
        $submission = fn(int $userid, int $attempt, string $data) => $DB->insert_record('miniapp_submission', ['miniappid' =>
            $miniapp->id, 'userid' => $userid, 'attempt' => $attempt, 'status' => 'finished', 'data' => $data]);
        $submission($student1->id, 1, '{"collections": "x"}');
        $submission($student2->id, 1, '{"collections": {"notes": {"writes": "many", "hidden": 2, "recent": [5, "x"]}}}');
        $submission($student2->id, 2, '{}');

        // The edited backup gives the board of the second group to the first group.
        $restored = $this->restore($this->backup($course), true, fn(string $xml) => preg_replace(
            '~(<board id="' . $board2 . '">\s*<groupid>)' . $group2->id . '<~',
            '${1}' . $group1->id . '<',
            $xml
        ));

        $cm = current(get_fast_modinfo($restored)->get_instances_of('miniapp'));
        $newgroup1 = $DB->get_field('groups', 'id', ['courseid' => $restored->id, 'name' => 'G1']);
        $board = $DB->get_record('miniapp_board', ['miniappid' => $cm->instance], '*', MUST_EXIST);
        // The sequence numbers are at most the board's, so that the pages neither reload nor clear at every sync.
        $this->assertEquals([$newgroup1, 9, 9, '{"notes":9}'], [$board->groupid, $board->seq, $board->purgedseq,
            $board->cleared]);
        $items = $DB->get_records_menu('miniapp_item', ['boardid' => $board->id], 'id', 'itemkey, data');
        $pixelkey = \miniappbackend_collaboration\items::get_itemkey((object)['key' => ['x']], ['x' => 1]);
        $this->assertSame(['scalar', 'values', 'files', $pixelkey], array_keys($items));
        $this->assertSame(
            [[], ['h' => '<p>hi</p>'], ['t' => '@@FILEURL@@/files/ok.png', 'n' => 50,
                'f' => [['filename' => 'a.png'], ['filename' => 'b.png']]], ['x' => 1, 'c' => 'red']],
            array_values(array_map(fn($data) => json_decode($data, true), $items))
        );
        $this->assertEquals(
            ['seq' => 9, 'loghiddenseq' => 9],
            (array)$DB->get_record('miniapp_item', ['boardid' => $board->id, 'itemkey' => 'files'], 'seq, loghiddenseq')
        );
        $entries = $DB->get_records('miniapp_itemlog', ['miniappid' => $cm->instance], 'id', 'id, action, data, seq');
        $this->assertEquals(
            [[null, null, 1], ['update', '{"t":"fine"}', 9]],
            array_map(fn($entry) => [$entry->action, $entry->data, $entry->seq], array_values($entries))
        );
        $this->assertSame(
            [$student1->id => '{"collections":[]}',
                $student2->id => '{"collections":{"notes":{"writes":0,"hidden":2,"first":0,"last":0,"recent":[5]}}}'],
            $DB->get_records_menu('miniapp_submission', ['miniappid' => $cm->instance], 'userid', 'userid, data')
        );

        // The teacher reads the participants, the items and the log, and a student writes.
        $backend = \mod_miniapp\backend::create($DB->get_record('miniapp', ['id' => $cm->instance]));
        $students = $backend->get_init_data($cm, constants::VIEW_TEACHER)['students'];
        $this->assertSame(
            ['notes' => ['writes' => 0, 'hidden' => 2], 'pixels' => ['writes' => 0, 'hidden' => 0]],
            (array)array_column($students, 'counts', 'userid')[$student2->id]
        );
        $call = function (string $view, string $action, array $data) use ($backend, $cm, $newgroup1): array {
            return $backend->handle_calls($cm, $view, [['action' => $action, 'data' => $data]], (int)$newgroup1)[0];
        };
        $this->assertCount(3, $call(constants::VIEW_TEACHER, 'read', ['collection' => 'notes'])['result']['items']);
        $this->assertCount(2, $call(constants::VIEW_TEACHER, 'log', ['collection' => 'notes'])['result']['entries']);
        $changes = boards::get_changes($cm->instance, (int)$newgroup1, 9);
        $this->assertSame([9, [], []], [$changes['seq'], $changes['items'], $changes['cleared']]);
        $this->setUser($student2);
        $this->assertArrayHasKey('result', $call(constants::VIEW_STUDENT, 'write', ['collection' => 'notes',
            'values' => ['t' => 'new']]));
    }

    /**
     * The boards of the activity in a course, with their items, the content of each item's file and its log
     *
     * @param \stdClass $course
     * @return array group name ('' for none) => the board's fields and items, by name, each [key, content of its file,
     *     creatorid, authorid, state, stateuserid, loghiddenseq, log seq, log action, log userid]
     */
    private function get_boards(\stdClass $course): array {
        global $DB;
        $cm = current(get_fast_modinfo($course)->get_instances_of('miniapp'));
        $fs = get_file_storage();
        $result = [];
        foreach ($DB->get_records('miniapp_board', ['miniappid' => $cm->instance], 'groupid') as $board) {
            $name = $board->groupid ? groups_get_group($board->groupid, 'name', MUST_EXIST)->name : '';
            $this->assertEquals($course->id, $board->groupid ? groups_get_group($board->groupid)->courseid : $course->id);
            $items = [];
            foreach ($DB->get_records('miniapp_item', ['boardid' => $board->id], 'itemkey') as $item) {
                $this->assertEquals($cm->instance, $item->miniappid);
                $file = $fs->get_file(
                    $cm->context->id,
                    'mod_miniapp',
                    constants::ITEM_FILEAREA,
                    $item->id,
                    '/',
                    $item->itemkey . '.txt'
                );
                $log = $DB->get_record('miniapp_itemlog', ['itemid' => $item->id], '*', MUST_EXIST);
                $this->assertEquals([$cm->instance, $board->id], [$log->miniappid, $log->boardid]);
                $items[] = [$item->itemkey, $file ? $file->get_content() : null, (int)$item->creatorid, (int)$item->authorid,
                    (int)$item->state, (int)$item->stateuserid, (int)$item->loghiddenseq, (int)$log->seq, $log->action,
                    (int)$log->userid];
            }
            $result[$name] = ['seq' => (int)$board->seq, 'locked' => (int)$board->locked, 'cleared' => $board->cleared,
                'purgedseq' => (int)$board->purgedseq, 'channelversion' => (int)$board->channelversion,
                'timeopened' => (int)$board->timeopened, 'items' => $items];
        }
        $this->assertSame(
            array_sum(array_map(fn($board) => count($board['items']), $result)),
            $DB->count_records('miniapp_itemlog', ['miniappid' => $cm->instance])
        );
        ksort($result);
        return $result;
    }
}
