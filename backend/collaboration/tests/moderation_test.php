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

use mod_miniapp\board_change;
use mod_miniapp\boards;
use mod_miniapp\submissions;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/miniapp/backend/collaboration/tests/fixtures/board_calls.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
/**
 * Tests for the calls hide, unhide, lock and clear, and their events
 *
 * @covers     \miniappbackend_collaboration\backend
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class moderation_test extends \advanced_testcase {
    use board_calls;

    /** @var string The collections of the tests: authors are visible in "notes" and not in "secret" */
    const CONFIG = '{"collections": [
        {"id": "notes", "fields": {"t": {"type": "text"}}, "write": ["participants", "contributors"],
         "visible": ["t", "author", "creator", "mine"]},
        {"id": "secret", "fields": {"t": {"type": "text"}}, "maxitems": 1, "visible": ["t"]}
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
        parent::setUp();
        $info = \core_plugin_manager::instance()->get_plugin_info('tool_realtime');
        if (!$info || $info->versiondb < backend::REALTIME_VERSION) {
            $this->markTestSkipped('The collaboration backend needs tool_realtime 2026120900 or later.');
        }
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('enabled', 'phppoll', 'tool_realtime');
        $this->course = $this->getDataGenerator()->create_course();
        $this->create_activity(NOGROUPS);
    }

    /**
     * Creates an activity with the collections of the tests and makes it the one of the calls
     *
     * @param int $groupmode
     */
    protected function create_activity(int $groupmode): void {
        global $DB;
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'backend' => 'collaboration', 'backendconfig' => self::CONFIG, 'groupmode' => $groupmode, 'grade' => 100]);
        $this->cm = get_fast_modinfo($this->course)->get_cm($miniapp->cmid);
        $this->backend = backend::create($DB->get_record('miniapp', ['id' => $miniapp->id]));
    }

    /**
     * The number of a user's items in "notes" that moderators hid, from the user's submission
     *
     * @param \stdClass $user
     * @return int
     */
    protected function hidden_count(\stdClass $user): int {
        global $DB;
        $data = $DB->get_field('miniapp_submission', 'data', ['miniappid' => $this->cm->instance, 'userid' => $user->id]);
        return participation::get_counts(submissions::decode($data) ?? [], 'notes')['hidden'];
    }

    /**
     * Hiding one item and showing it again: values, creator and author come back, and the author's count follows
     */
    public function test_hide_and_show(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($student);
        $note = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']]);
        $deleted = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'b']]);
        $this->ok('delete', ['collection' => 'notes', 'id' => $deleted['id']]);

        $this->setUser($teacher);
        $hidden = $this->ok('hide', ['collection' => 'notes', 'id' => $note['id']]);
        $this->assertSame([4, true, true, ['t' => 'a'], (int)$teacher->id], [$hidden['seq'], $hidden['deleted'],
            $hidden['hidden'], $hidden['values'], $hidden['stateuser']['id']]);
        $this->assertSame(1, $this->hidden_count($student));
        $this->assertSame(self::str('itemnotfound'), $this->refused('hide', ['collection' => 'notes', 'id' => $note['id']]));
        $this->assertSame(self::str('itemnotfound'), $this->refused('hide', ['collection' => 'notes', 'id' => $deleted['id']]));
        $this->assertSame(self::str('itemnotfound'), $this->refused('unhide', ['collection' => 'notes',
            'id' => $deleted['id']]));
        $this->assertSame(self::str('itemnotfound'), $this->refused('hide', ['collection' => 'secret', 'id' => $note['id']]));

        // The student reads a marker that says the item was hidden.
        $this->setUser($student);
        $read = $this->ok('read', ['collection' => 'notes', 'since' => 3]);
        $this->assertSame(
            [['id' => $note['id'], 'seq' => 4, 'deleted' => true, 'hidden' => true]],
            $read['items']
        );

        $this->setUser($teacher);
        $shown = $this->ok('unhide', ['collection' => 'notes', 'id' => $note['id']]);
        $this->assertSame(
            [5, ['t' => 'a'], (int)$student->id, (int)$student->id],
            [$shown['seq'], $shown['values'], $shown['creator']['id'], $shown['author']['id']]
        );
        $this->assertArrayNotHasKey('deleted', $shown);
        $this->assertSame(0, $this->hidden_count($student));
        $this->assertSame(self::str('itemnotfound'), $this->refused('unhide', ['collection' => 'notes', 'id' => $note['id']]));
        $this->setUser($student);
        $this->assertSame([$note['id']], array_column($this->ok('read', ['collection' => 'notes'])['items'], 'id'));
    }

    /**
     * Hiding all items of one author on the board
     */
    public function test_hide_author(): void {
        $student1 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($student1);
        $first = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'spam']]);
        $second = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'spam']]);
        $this->ok('write', ['collection' => 'secret', 'values' => ['t' => 'other collection']]);
        $this->setUser($student2);
        $kept = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'fine']]);

        $this->setUser($teacher);
        $result = $this->ok('hide', ['collection' => 'notes', 'author' => (int)$student1->id]);
        $this->assertSame(5, $result['seq']);
        $this->assertEqualsCanonicalizing([$first['id'], $second['id']], array_column($result['items'], 'id'));
        $this->assertSame([true, true], array_column($result['items'], 'hidden'));
        $this->assertSame(2, $this->hidden_count($student1));

        $this->setUser($student2);
        $this->assertSame([$kept['id']], array_column($this->ok('read', ['collection' => 'notes'])['items'], 'id'));
        $this->assertCount(1, $this->ok('read', ['collection' => 'secret'])['items']);

        // Nothing left to hide: the call still succeeds.
        $this->setUser($teacher);
        $this->assertSame([], $this->ok('hide', ['collection' => 'notes', 'author' => (int)$student1->id])['items']);
        $this->assertSame(self::str('invalidcall', 'hide'), $this->refused('hide', ['collection' => 'notes']));
        $this->assertSame(self::str('invalidcall', 'hide'), $this->refused('hide', ['collection' => 'notes',
            'id' => $kept['id'], 'author' => (int)$student2->id]));
    }

    /**
     * Each call needs its capability: a student moderator hides but cannot lock, a non-editing teacher cannot clear
     */
    public function test_capabilities(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $moderator = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $editingteacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $moderatorrole = create_role('Moderator', 'moderator', '');
        assign_capability('mod/miniapp:hidesubmissions', CAP_ALLOW, $moderatorrole, \context_system::instance()->id);
        role_assign($moderatorrole, $moderator->id, $this->cm->context->id);

        $this->setUser($student);
        $note = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']]);
        $secret = $this->ok('write', ['collection' => 'secret', 'values' => ['t' => 'b']]);
        $this->assertSame(self::str('nohide'), $this->refused('hide', ['collection' => 'notes', 'id' => $note['id']]));
        $this->assertSame(self::str('nohide'), $this->refused('unhide', ['collection' => 'notes', 'id' => $note['id']]));
        $this->assertSame(self::str('nolock'), $this->refused('lock', ['locked' => true]));
        $this->assertSame(self::str('noclear'), $this->refused('clear', ['collection' => 'notes']));

        // The student moderator hides and shows again, without reading the values of the hidden item.
        $this->setUser($moderator);
        $hidden = $this->ok('hide', ['collection' => 'notes', 'id' => $note['id']]);
        $this->assertSame(
            ['id' => $note['id'], 'seq' => 3, 'deleted' => true, 'hidden' => true],
            $hidden
        );
        $this->assertSame(['t' => 'a'], $this->ok('unhide', ['collection' => 'notes', 'id' => $note['id']])['values']);
        $this->assertSame(self::str('nohideauthor'), $this->refused('hide', ['collection' => 'secret',
            'author' => (int)$student->id]));
        $this->assertCount(1, $this->ok('hide', ['collection' => 'notes', 'author' => (int)$student->id])['items']);
        $this->assertSame(self::str('nolock'), $this->refused('lock', ['locked' => true]));
        $this->assertSame(self::str('noclear'), $this->refused('clear', ['collection' => 'notes']));

        // The non-editing teacher hides by author where authors are not visible, and locks, but cannot clear.
        $this->setUser($teacher);
        $this->assertCount(1, $this->ok('hide', ['collection' => 'secret', 'author' => (int)$student->id])['items']);
        $this->assertTrue($this->ok('lock', ['locked' => true])['locked']);
        $this->assertSame(self::str('noclear'), $this->refused('clear', ['collection' => 'notes']));
        $this->assertSame(self::str('invalidcall', 'lock'), $this->refused('lock', []));

        $this->setUser($editingteacher);
        $this->assertSame(8, $this->ok('clear', ['collection' => 'secret'])['seq']);
        $this->assertSame(0, $DB->count_records('miniapp_item', ['id' => $secret['id']]));
        $this->assertSame(1, $DB->count_records('miniapp_item', ['id' => $note['id']]));
    }

    /**
     * With visible groups, the board of another group is read-only, for moderators and contributors too
     */
    public function test_other_group(): void {
        $this->create_activity(VISIBLEGROUPS);
        $groupa = (int)$this->getDataGenerator()->create_group(['courseid' => $this->course->id])->id;
        $groupb = (int)$this->getDataGenerator()->create_group(['courseid' => $this->course->id])->id;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $moderator = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $editingteacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa, 'userid' => $student->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb, 'userid' => $moderator->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb, 'userid' => $teacher->id]);
        $role = create_role('Moderator', 'moderator', '');
        assign_capability('mod/miniapp:hidesubmissions', CAP_ALLOW, $role, \context_system::instance()->id);
        assign_capability('mod/miniapp:contribute', CAP_ALLOW, $role, \context_system::instance()->id);
        role_assign($role, $moderator->id, $this->cm->context->id);
        $this->setUser($student);
        $note = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']], $groupa);

        // The student moderator, who contributes too, reads the board of group A and does nothing else there.
        $this->setUser($moderator);
        $this->assertCount(1, $this->ok('read', ['collection' => 'notes'], $groupa)['items']);
        $this->assertSame(self::str('nowrite', 'notes'), $this->refused('write', ['collection' => 'notes',
            'values' => ['t' => 'b']], $groupa));
        $this->assertSame(self::str('nohide'), $this->refused('hide', ['collection' => 'notes', 'id' => $note['id']], $groupa));
        $this->assertTrue($this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'c']], $groupb)['mine']);

        // The non-editing teacher of group B cannot lock the board of group A; the editing teacher can.
        $this->setUser($teacher);
        $this->assertSame(self::str('nolock'), $this->refused('lock', ['locked' => true], $groupa));
        $this->assertSame(self::str('nohide'), $this->refused('hide', ['collection' => 'notes', 'id' => $note['id']], $groupa));
        $this->assertTrue($this->ok('lock', ['locked' => true], $groupb)['locked']);
        $this->setUser($editingteacher);
        $this->assertTrue($this->ok('hide', ['collection' => 'notes', 'id' => $note['id']], $groupa)['hidden']);
        $this->assertTrue($this->ok('lock', ['locked' => true], $groupa)['locked']);
    }

    /**
     * Showing an item again is refused while its collection is full
     */
    public function test_unhide_full(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($student);
        $first = $this->ok('write', ['collection' => 'secret', 'values' => ['t' => 'a']]);
        $this->setUser($teacher);
        $this->ok('hide', ['collection' => 'secret', 'id' => $first['id']]);
        $this->setUser($student);
        $second = $this->ok('write', ['collection' => 'secret', 'values' => ['t' => 'b']]);

        $this->setUser($teacher);
        $this->assertSame(
            self::str('maxitems', ['collection' => 'secret', 'max' => 1]),
            $this->refused('unhide', ['collection' => 'secret', 'id' => $first['id']])
        );
        $this->setUser($student);
        $this->ok('delete', ['collection' => 'secret', 'id' => $second['id']]);
        $this->setUser($teacher);
        $this->assertSame(['t' => 'a'], $this->ok('unhide', ['collection' => 'secret', 'id' => $first['id']])['values']);
    }

    /**
     * A locked board takes no writes, and still takes hide and unhide
     */
    public function test_locked_board(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $this->setUser($student);
        $note = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']]);

        $this->setUser($teacher);
        $this->assertSame(['seq' => 2, 'locked' => true], $this->ok('lock', ['locked' => true]));
        $this->setUser($student);
        $this->assertSame(self::str('boardlocked'), $this->refused('write', ['collection' => 'notes', 'values' => ['t' => 'b']]));
        $this->setUser($teacher);
        $this->assertSame(3, $this->ok('hide', ['collection' => 'notes', 'id' => $note['id']])['seq']);
        $this->assertSame(4, $this->ok('unhide', ['collection' => 'notes', 'id' => $note['id']])['seq']);
        $this->assertSame(['seq' => 5, 'locked' => false], $this->ok('lock', ['locked' => false]));
        $this->setUser($student);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'b']]);
    }

    /**
     * Outside the dates of the activity the board is locked: it takes no writes and cannot be unlocked, and the initial
     * data and the changes say so; a lock by hand still works
     */
    public function test_dates(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $dates = function (int $timeopen, int $timeclose) use ($DB): void {
            $DB->update_record('miniapp', ['id' => $this->cm->instance, 'timeopen' => $timeopen, 'timeclose' => $timeclose]);
            $this->backend = backend::create($DB->get_record('miniapp', ['id' => $this->cm->instance]));
        };
        $dates(0, time() - 10);
        $this->setUser($student);
        $this->assertTrue($this->backend->get_init_data($this->cm, 'student')['locked']);
        $this->assertTrue($this->backend->get_changes($this->cm, new access($this->cm, 0), 0)['locked']);
        $this->assertSame(self::str('boardlocked'), $this->refused('write', ['collection' => 'notes', 'values' => ['t' => 'a']]));

        $this->setUser($teacher);
        $this->assertSame(self::str('activityclosed'), $this->refused('lock', ['locked' => false]));
        $this->assertSame(['seq' => 1, 'locked' => true], $this->ok('lock', ['locked' => true]));

        // Before the opening time too; once it is open, the board can be unlocked.
        $dates(time() + 100, 0);
        $this->assertSame(self::str('activityclosed'), $this->refused('lock', ['locked' => false]));
        $dates(time() - 1, 0);
        $this->assertSame(['seq' => 2, 'locked' => false], $this->ok('lock', ['locked' => false]));
        $this->setUser($student);
        $this->assertFalse($this->backend->get_init_data($this->cm, 'student')['locked']);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']]);
    }

    /**
     * Hiding an item whose author is 0, or has no submission, works without a count
     */
    public function test_hide_without_author(): void {
        global $DB;
        $outsider = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $orphan = boards::change($this->cm, 0, fn(board_change $change) => $change->save_item('notes', 'k1', ['t' => 'a'], 0));
        $other = boards::change($this->cm, 0, fn(board_change $change) => $change->save_item(
            'notes',
            'k2',
            ['t' => 'b'],
            (int)$outsider->id
        ));

        $this->setUser($teacher);
        $this->assertTrue($this->ok('hide', ['collection' => 'notes', 'id' => (int)$orphan->id])['hidden']);
        $this->assertTrue($this->ok('hide', ['collection' => 'notes', 'id' => (int)$other->id])['hidden']);
        $this->ok('unhide', ['collection' => 'notes', 'id' => (int)$orphan->id]);
        $this->assertSame(0, $DB->count_records('miniapp_submission', ['miniappid' => $this->cm->instance]));
    }

    /**
     * Clearing deletes the items of a collection in every state, and the counts stay
     */
    public function test_clear(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($student);
        $hidden = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']]);
        $deleted = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'b']]);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'c']]);
        $this->ok('delete', ['collection' => 'notes', 'id' => $deleted['id']]);
        $this->ok('write', ['collection' => 'secret', 'values' => ['t' => 'd']]);
        $this->setUser($teacher);
        $this->ok('hide', ['collection' => 'notes', 'id' => $hidden['id']]);
        $this->ok('lock', ['locked' => true]);

        $this->assertSame(['seq' => 8], $this->ok('clear', ['collection' => 'notes']));
        $this->assertSame(0, $DB->count_records('miniapp_item', ['miniappid' => $this->cm->instance, 'collection' => 'notes']));
        $this->assertSame(1, $DB->count_records('miniapp_item', ['miniappid' => $this->cm->instance, 'collection' => 'secret']));
        $this->assertSame(1, $this->hidden_count($student));
        $data = $DB->get_field('miniapp_submission', 'data', ['miniappid' => $this->cm->instance, 'userid' => $student->id]);
        $this->assertSame(3, participation::get_counts(submissions::decode($data), 'notes')['writes']);

        $this->setUser($student);
        $changes = $this->backend->get_changes($this->cm, new access($this->cm, 0), 6);
        $this->assertSame(['notes'], $changes['cleared']);
        $this->assertSame([], $this->ok('read', ['collection' => 'notes'])['items']);
    }

    /**
     * Hiding, showing again, locking, unlocking and clearing trigger events after the commit, with the board's group
     */
    public function test_events(): void {
        $this->create_activity(SEPARATEGROUPS);
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $groupid = (int)$group->id;
        $this->setUser($student);
        $note = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']], $groupid);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'b']], $groupid);

        $this->setUser($teacher);
        $sink = $this->redirectEvents();
        $this->refused('hide', ['collection' => 'notes', 'id' => $note['id'] + 100], $groupid);
        $this->ok('hide', ['collection' => 'notes', 'id' => $note['id']], $groupid);
        $this->ok('unhide', ['collection' => 'notes', 'id' => $note['id']], $groupid);
        $this->ok('hide', ['collection' => 'notes', 'author' => (int)$student->id], $groupid);
        $this->ok('hide', ['collection' => 'notes', 'author' => (int)$student->id], $groupid);
        $this->ok('lock', ['locked' => true], $groupid);
        $this->ok('lock', ['locked' => false], $groupid);
        $this->ok('clear', ['collection' => 'notes'], $groupid);
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame([
            \mod_miniapp\event\items_hidden::class,
            \mod_miniapp\event\items_shown::class,
            \mod_miniapp\event\items_hidden::class,
            \mod_miniapp\event\board_locked::class,
            \mod_miniapp\event\board_unlocked::class,
            \mod_miniapp\event\board_cleared::class,
        ], array_map(fn($event) => get_class($event), $events));
        $board = boards::get_board($this->cm->instance, $groupid);
        foreach ($events as $event) {
            $this->assertSame($groupid, $event->other['groupid']);
            $this->assertEquals($this->cm->context, $event->get_context());
            $this->assertSame((int)$teacher->id, (int)$event->userid);
            $this->assertNotEmpty($event->get_description());
            $this->assertNotEmpty($event->get_name());
        }
        $this->assertSame(
            ['groupid' => $groupid, 'count' => 1, 'collection' => 'notes', 'itemid' => $note['id']],
            $events[0]->other
        );
        $this->assertSame((int)$student->id, (int)$events[0]->relateduserid);
        $this->assertSame(['groupid' => $groupid, 'count' => 2, 'collection' => 'notes'], $events[2]->other);
        $this->assertSame((int)$student->id, (int)$events[2]->relateduserid);
        $this->assertSame((int)$board->id, (int)$events[3]->objectid);
        $this->assertSame(['groupid' => $groupid, 'collection' => 'notes'], $events[5]->other);
    }
}
