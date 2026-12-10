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

#[\PHPUnit\Framework\Attributes\CoversClass(\backup_miniapp_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_miniapp_activity_structure_step::class)]
/**
 * Tests for the backup and restore of the boards, their items and their log
 *
 * @covers     \backup_miniapp_activity_structure_step
 * @covers     \restore_miniapp_activity_structure_step
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class backup_boards_test extends \advanced_testcase {
    /**
     * The boards come back with their groups, items, files and log; without the groups, only the board of the whole
     * activity does
     */
    public function test_backup_restore(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student1 = $generator->create_and_enrol($course, 'student');
        $student2 = $generator->create_and_enrol($course, 'student');
        $group1 = $generator->create_group(['courseid' => $course->id, 'name' => 'G1']);
        $group2 = $generator->create_group(['courseid' => $course->id, 'name' => 'G2']);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id, 'groupmode' => SEPARATEGROUPS]);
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
                'action' => 'add', 'data' => '{"text":"' . $key . '"}', 'timecreated' => 10]);
            return $id;
        };
        $item('', 'a', ['creatorid' => $student1->id, 'authorid' => $student2->id, 'seq' => 2]);
        $item('G1', 'b', ['creatorid' => $student1->id, 'authorid' => $student1->id, 'seq' => 3,
            'state' => constants::ITEM_HIDDEN, 'stateuserid' => $student2->id, 'timestate' => 30, 'loghiddenseq' => 3]);
        $item('G2', 'c', ['creatorid' => $student2->id, 'authorid' => $student2->id, 'seq' => 1]);

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            get_admin()->id
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $bc->execute_plan();
        $backupfile = $bc->get_results()['backup_destination'];
        $bc->destroy();
        $restore = function (bool $withgroups) use ($backupfile, $course): \stdClass {
            $backupid = 'miniapp_boards_' . ($withgroups ? 'groups' : 'nogroups');
            $backupfile->extract_to_pathname(
                get_file_packer('application/vnd.moodle.backup'),
                make_backup_temp_directory($backupid)
            );
            $courseid = \restore_dbops::create_new_course('Restored', 'R' . $backupid, $course->category);
            $rc = new \restore_controller(
                $backupid,
                $courseid,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                get_admin()->id,
                \backup::TARGET_NEW_COURSE
            );
            $rc->get_plan()->get_setting('users')->set_value(true);
            $rc->get_plan()->get_setting('groups')->set_value($withgroups);
            $this->assertTrue($rc->execute_precheck());
            $rc->execute_plan();
            $rc->destroy();
            return get_course($courseid);
        };

        [$s1, $s2] = [(int)$student1->id, (int)$student2->id];
        $restored = $restore(true);
        $this->assertSame(
            [
                '' => ['seq' => 2, 'locked' => 0, 'cleared' => null, 'purgedseq' => 0,
                    'channelversion' => 0, 'timeopened' => 0, 'items' => [['a', 'a', $s1, $s2, 0, 0, 0, 2, 'add', $s2]]],
                'G1' => ['seq' => 3, 'locked' => 1, 'cleared' => '{"notes":2}', 'purgedseq' => 1,
                    'channelversion' => 4, 'timeopened' => 50,
                    'items' => [['b', 'b', $s1, $s1, constants::ITEM_HIDDEN, $s2, 3, 3, 'add',
                        $s1]]],
                'G2' => ['seq' => 1, 'locked' => 0, 'cleared' => null, 'purgedseq' => 0,
                    'channelversion' => 0, 'timeopened' => 0, 'items' => [['c', 'c', $s2, $s2, 0, 0, 0, 1, 'add', $s2]]],
            ],
            $this->get_boards($restored)
        );

        $restored = $restore(false);
        $this->assertSame(
            ['' => ['seq' => 2, 'locked' => 0, 'cleared' => null, 'purgedseq' => 0,
                'channelversion' => 0, 'timeopened' => 0, 'items' => [['a', 'a', $s1, $s2, 0, 0, 0, 2, 'add', $s2]]]],
            $this->get_boards($restored)
        );
        $cm = current(get_fast_modinfo($restored)->get_instances_of('miniapp'));
        $this->assertSame(['a.txt'], array_values(array_map(
            fn(\stored_file $file) => $file->get_filename(),
            get_file_storage()->get_area_files($cm->context->id, 'mod_miniapp', constants::ITEM_FILEAREA, false, 'filename', false)
        )));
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
