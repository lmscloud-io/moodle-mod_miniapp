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
use mod_miniapp\constants;

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\access::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
/**
 * Tests for the boards that a user can open, and what the user can do on them
 *
 * @covers     \miniappbackend_collaboration\access
 * @covers     \miniappbackend_collaboration\backend
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class access_test extends \advanced_testcase {
    /** @var string A configuration with a collection for each way of writing */
    const CONFIG = '{"collections": [
        {"id": "notes", "fields": {"t": {"type": "text"}}, "visible": ["t"]},
        {"id": "news", "fields": {"t": {"type": "text"}}, "write": ["contributors"], "visible": ["t"]},
        {"id": "chat", "fields": {"t": {"type": "text"}}, "write": ["participants", "contributors"], "visible": ["t"]}
    ]}';

    /** @var \stdClass */
    protected \stdClass $course;

    /** @var \stdClass[] groups A and B */
    protected array $groups;

    /**
     * Enables tool_realtime with PHP polling, and creates a course with groups A and B
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 'phppoll', 'tool_realtime');
        $this->course = $this->getDataGenerator()->create_course();
        foreach (['A', 'B'] as $name) {
            $this->groups[$name] = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => $name]);
        }
    }

    /**
     * Creates an activity
     *
     * @param int $groupmode
     * @return \cm_info
     */
    protected function create_activity(int $groupmode): \cm_info {
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'content' => '<p>App</p>', 'backend' => 'collaboration', 'backendconfig' => self::CONFIG,
            'groupmode' => $groupmode]);
        return get_fast_modinfo($this->course)->get_cm($miniapp->cmid);
    }

    /**
     * Enrols a user, in the groups with these names
     *
     * @param string $role
     * @param string[] $groups
     * @return \stdClass
     */
    protected function create_user(string $role, array $groups = []): \stdClass {
        $user = $this->getDataGenerator()->create_and_enrol($this->course, $role);
        foreach ($groups as $name) {
            $this->getDataGenerator()->create_group_member(['groupid' => $this->groups[$name]->id, 'userid' => $user->id]);
        }
        return $user;
    }

    /**
     * Logs a user in with a new session, which has no selected group
     *
     * @param \stdClass $user
     */
    protected function login(\stdClass $user): void {
        global $SESSION;
        $this->setUser($user);
        $SESSION = new \stdClass();
    }

    /**
     * The message of the exception that a callback throws
     *
     * @param callable $callback
     * @return string|null null if it throws nothing
     */
    protected static function get_error(callable $callback): ?string {
        try {
            $callback();
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
        return null;
    }

    /**
     * The group of the page, and whether it has a board
     */
    public function test_page_group(): void {
        $backend = backend::create((object)['backend' => 'collaboration']);
        $cm = $this->create_activity(NOGROUPS);
        $this->login($this->create_user('student'));
        $this->assertSame(0, $backend->get_page_group($cm));
        $this->assertTrue(access::has_board($cm, 0));
        $this->assertFalse(access::is_without_group($cm));

        $cm = $this->create_activity(SEPARATEGROUPS);
        $student = $this->create_user('student', ['B']);
        $teacher = $this->create_user('editingteacher');
        $nogroup = $this->create_user('student');
        $this->login($student);
        $this->assertSame((int)$this->groups['B']->id, $backend->get_page_group($cm));
        $this->assertTrue(access::has_board($cm, $this->groups['B']->id));
        $this->assertFalse(access::is_without_group($cm));
        // The teacher sees "All participants" first: a page without a board.
        $this->login($teacher);
        $this->assertSame(0, $backend->get_page_group($cm));
        $this->assertFalse(access::has_board($cm, 0));
        $this->assertFalse(access::is_without_group($cm));
        $_GET['group'] = $this->groups['A']->id;
        $this->assertSame((int)$this->groups['A']->id, $backend->get_page_group($cm));
        unset($_GET['group']);
        $this->login($nogroup);
        $this->assertSame(0, $backend->get_page_group($cm));
        $this->assertFalse(access::has_board($cm, 0));
        $this->assertTrue(access::is_without_group($cm));
        // A group without participation does not count.
        $other = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'participation' => 0]);
        $this->getDataGenerator()->create_group_member(['groupid' => $other->id, 'userid' => $nogroup->id]);
        $this->login($nogroup);
        $this->assertSame(0, $backend->get_page_group($cm));
        $this->assertTrue(access::is_without_group($cm));

        // With visible groups, a student in no group reads the board of a group, and still has no group.
        $cm = $this->create_activity(VISIBLEGROUPS);
        $this->login($nogroup);
        $this->assertSame((int)$this->groups['A']->id, $backend->get_page_group($cm));
        $this->assertTrue(access::has_board($cm, $this->groups['A']->id));
        $this->assertTrue(access::is_without_group($cm));
    }

    /**
     * The boards that a user can open
     */
    public function test_open_board(): void {
        $student = $this->create_user('student', ['A']);
        $teacher = $this->create_user('teacher');
        $editingteacher = $this->create_user('editingteacher');
        $groupa = (int)$this->groups['A']->id;
        $groupb = (int)$this->groups['B']->id;

        $cm = $this->create_activity(NOGROUPS);
        $this->login($student);
        $this->assertSame(0, (new access($cm, 0))->groupid);
        $this->assertSame('noboardaccess', self::get_error(fn() => new access($cm, $groupa)));

        $cm = $this->create_activity(SEPARATEGROUPS);
        $this->assertSame($groupa, (new access($cm, $groupa))->groupid);
        $this->assertTrue((new access($cm, $groupa))->is_participant());
        $this->assertSame('noboardaccess', self::get_error(fn() => new access($cm, $groupb)));
        $this->assertSame('noboardaccess', self::get_error(fn() => new access($cm, 0)));
        // A user in no group needs moodle/site:accessallgroups, which the non-editing teacher does not have.
        $this->login($teacher);
        $this->assertSame('noboardaccess', self::get_error(fn() => new access($cm, $groupb)));
        $this->login($editingteacher);
        $this->assertSame($groupb, (new access($cm, $groupb))->groupid);
        $this->assertSame('noboardaccess', self::get_error(fn() => new access($cm, 0)));

        $cm = $this->create_activity(VISIBLEGROUPS);
        $this->login($student);
        $this->assertTrue((new access($cm, $groupa))->is_participant());
        $this->assertFalse((new access($cm, $groupb))->is_participant());
        $this->assertSame('noboardaccess', self::get_error(fn() => new access($cm, 0)));

        // A grouping limits the groups.
        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $groupa]);
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'backend' => 'collaboration', 'backendconfig' => self::CONFIG, 'groupmode' => VISIBLEGROUPS,
            'groupingid' => $grouping->id]);
        $cm = get_fast_modinfo($this->course)->get_cm($miniapp->cmid);
        $this->assertSame($groupa, (new access($cm, $groupa))->groupid);
        $this->assertSame('noboardaccess', self::get_error(fn() => new access($cm, $groupb)));
    }

    /**
     * A call acts on the board of the page, whatever group the session selected later
     */
    public function test_session_group_ignored(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/miniapp/backend/collaboration/tests/fixtures/testable_backend.php');
        $student = $this->create_user('student', ['A', 'B']);
        $teacher = $this->create_user('editingteacher');
        $cm = $this->create_activity(SEPARATEGROUPS);
        $backend = new testable_backend((object)['backend' => 'collaboration', 'backendconfig' => self::CONFIG]);
        $groupa = (int)$this->groups['A']->id;
        $groupb = (int)$this->groups['B']->id;
        $call = fn(int $groupid) => $backend->handle_calls(
            $cm,
            constants::VIEW_STUDENT,
            [['action' => 'read', 'data' => []]],
            $groupid
        )[0];

        $this->login($student);
        $_GET['group'] = $groupa;
        $this->assertSame($groupa, $backend->get_page_group($cm));
        // Another tab selects the other group.
        $_GET['group'] = $groupb;
        $this->assertSame($groupb, (int)groups_get_activity_group($cm, true));
        unset($_GET['group']);
        $this->assertSame(['result' => ['groupid' => $groupa]], $call($groupa));

        // The teacher's other tab selects "All participants", where there is no board.
        $this->login($teacher);
        $_GET['group'] = $groupa;
        $this->assertSame($groupa, $backend->get_page_group($cm));
        $_GET['group'] = 0;
        $this->assertSame(0, (int)groups_get_activity_group($cm, true));
        unset($_GET['group']);
        $this->assertSame(['result' => ['groupid' => $groupa]], $call($groupa));
        $this->assertSame(['error' => get_string('noboard', 'miniappbackend_collaboration'), 'code' => 'notallowed'], $call(0));

        // Two calls build one access; a board that the user cannot open refuses every call on it.
        $other = $this->create_user('student', ['B']);
        $this->login($other);
        $calls = [['action' => 'read', 'data' => []], ['action' => 'write', 'data' => []]];
        $error = ['error' => get_string('noboardaccess', 'miniappbackend_collaboration'), 'code' => 'notallowed'];
        $this->assertSame([$error, $error], $backend->handle_calls($cm, constants::VIEW_STUDENT, $calls, $groupa));
    }

    /**
     * Participants, contributors, moderators and the users who lock and clear
     */
    public function test_roles(): void {
        global $DB;
        $cm = $this->create_activity(NOGROUPS);
        $collections = config::parse(self::CONFIG)->collections;
        $can = function (access $access) use ($collections): array {
            return [
                'participant' => $access->is_participant(),
                'contributor' => $access->is_contributor(),
                'write' => array_keys(array_filter($collections, fn($collection) => $access->can_write($collection))),
                'hide' => $access->can_hide(),
                'lock' => $access->can_lock(),
                'clear' => $access->can_clear(),
                'viewall' => $access->can_view_all(),
            ];
        };
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student']);

        $this->login($this->create_user('student'));
        $this->assertSame(['participant' => true, 'contributor' => false, 'write' => ['notes', 'chat'], 'hide' => false,
            'lock' => false, 'clear' => false, 'viewall' => false], $can(new access($cm, 0)));
        $this->login($this->create_user('teacher'));
        $this->assertSame(['participant' => false, 'contributor' => true, 'write' => ['news', 'chat'], 'hide' => true,
            'lock' => true, 'clear' => false, 'viewall' => true], $can(new access($cm, 0)));
        $this->login($this->create_user('editingteacher'));
        $this->assertTrue((new access($cm, 0))->can_clear());
        $this->setGuestUser();
        $this->assertSame(['participant' => false, 'contributor' => false, 'write' => [], 'hide' => false,
            'lock' => false, 'clear' => false, 'viewall' => false], $can(new access($cm, 0)));

        // A student who contributes writes where either may; a student moderator hides and does not lock.
        assign_capability('mod/miniapp:contribute', CAP_ALLOW, $studentrole, $cm->context->id);
        assign_capability('mod/miniapp:hidesubmissions', CAP_ALLOW, $studentrole, $cm->context->id);
        $this->login($this->create_user('student'));
        $this->assertSame(['participant' => true, 'contributor' => true, 'write' => ['notes', 'news', 'chat'],
            'hide' => true, 'lock' => false, 'clear' => false, 'viewall' => false], $can(new access($cm, 0)));
    }

    /**
     * The options of the page module: the board's number and state, and the channel that the page is subscribed to
     */
    public function test_options(): void {
        global $DB, $SESSION;
        $cm = $this->create_activity(SEPARATEGROUPS);
        $backend = backend::create($DB->get_record('miniapp', ['id' => $cm->instance]));
        $groupa = (int)$this->groups['A']->id;
        boards::change($cm, $groupa, fn(board_change $change) => $change->save_item('notes', 'k', ['t' => 'a'], 0));
        $student = $this->create_user('student', ['A']);
        $channel = '0-0-1-' . SEPARATEGROUPS . '-0';
        $hash = (new realtime())->channel($cm, $groupa, $channel)->get_hash();

        $boardid = (int)$DB->get_field('miniapp_board', 'id', ['miniappid' => $cm->instance, 'groupid' => $groupa]);
        $user = fn($userid, $viewall) => ['userid' => (int)$userid, 'viewall' => $viewall, 'mine' => []];

        $this->login($student);
        $this->assertSame(['seq' => 1, 'noboard' => false, 'locked' => false, 'live' => true, 'push' => false,
            'channel' => $channel, 'timer' => null, 'board' => $boardid, 'fileurl' => null, 'hash' => $hash]
            + $user($student->id, false), $backend->get_page_module_options($cm, constants::VIEW_STUDENT));
        $this->assertArrayHasKey($hash, $SESSION->realtimephppollchannels);

        // A locked board has a new channel, and the page does not subscribe.
        boards::change($cm, $groupa, fn(board_change $change) => $change->set_locked(true));
        $this->login($student);
        $this->assertSame(
            ['seq' => 2, 'noboard' => false, 'locked' => true, 'live' => false, 'push' => false,
            'channel' => '0-1-1-' . SEPARATEGROUPS . '-0', 'timer' => null, 'board' => $boardid, 'fileurl' => null,
            'hash' => null] + $user($student->id, false),
            $backend->get_page_module_options($cm, constants::VIEW_STUDENT)
        );
        $this->assertFalse(isset($SESSION->realtimephppollchannels));

        // A page without a board: no number and no subscription.
        $noboard = ['seq' => 0, 'noboard' => true, 'locked' => false, 'live' => false, 'push' => false, 'channel' => null,
            'timer' => null, 'board' => null, 'fileurl' => null, 'hash' => null];
        $teacher = $this->create_user('editingteacher');
        $this->login($teacher);
        $this->assertSame($noboard + $user($teacher->id, true), $backend->get_page_module_options($cm, constants::VIEW_TEACHER));
        $this->assertFalse(isset($SESSION->realtimephppollchannels));
        $other = $this->create_user('student');
        $this->login($other);
        $this->assertSame($noboard + $user($other->id, false), $backend->get_page_module_options($cm, constants::VIEW_STUDENT));
        $this->assertFalse(isset($SESSION->realtimephppollchannels));

        // A guest reads the board and gets no updates, unless tool_realtime allows guests.
        $cm = $this->create_activity(NOGROUPS);
        $backend = backend::create($DB->get_record('miniapp', ['id' => $cm->instance]));
        $this->setGuestUser();
        $this->assertFalse($backend->get_page_module_options($cm, constants::VIEW_STUDENT)['live']);
        set_config('allowguests', 1, 'tool_realtime');
        $this->assertTrue($backend->get_page_module_options($cm, constants::VIEW_STUDENT)['live']);

        // With "live": "off", or without a plugin of tool_realtime, nothing updates.
        $this->login($student);
        $DB->set_field(
            'miniapp',
            'backendconfig',
            str_replace('{"collections"', '{"live": "off", "collections"', self::CONFIG),
            ['id' => $cm->instance]
        );
        $off = backend::create($DB->get_record('miniapp', ['id' => $cm->instance]));
        $this->assertFalse($off->get_page_module_options($cm, constants::VIEW_STUDENT)['live']);
        $this->assertFalse($off->get_init_data($cm, constants::VIEW_STUDENT)['live']);
        set_config('enabled', '', 'tool_realtime');
        $this->assertFalse($backend->get_page_module_options($cm, constants::VIEW_STUDENT)['live']);
        $this->assertFalse(isset($SESSION->realtimephppollchannels));
    }

    /**
     * The flags of the initial data: what the user can do, the lock, the updates and the group
     */
    public function test_init_flags(): void {
        global $DB;
        $cm = $this->create_activity(SEPARATEGROUPS);
        $backend = backend::create($DB->get_record('miniapp', ['id' => $cm->instance]));
        $groupa = (int)$this->groups['A']->id;
        boards::change($cm, $groupa, fn(board_change $change) => $change->set_locked(true));

        $this->login($this->create_user('student', ['A']));
        $data = $backend->get_init_data($cm, constants::VIEW_STUDENT);
        $this->assertSame(['participate' => true, 'contribute' => false, 'write' => ['notes', 'chat'], 'hide' => false,
            'lock' => false, 'clear' => false, 'viewall' => false], $data['can']);
        // A locked board does not update by itself.
        $this->assertSame([true, false, false, false], [$data['locked'], $data['live'], $data['nogroup'], $data['noboard']]);

        $this->login($this->create_user('student'));
        $data = $backend->get_init_data($cm, constants::VIEW_STUDENT);
        $this->assertSame(['participate' => false, 'contribute' => false, 'write' => [], 'hide' => false,
            'lock' => false, 'clear' => false, 'viewall' => false], $data['can']);
        $this->assertSame([false, false, true, true], [$data['locked'], $data['live'], $data['nogroup'], $data['noboard']]);

        $this->login($this->create_user('editingteacher'));
        $data = $backend->get_init_data($cm, constants::VIEW_TEACHER);
        $this->assertSame(['participate' => false, 'contribute' => false, 'write' => [], 'hide' => false,
            'lock' => false, 'clear' => false, 'viewall' => true], $data['can']);
        $this->assertSame([false, false, false, true], [$data['locked'], $data['live'], $data['nogroup'], $data['noboard']]);
    }
}
