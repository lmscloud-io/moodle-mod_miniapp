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

use core_external\external_api;
use mod_miniapp\board_change;
use mod_miniapp\boards;
use mod_miniapp\constants;

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\realtime::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\external\subscribe::class)]
/**
 * Tests for the live updates: the pings of the changes, the channels of the boards and how the pages join them
 *
 * @covers     \miniappbackend_collaboration\backend
 * @covers     \miniappbackend_collaboration\realtime
 * @covers     \miniappbackend_collaboration\external\subscribe
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class live_test extends \advanced_testcase {
    /** @var string A configuration with one collection */
    const CONFIG = '{"collections": [{"id": "notes", "fields": {"t": {"type": "text"}}, "edit": "any", "visible": ["t"]}]}';

    /** @var string A push board: a field that only teachers read, files, the author and "mine" */
    const PUSH_CONFIG = '{"live": "push", "collections": [{"id": "notes", "fields": {"t": {"type": "text", "limit": 20000}, ' .
        '"secret": {"type": "text"}, "f": {"type": "file", "accept": ["*"]}}, "write": ["participants", "contributors"], ' .
        '"edit": "any", "preload": 10, "visible": ["t", "f", "author", "mine", "timecreated"]}]}';

    /** @var \stdClass */
    protected \stdClass $course;

    /** @var int[] the ids of groups A and B */
    protected array $groups;

    /**
     * Skips the tests on a site without tool_realtime; enables it with PHP polling, and creates a course with groups
     */
    protected function setUp(): void {
        parent::setUp();
        if (!\core_plugin_manager::instance()->get_plugin_info('tool_realtime')) {
            $this->markTestSkipped('tool_realtime is not installed');
        }
        $this->resetAfterTest();
        // A refused change rolls back its transaction.
        $this->preventResetByRollback();
        set_config('enabled', 'phppoll', 'tool_realtime');
        $this->course = $this->getDataGenerator()->create_course();
        foreach (['A', 'B'] as $name) {
            $this->groups[$name] = (int)$this->getDataGenerator()->create_group(['courseid' => $this->course->id])->id;
        }
    }

    /**
     * Creates the activity
     *
     * @param int $groupmode
     * @param string $config
     * @return \cm_info
     */
    protected function create_activity(int $groupmode, string $config = self::CONFIG): \cm_info {
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'content' => '<p>App</p>', 'backend' => 'collaboration', 'backendconfig' => $config, 'groupmode' => $groupmode]);
        return get_fast_modinfo($this->course)->get_cm($miniapp->cmid);
    }

    /**
     * The configuration with more top-level keys
     *
     * @param string $keys JSON of the keys, without braces
     * @return string
     */
    protected static function config(string $keys): string {
        return str_replace('{"collections"', '{' . $keys . ', "collections"', self::CONFIG);
    }

    /**
     * The events that the boards sent, which are then deleted
     *
     * @return array[] [group id, channel details, payload]
     */
    protected static function events(): array {
        global $DB;
        $events = $DB->get_records('realtimeplugin_phppoll', ['component' => realtime::COMPONENT], 'id');
        $DB->delete_records('realtimeplugin_phppoll', ['component' => realtime::COMPONENT]);
        return array_values(array_map(
            fn($event) => [(int)$event->itemid, $event->channeldetails, json_decode($event->payload, true)],
            $events
        ));
    }

    /**
     * Makes a call of the app as the current user
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param string $action
     * @param array $data
     * @return array the result or the error
     */
    protected static function call(\cm_info $cm, int $groupid, string $action, array $data): array {
        global $DB;
        $backend = backend::create($DB->get_record('miniapp', ['id' => $cm->instance]));
        return $backend->handle_calls($cm, constants::VIEW_STUDENT, [['action' => $action, 'data' => $data]], $groupid)[0];
    }

    /**
     * Calls a web service as the current user
     *
     * @param string $name
     * @param array $args
     * @return array the data, or the error code
     */
    protected static function call_external(string $name, array $args): array {
        $_POST['sesskey'] = sesskey();
        $response = external_api::call_external_function($name, $args);
        return $response['error'] ? ['exception' => $response['exception']->errorcode] : $response['data'];
    }

    /**
     * The answer of a sync for the current user
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param int $since
     * @return array
     */
    protected static function sync(\cm_info $cm, int $groupid, int $since): array {
        global $DB;
        $backend = backend::create($DB->get_record('miniapp', ['id' => $cm->instance]));
        return json_decode(json_encode($backend->sync($cm, new access($cm, $groupid), $since)), true);
    }

    /**
     * Each change of an open board pings its channel; a lock by hand is the last ping on the old channel, and neither
     * an unlock nor a change of a locked board is published
     */
    public function test_pings(): void {
        global $DB;
        $cm = $this->create_activity(NOGROUPS);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($student);
        $item = self::call($cm, 0, 'write', ['collection' => 'notes', 'values' => ['t' => 'a']])['result'];
        $this->assertSame([[0, '0-0-1-0-0', ['seq' => 1]]], self::events());

        $this->setUser($teacher);
        $this->assertSame(['seq' => 2, 'locked' => true], self::call($cm, 0, 'lock', ['locked' => true])['result']);
        $this->setUser($student);
        $error = self::call($cm, 0, 'write', ['collection' => 'notes', 'values' => ['t' => 'b']])['error'];
        $this->assertSame(get_string('boardlocked', 'miniappbackend_collaboration'), $error);
        $this->setUser($teacher);
        $this->assertArrayHasKey('result', self::call($cm, 0, 'hide', ['collection' => 'notes', 'id' => $item['id']]));
        $this->assertSame(['seq' => 4, 'locked' => false], self::call($cm, 0, 'lock', ['locked' => false])['result']);
        $this->assertSame([[0, '0-0-1-0-0', ['seq' => 2]]], self::events());

        // After the unlock, the board's new channel.
        $this->setUser($student);
        self::call($cm, 0, 'write', ['collection' => 'notes', 'values' => ['t' => 'c']]);
        $this->assertSame([[0, '0-2-1-0-0', ['seq' => 5]]], self::events());

        // With "live": "off", nothing.
        $DB->set_field('miniapp', 'backendconfig', self::config('"live": "off"'), ['id' => $cm->instance]);
        self::call($cm, 0, 'write', ['collection' => 'notes', 'values' => ['t' => 'd']]);
        $this->assertSame([], self::events());
    }

    /**
     * With "live": "sync", the calls of one request ping each channel once, with the last number
     */
    public function test_pings_of_a_request(): void {
        global $DB;
        $cm = $this->create_activity(NOGROUPS);
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $backend = backend::create($DB->get_record('miniapp', ['id' => $cm->instance]));
        $write = fn($text) => ['action' => 'write', 'data' => ['collection' => 'notes', 'values' => ['t' => $text]]];
        $backend->handle_calls($cm, constants::VIEW_STUDENT, [$write('a'), $write('b')], 0);
        $this->assertSame([[0, '0-0-1-0-0', ['seq' => 2]]], self::events());
    }

    /**
     * With "live": "push", each change publishes what every user reads of it: the fields of "preloadfields", users as
     * ids, and markers, without names, "mine", file keys or what only teachers read, also when a teacher writes
     */
    public function test_push(): void {
        global $DB;
        $cm = $this->create_activity(NOGROUPS, self::PUSH_CONFIG);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $channel = '0-0-1-0-0';
        $this->setUser($student);
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => \context_user::instance($student->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid, 'filepath' => '/',
            'filename' => 'a.txt', 'userid' => $student->id, 'source' => 'mod_miniapp/' . $cm->id], 'abc');
        $values = ['t' => 'hello', 'secret' => 'only teachers', 'f' => [['draftid' => $draftid, 'filename' => 'a.txt']]];
        $item = self::call($cm, 0, 'write', ['collection' => 'notes', 'values' => $values])['result'];
        $events = self::events();
        $this->assertCount(1, $events);
        [$groupid, $details, $payload] = $events[0];
        $this->assertSame([0, $channel], [$groupid, $details]);
        $this->assertEqualsWithDelta(7200, $payload['timer'], 2);
        $file = ['filename' => 'a.txt', 'filesize' => 3, 'mimetype' => 'text/plain',
            'url' => '@@FILEURL@@/item/' . $item['id'] . '/a.txt'];
        $pushed = ['id' => $item['id'], 'seq' => 1, 'values' => ['t' => 'hello', 'f' => [$file]],
            'author' => (int)$student->id, 'timecreated' => $item['timecreated']];
        $this->assertSame(['seq' => 1, 'items' => ['notes' => [$pushed]], 'deleted' => [], 'cleared' => [],
            'locked' => false], array_diff_key($payload, ['timer' => 1]));
        $json = json_encode($payload);
        $this->assertStringNotContainsString(\mod_miniapp\app_files::get_key($cm), $json);
        $this->assertStringNotContainsString(fullname($student), $json);

        // A teacher's write has no more than a student's.
        $this->setUser($teacher);
        self::call($cm, 0, 'write', ['collection' => 'notes', 'id' => $item['id'],
            'values' => ['t' => 'edited', 'secret' => 'teachers again']]);
        $payload = self::events()[0][2];
        $this->assertSame(['t' => 'edited', 'f' => $pushed['values']['f']], $payload['items']['notes'][0]['values']);
        $this->assertSame((int)$teacher->id, $payload['items']['notes'][0]['author']);
        $this->assertStringNotContainsString('teachers again', json_encode($payload));
        $this->assertStringNotContainsString(fullname($teacher), json_encode($payload));

        // The changes of a request come in one event, in their order.
        $this->setUser($student);
        $backend = backend::create($DB->get_record('miniapp', ['id' => $cm->instance]));
        $write = fn($text) => ['action' => 'write', 'data' => ['collection' => 'notes', 'values' => ['t' => $text]]];
        $results = $backend->handle_calls($cm, constants::VIEW_STUDENT, [$write('a'), $write('b')], 0);
        $events = self::events();
        $this->assertCount(1, $events);
        $this->assertSame([3, 4], array_column($events[0][2]['changes'], 'seq'));
        $this->assertSame([['t' => 'a'], ['t' => 'b']], array_map(
            fn($change) => $change['items']['notes'][0]['values'],
            $events[0][2]['changes']
        ));

        // Deleted and hidden items are markers, without who deleted or hid them.
        self::call($cm, 0, 'delete', ['collection' => 'notes', 'id' => $results[0]['result']['id']]);
        $this->assertSame(['notes' => [['id' => $results[0]['result']['id'], 'seq' => 5, 'deleted' => true,
            'hidden' => false]]], self::events()[0][2]['deleted']);
        $this->setUser($teacher);
        self::call($cm, 0, 'hide', ['collection' => 'notes', 'id' => $results[1]['result']['id']]);
        $this->assertSame(['notes' => [['id' => $results[1]['result']['id'], 'seq' => 6, 'deleted' => true,
            'hidden' => true]]], self::events()[0][2]['deleted']);

        // An event larger than PUSH_MAX_SIZE is only the last number, also when its changes are smaller.
        $this->setUser($student);
        self::call($cm, 0, 'write', ['collection' => 'notes', 'values' => ['t' => str_repeat('x', 17000)]]);
        $this->assertSame([[0, $channel, ['seq' => 7]]], self::events());
        $backend->handle_calls($cm, constants::VIEW_STUDENT, [$write(str_repeat('y', 9000)), $write(str_repeat('z', 9000))], 0);
        $this->assertSame([[0, $channel, ['seq' => 9]]], self::events());

        // A clear, then the lock, the last event on the channel.
        $this->setUser($teacher);
        self::call($cm, 0, 'clear', ['collection' => 'notes']);
        $this->assertSame([[0, $channel, ['seq' => 10, 'items' => [], 'deleted' => [], 'cleared' => ['notes'],
            'locked' => false, 'timer' => $payload['timer']]]], array_map(
                fn($event) => [$event[0], $event[1], array_replace($event[2], ['timer' => $payload['timer']])],
                self::events()
            ));
        self::call($cm, 0, 'lock', ['locked' => true]);
        $this->assertSame([[0, $channel, ['seq' => 11, 'items' => [], 'deleted' => [], 'cleared' => [], 'locked' => true,
            'timer' => null]]], self::events());
    }

    /**
     * Every sync answer of a push board has the URL that fills the placeholders of files, with the key of the user
     */
    public function test_push_state(): void {
        $cm = $this->create_activity(NOGROUPS, self::PUSH_CONFIG);
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $sync = self::sync($cm, 0, 0);
        $this->assertTrue($sync['push']);
        $key = \mod_miniapp\app_files::get_key($cm);
        $this->assertSame(
            \moodle_url::make_file_url('/mod/miniapp/file.php', '/' . $cm->id . '/' . $key)->out(false),
            $sync['fileurl']
        );
    }

    /**
     * Every sync answer has the board's state: the lock, whether the page can update by itself, the channel and the
     * timer of the clock
     */
    public function test_sync_state(): void {
        global $DB;
        $cm = $this->create_activity(SEPARATEGROUPS, self::config('"autolock": 600'));
        $groupa = $this->groups['A'];
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa, 'userid' => $student->id]);
        $this->setUser($student);

        // Autolock counts from the first change.
        $sync = self::sync($cm, $groupa, 0);
        $this->assertSame([false, true, '0-0-1-1-0', null], [$sync['locked'], $sync['live'], $sync['channel'], $sync['timer']]);
        self::call($cm, $groupa, 'write', ['collection' => 'notes', 'values' => ['t' => 'a']]);
        $sync = self::sync($cm, $groupa, 1);
        $this->assertSame([false, true, '0-0-1-1-0'], [$sync['locked'], $sync['live'], $sync['channel']]);
        $this->assertEqualsWithDelta(600, $sync['timer'], 2);

        // Once it locks the board, the board takes no writes, the page cannot update by itself, and the clock stops.
        $DB->set_field('miniapp_board', 'timeopened', time() - 600, ['miniappid' => $cm->instance]);
        $error = self::call($cm, $groupa, 'write', ['collection' => 'notes', 'values' => ['t' => 'b']])['error'];
        $this->assertSame(get_string('boardlocked', 'miniappbackend_collaboration'), $error);
        $this->assertSame([true, false, null], array_values(array_intersect_key(
            self::sync($cm, $groupa, 1),
            ['locked' => 1, 'live' => 1, 'timer' => 1]
        )));

        // A teacher unlocks it by hand, and autolock counts from then.
        $this->setAdminUser();
        $this->assertSame(['seq' => 2, 'locked' => false], self::call($cm, $groupa, 'lock', ['locked' => false])['result']);
        $sync = self::sync($cm, $groupa, 2);
        $this->assertSame([false, true, '0-1-1-1-0'], [$sync['locked'], $sync['live'], $sync['channel']]);
        $this->assertEqualsWithDelta(600, $sync['timer'], 2);
    }

    /**
     * The web service registers the board's current channel for the page, while the page can update by itself
     */
    public function test_subscribe(): void {
        global $SESSION;
        $cm = $this->create_activity(SEPARATEGROUPS);
        $groupa = $this->groups['A'];
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa, 'userid' => $student->id]);
        $this->setUser($student);
        $subscribe = fn(int $groupid) => self::call_external(
            'miniappbackend_collaboration_subscribe',
            ['cmid' => $cm->id, 'groupid' => $groupid]
        );

        $result = $subscribe($groupa);
        $hash = (new realtime())->channel($cm, $groupa, '0-0-1-1-0')->get_hash();
        $this->assertSame(['0-0-1-1-0', $hash], [$result['channel'], $result['hash']]);
        $subscription = json_decode($result['subscription'], true);
        $this->assertSame(
            ['realtimeplugin_phppoll/realtime', $hash],
            [$subscription['module'], $subscription['subscribe'][0]]
        );
        $this->assertArrayHasKey($hash, $SESSION->realtimephppollchannels);

        // Not the board of another group; nothing on a locked board, or without a plugin of tool_realtime.
        $this->assertSame(['exception' => 'noboardaccess'], $subscribe($this->groups['B']));
        boards::change($cm, $groupa, fn(board_change $change) => $change->set_locked(true));
        $this->assertSame(['channel' => '0-1-1-1-0', 'hash' => null, 'subscription' => 'null'], $subscribe($groupa));
        boards::change($cm, $groupa, fn(board_change $change) => $change->set_locked(false));
        set_config('enabled', '', 'tool_realtime');
        $this->assertSame(['channel' => '0-2-1-1-0', 'hash' => null, 'subscription' => 'null'], $subscribe($groupa));
    }

    /**
     * When the channels move, the old channel of every open board gets an event without a number, also the channel of
     * a board without a row
     */
    public function test_channels_moved(): void {
        global $DB;
        $cm = $this->create_activity(SEPARATEGROUPS);
        ['A' => $groupa, 'B' => $groupb] = $this->groups;
        boards::change($cm, $groupa, fn(board_change $change) => $change->save_item('notes', 'k', ['t' => 'a'], 0));
        $record = fn() => $DB->get_record('miniapp', ['id' => $cm->instance]);

        boards::move_channels($cm, $record());
        $this->assertEqualsCanonicalizing([[$groupa, '0-0-1-1-0', []], [$groupb, '0-0-1-1-0', []]], self::events());

        // A locked board has no open pages.
        boards::change($cm, $groupa, fn(board_change $change) => $change->set_locked(true));
        boards::move_channels($cm, $record());
        $this->assertSame([[$groupb, '1-0-1-1-0', []]], self::events());

        // With "live": "off", nothing.
        $DB->set_field('miniapp', 'backendconfig', self::config('"live": "off"'), ['id' => $cm->instance]);
        boards::move_channels($cm, $record());
        $this->assertSame([], self::events());
    }

    /**
     * A change of "live" or "autolock" moves the channels; another change of the configuration does not
     */
    public function test_config_moves_channels(): void {
        global $DB;
        $cm = $this->create_activity(NOGROUPS);
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
        $update = function (string $config) use ($cm, $DB): int {
            $result = self::call_external('mod_miniapp_update_module', ['cmid' => $cm->id, 'backend' => 'collaboration',
                'backendconfig' => $config]);
            $this->assertArrayNotHasKey('exception', $result);
            return (int)$DB->get_field('miniapp', 'channelversion', ['id' => $cm->instance]);
        };

        $this->assertSame(0, $update(str_replace('"edit": "any"', '"edit": "own"', self::CONFIG)));
        $this->assertSame([], self::events());
        $this->assertSame(1, $update(self::config('"autolock": 600')));
        $this->assertSame([[0, '0-0-1-0-0', []]], self::events());
        $this->assertSame(2, $update(self::config('"autolock": 600, "live": "off"')));
        $this->assertSame([[0, '1-0-1-0-0', []]], self::events());
        $this->assertSame(2, $update(self::config('"live": "off", "autolock": 600')));
    }

    /**
     * The backend changes channels only within itself
     */
    public function test_changes_channels(): void {
        $backend = backend::create((object)['backend' => 'collaboration']);
        $record = fn(string $backend, string $config) => (object)['backend' => $backend, 'backendconfig' => $config];
        $this->assertFalse($backend->changes_channels(
            $record('collaboration', self::CONFIG),
            $record('collaboration', self::CONFIG)
        ));
        $this->assertTrue($backend->changes_channels(
            $record('collaboration', self::CONFIG),
            $record('collaboration', self::config('"live": "off"'))
        ));
        $this->assertFalse($backend->changes_channels(
            $record('questionnaire', '{}'),
            $record('collaboration', self::config('"live": "off"'))
        ));
        $this->assertFalse($backend->changes_channels(
            $record('collaboration', '{bad'),
            $record('collaboration', self::config('"live": "off"'))
        ));
    }
}
