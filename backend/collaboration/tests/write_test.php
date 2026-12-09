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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/miniapp/backend/collaboration/tests/fixtures/board_calls.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
/**
 * Tests for the calls write, delete and read, the participation in the submission and the pings
 *
 * @covers     \miniappbackend_collaboration\backend
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class write_test extends \advanced_testcase {
    use board_calls;

    /** @var string The collections of the tests */
    const CONFIG = '{"collections": [
        {"id": "notes", "fields": {"t": {"type": "text"}, "n": {"type": "int"}}, "write": ["participants", "contributors"],
         "maxitems": 3, "visible": ["t", "n", "author", "creator"]},
        {"id": "pixels", "key": ["x"], "fields": {"x": {"type": "int"}, "c": {"type": "choice", "options": ["red", "blue"]}},
         "edit": "any", "delete": "any", "visible": ["x", "c", "author", "creator"]},
        {"id": "fixed", "fields": {"t": {"type": "text"}}, "edit": "none", "delete": "none", "visible": ["t"],
         "ratelimit": {"count": 2, "seconds": 60}},
        {"id": "news", "fields": {"t": {"type": "text"}}, "write": ["contributors"], "visible": ["t"]}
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
        set_config('enabled', 'phppoll', 'tool_realtime');
        $this->course = $this->getDataGenerator()->create_course();
        [$this->cm, $this->backend] = $this->create_activity(NOGROUPS);
    }

    /**
     * Creates an activity with the collections of the tests and a grade of 100 points
     *
     * @param int $groupmode
     * @return array the course module and the backend
     */
    protected function create_activity(int $groupmode): array {
        global $DB;
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'backend' => 'collaboration', 'backendconfig' => self::CONFIG, 'groupmode' => $groupmode, 'grade' => 100]);
        $cm = get_fast_modinfo($this->course)->get_cm($miniapp->cmid);
        return [$cm, backend::create($DB->get_record('miniapp', ['id' => $miniapp->id]))];
    }

    /**
     * Who may change and delete what, and replacing an item by its key
     */
    public function test_write_rules(): void {
        $this->preventResetByRollback();
        $student1 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');

        $this->setUser($student1);
        $note = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'one', 'n' => 1]]);
        $this->assertSame(
            [1, ['t' => 'one', 'n' => 1], true, (int)$student1->id],
            [$note['seq'], $note['values'], $note['mine'], $note['author']['id']]
        );
        // A change keeps the fields left out, and null removes a value.
        $note = $this->ok('write', ['collection' => 'notes', 'id' => $note['id'], 'values' => ['n' => 2]]);
        $this->assertSame([2, ['t' => 'one', 'n' => 2]], [$note['seq'], $note['values']]);
        $note = $this->ok('write', ['collection' => 'notes', 'id' => $note['id'], 'values' => ['t' => null]]);
        $this->assertSame(['n' => 2], $note['values']);

        // Rule "own": only the creator changes and deletes.
        $this->setUser($student2);
        $this->assertSame(self::str('noedit'), $this->refused('write', ['collection' => 'notes', 'id' => $note['id'],
            'values' => ['n' => 3]]));
        $this->assertSame(self::str('nodelete'), $this->refused('delete', ['collection' => 'notes', 'id' => $note['id']]));

        // Rule "any": another student repaints the pixel and deletes it; the creator stays.
        $this->setUser($student1);
        $pixel = $this->ok('write', ['collection' => 'pixels', 'values' => ['x' => 1, 'c' => 'red']]);
        $this->setUser($student2);
        $repainted = $this->ok('write', ['collection' => 'pixels', 'values' => ['x' => 1, 'c' => 'blue']]);
        $this->assertSame(
            [$pixel['id'], (int)$student1->id, (int)$student2->id, false],
            [$repainted['id'], $repainted['creator']['id'], $repainted['author']['id'], $repainted['mine']]
        );
        $deleted = $this->ok('delete', ['collection' => 'pixels', 'id' => $pixel['id']]);
        $this->assertSame(
            ['id' => $pixel['id'], 'collection' => 'pixels', 'seq' => 6, 'deleted' => true, 'hidden' => false],
            $deleted
        );
        $this->assertSame(self::str('itemnotfound'), $this->refused('write', ['collection' => 'pixels', 'id' => $pixel['id'],
            'values' => ['c' => 'red']]));
        // Writing the key of the deleted pixel makes a new item in its place, created by its writer.
        $this->setUser($student1);
        $again = $this->ok('write', ['collection' => 'pixels', 'values' => ['x' => 1, 'c' => 'red']]);
        $this->assertSame([$pixel['id'], (int)$student1->id, true], [$again['id'], $again['creator']['id'], $again['mine']]);
        // A change by id cannot change the key.
        $this->assertSame(self::str('keychange'), $this->refused('write', ['collection' => 'pixels', 'id' => $pixel['id'],
            'values' => ['x' => 2]]));

        // Rule "none": nobody changes or deletes, not even the creator.
        $fixed = $this->ok('write', ['collection' => 'fixed', 'values' => ['t' => 'a']]);
        $this->assertSame(self::str('noedit'), $this->refused('write', ['collection' => 'fixed', 'id' => $fixed['id'],
            'values' => ['t' => 'b']]));
        $this->assertSame(self::str('nodelete'), $this->refused('delete', ['collection' => 'fixed', 'id' => $fixed['id']]));

        // The creator deletes their note; the item of another collection is not found by its id.
        $this->assertSame(self::str('itemnotfound'), $this->refused('delete', ['collection' => 'fixed', 'id' => $note['id']]));
        $this->assertTrue($this->ok('delete', ['collection' => 'notes', 'id' => $note['id']])['deleted']);

        // Rule "write": a collection of contributors.
        $this->assertSame(self::str('nowrite', 'news'), $this->refused('write', ['collection' => 'news', 'values' => []]));
        $this->setUser($teacher);
        $this->assertSame(['t' => 'Hello'], $this->ok('write', ['collection' => 'news', 'values' => ['t' => 'Hello']])['values']);

        // Calls that are not valid.
        $this->assertSame(self::str('unknowncollection', 'nothere'), $this->refused('write', ['collection' => 'nothere',
            'values' => []]));
        $this->assertSame(self::str('invalidcall', 'write'), $this->refused('write', ['values' => []]));
        $this->assertSame(self::str('invalidcall', 'delete'), $this->refused('delete', ['collection' => 'notes']));
        $this->assertSame('Field "n": expected a whole number', $this->refused('write', ['collection' => 'notes',
            'values' => ['n' => 'x']]));
    }

    /**
     * A write with the sequence number of the item fails when someone else changed it since
     */
    public function test_seq_conflict(): void {
        $this->preventResetByRollback();
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $note = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'v1']]);
        $note2 = $this->ok('write', ['collection' => 'notes', 'id' => $note['id'], 'seq' => $note['seq'],
            'values' => ['t' => 'v2']]);
        $this->assertSame(['t' => 'v2'], $note2['values']);
        $this->assertSame(self::str('itemchanged'), $this->refused('write', ['collection' => 'notes', 'id' => $note['id'],
            'seq' => $note['seq'], 'values' => ['t' => 'v3']]));
        $this->assertSame(['t' => 'v2'], $this->ok('read', ['collection' => 'notes'])['items'][0]['values']);
    }

    /**
     * "maxitems" counts the active items only
     */
    public function test_maxitems(): void {
        $this->preventResetByRollback();
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $ids = [];
        for ($i = 1; $i <= 3; $i++) {
            $ids[] = $this->ok('write', ['collection' => 'notes', 'values' => ['n' => $i]])['id'];
        }
        $this->assertSame(
            self::str('maxitems', ['collection' => 'notes', 'max' => 3]),
            $this->refused('write', ['collection' => 'notes', 'values' => ['n' => 4]])
        );
        // A change of an item is not one more.
        $this->ok('write', ['collection' => 'notes', 'id' => $ids[0], 'values' => ['n' => 5]]);
        $this->ok('delete', ['collection' => 'notes', 'id' => $ids[1]]);
        $this->ok('write', ['collection' => 'notes', 'values' => ['n' => 4]]);
    }

    /**
     * The first write of a participant finishes their submission once; a contributor's stays in progress
     */
    public function test_first_write_finishes(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $sink = $this->redirectEvents();

        $this->setUser($student);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']]);
        $this->ok('write', ['collection' => 'pixels', 'values' => ['x' => 1]]);
        $events = array_filter($sink->get_events(), fn($event) => $event instanceof \mod_miniapp\event\submission_finished);
        $this->assertCount(1, $events);
        $submission = $DB->get_record('miniapp_submission', ['miniappid' => $this->cm->instance, 'userid' => $student->id]);
        $this->assertSame(
            [constants::SUBMISSION_STATUS_FINISHED, 1, '1'],
            [$submission->status, (int)$submission->attempt, (string)$submission->needsgrading]
        );
        $data = json_decode($submission->data, true)['collections'];
        $this->assertSame([1, 1], [$data['notes']['writes'], $data['pixels']['writes']]);

        $sink->clear();
        $this->setUser($teacher);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'b']]);
        $this->assertEmpty(array_filter($sink->get_events(), fn($event) =>
            $event instanceof \mod_miniapp\event\submission_finished));
        $submission = $DB->get_record('miniapp_submission', ['miniappid' => $this->cm->instance, 'userid' => $teacher->id]);
        $this->assertSame(constants::SUBMISSION_STATUS_INPROGRESS, $submission->status);
    }

    /**
     * Writes on two boards count in the one submission, which each write reads after locking it
     */
    public function test_two_boards(): void {
        global $DB, $SESSION;
        [$this->cm, $this->backend] = $this->create_activity(SEPARATEGROUPS);
        $groups = [];
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        foreach (['A', 'B'] as $name) {
            $groups[$name] = (int)$this->getDataGenerator()->create_group(['courseid' => $this->course->id])->id;
            $this->getDataGenerator()->create_group_member(['groupid' => $groups[$name], 'userid' => $student->id]);
        }
        $this->setUser($student);
        // The page shows group A; another tab selects group B; the write goes to the board of the page.
        $SESSION = new \stdClass();
        $_GET['group'] = $groups['A'];
        $this->assertSame($groups['A'], $this->backend->get_page_group($this->cm));
        $_GET['group'] = $groups['B'];
        groups_get_activity_group($this->cm, true);
        unset($_GET['group']);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']], $groups['A']);
        $this->assertCount(1, boards::read($this->cm->instance, $groups['A'], 'notes', []));
        $this->assertCount(0, boards::read($this->cm->instance, $groups['B'], 'notes', []));

        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'b']], $groups['B']);
        $params = ['miniappid' => $this->cm->instance, 'userid' => $student->id];
        $data = json_decode($DB->get_field('miniapp_submission', 'data', $params), true);
        $this->assertSame(2, $data['collections']['notes']['writes']);
        // A write of another request in between is counted.
        $data['collections']['notes']['writes'] = 10;
        $DB->set_field('miniapp_submission', 'data', json_encode($data), $params);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'c']], $groups['A']);
        $data = json_decode($DB->get_field('miniapp_submission', 'data', $params), true);
        $this->assertSame(11, $data['collections']['notes']['writes']);
    }

    /**
     * A locked board refuses writes and deletions; an item without a creator cannot be changed under "own"
     */
    public function test_locked_and_no_creator(): void {
        $this->preventResetByRollback();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $orphan = boards::change($this->cm, 0, fn(board_change $change) => $change->save_item('notes', 'k', ['t' => 'a'], 0));
        foreach ([$student, $teacher] as $user) {
            $this->setUser($user);
            $this->assertSame(self::str('noedit'), $this->refused('write', ['collection' => 'notes', 'id' => $orphan->id,
                'values' => ['t' => 'b']]));
            $this->assertSame(self::str('nodelete'), $this->refused('delete', ['collection' => 'notes', 'id' => $orphan->id]));
        }

        $this->setUser($student);
        $note = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']]);
        boards::change($this->cm, 0, fn(board_change $change) => $change->set_locked(true));
        $this->assertSame(self::str('boardlocked'), $this->refused('write', ['collection' => 'notes', 'values' => ['t' => 'b']]));
        $this->assertSame(self::str('boardlocked'), $this->refused('delete', ['collection' => 'notes', 'id' => $note['id']]));
    }

    /**
     * The rate limit of a collection refuses a write with the wait
     */
    public function test_rate_limit(): void {
        $this->preventResetByRollback();
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $this->ok('write', ['collection' => 'fixed', 'values' => ['t' => 'a']]);
        $this->ok('write', ['collection' => 'fixed', 'values' => ['t' => 'b']]);
        $error = $this->refused('write', ['collection' => 'fixed', 'values' => ['t' => 'c']]);
        $this->assertContains($error, [self::str('ratelimited', 60), self::str('ratelimited', 59)]);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'c']]);
    }

    /**
     * One ping for each request, after the commit; a failing ping or none at all still saves the writes
     */
    public function test_notify(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/miniapp/backend/collaboration/tests/fixtures/offline_backend.php');
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));
        $results = $this->calls([
            ['write', ['collection' => 'notes', 'values' => ['t' => 'a']]],
            ['write', ['collection' => 'notes', 'values' => ['t' => 'b']]],
        ]);
        $this->assertSame([1, 2], array_map(fn($response) => $response['result']['seq'], $results));
        $pings = $DB->get_records('realtimeplugin_phppoll', ['component' => realtime::COMPONENT]);
        $this->assertCount(1, $pings);
        $ping = reset($pings);
        $this->assertSame(['seq' => 2], json_decode($ping->payload, true));
        $this->assertSame(
            [realtime::AREA, 0, (int)$this->cm->context->id],
            [$ping->area, (int)$ping->itemid, (int)$ping->contextid]
        );

        $offline = new offline_backend($DB->get_record('miniapp', ['id' => $this->cm->instance]));
        $results = $this->calls([['write', ['collection' => 'notes', 'values' => ['t' => 'c']]]], 0, $offline);
        $this->assertSame(3, $results[0]['result']['seq']);
        $this->assertDebuggingCalled();
        $this->assertCount(3, boards::read($this->cm->instance, 0, 'notes', []));

        // Without a plugin of tool_realtime, the write is saved and nothing is sent.
        set_config('enabled', '', 'tool_realtime');
        $this->assertSame(4, $this->ok('write', ['collection' => 'pixels', 'values' => ['x' => 1]])['seq']);
        $this->assertCount(1, $DB->get_records('realtimeplugin_phppoll', ['component' => realtime::COMPONENT]));
    }

    /**
     * Reading items with each filter
     */
    public function test_read(): void {
        $student1 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($student1);
        $a = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a', 'n' => 1]]);
        $this->setUser($student2);
        $b = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'b']]);
        $this->setUser($student1);
        $c = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'c']]);
        $this->ok('write', ['collection' => 'fixed', 'values' => ['t' => 'f']]);
        $this->ok('write', ['collection' => 'pixels', 'values' => ['x' => 7, 'c' => 'red']]);
        $this->setUser($student2);
        $this->ok('delete', ['collection' => 'notes', 'id' => $b['id']]);
        $ids = fn(array $result) => array_column($result['items'], 'id');

        $this->setUser($student1);
        $this->assertSame(['items' => [$c, $a], 'more' => false], $this->ok('read', ['collection' => 'notes']));
        $this->assertSame([[$c['id']], true], array_values(array_map(fn($value) => is_array($value) ? $ids(['items' => $value])
            : $value, $this->ok('read', ['collection' => 'notes', 'limit' => 1]))));
        $this->assertSame([$a['id']], $ids($this->ok('read', ['collection' => 'notes', 'before' => $c['seq']])));
        // Since a number: the oldest change first, with the marker of the deleted item.
        $since = $this->ok('read', ['collection' => 'notes', 'since' => 0]);
        $this->assertSame([$a['id'], $c['id'], $b['id']], $ids($since));
        $this->assertSame(true, $since['items'][2]['deleted']);
        $this->assertArrayNotHasKey('values', $since['items'][2]);
        $this->assertSame([$c['id'], $b['id']], $ids($this->ok('read', ['collection' => 'notes', 'since' => $a['seq']])));
        // By author, where the author is visible; otherwise only by oneself.
        $this->assertSame([$c['id'], $a['id']], $ids($this->ok('read', ['collection' => 'notes',
            'author' => (int)$student1->id])));
        $this->assertSame([], $ids($this->ok('read', ['collection' => 'notes', 'author' => (int)$student2->id])));
        $this->assertCount(1, $this->ok('read', ['collection' => 'fixed', 'author' => (int)$student1->id])['items']);
        $this->assertSame(self::str('noauthorfilter'), $this->refused('read', ['collection' => 'fixed',
            'author' => (int)$student2->id]));
        // By key, and only some fields.
        $pixel = $this->ok('read', ['collection' => 'pixels', 'key' => ['x' => 7], 'fields' => ['c']])['items'];
        $this->assertSame([['c' => 'red']], array_column($pixel, 'values'));
        $this->assertSame([], $this->ok('read', ['collection' => 'pixels', 'key' => ['x' => 8]])['items']);
        $this->assertSame(self::str('nokey', 'notes'), $this->refused('read', ['collection' => 'notes', 'key' => ['t' => 'a']]));
        // The deleted and hidden items with their values, only for the users who view all submissions.
        $this->assertSame(self::str('nodeleted'), $this->refused('read', ['collection' => 'notes', 'deleted' => true]));
        $this->setUser($teacher);
        $all = $this->ok('read', ['collection' => 'notes', 'deleted' => true]);
        $this->assertSame([$b['id'], $c['id'], $a['id']], $ids($all));
        $this->assertSame(
            [true, ['t' => 'b'], (int)$student2->id],
            [$all['items'][0]['deleted'], $all['items'][0]['values'], $all['items'][0]['stateuser']['id']]
        );
        $this->assertSame(self::str('invalidcall', 'read'), $this->refused('read', ['collection' => 'notes', 'limit' => 0]));
    }

    /**
     * The initial data: the newest items of each collection with the preloaded fields, and the student's grade
     */
    public function test_init_data(): void {
        global $DB, $PAGE;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $config = json_decode(self::CONFIG, true);
        $config['collections'][0]['preload'] = 2;
        $config['collections'][0]['preloadfields'] = ['t'];
        $config['collections'][1]['preload'] = 0;
        $DB->set_field('miniapp', 'backendconfig', json_encode($config), ['id' => $this->cm->instance]);
        $backend = backend::create($DB->get_record('miniapp', ['id' => $this->cm->instance]));
        $this->setUser($student);
        foreach (['a', 'b', 'c'] as $t) {
            $this->ok('write', ['collection' => 'notes', 'values' => ['t' => $t, 'n' => 1]]);
        }
        $this->ok('write', ['collection' => 'pixels', 'values' => ['x' => 1]]);
        $PAGE->set_url($this->cm->url);
        $this->setUser($teacher);
        $miniapp = $DB->get_record('miniapp', ['id' => $this->cm->instance]);
        \mod_miniapp\grades::handle_call($this->cm, $miniapp, ['grades' => [['userid' => (int)$student->id, 'grade' => 80,
            'comment' => 'Good', 'released' => true]]]);
        $this->setUser($student);

        $data = json_decode(json_encode($backend->get_init_data($this->cm, constants::VIEW_STUDENT)), true);
        $this->assertSame([['t' => 'c'], ['t' => 'b']], array_column($data['collections']['notes']['items'], 'values'));
        $this->assertTrue($data['collections']['notes']['more']);
        $this->assertSame(['items' => [], 'more' => true], $data['collections']['pixels']);
        $this->assertSame(['items' => [], 'more' => false], $data['collections']['news']);
        $this->assertEquals(['grade' => 80, 'maxgrade' => 100, 'comment' => 'Good', 'studentdata' => null,
            'overridden' => false], $data['overallgrade']);
        $this->assertFalse($data['noboard']);

        $this->setUser($teacher);
        $data = $backend->get_init_data($this->cm, constants::VIEW_TEACHER);
        $this->assertNull($data['overallgrade']);
    }
}
