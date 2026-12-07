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

namespace mod_miniapp\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_miniapp\attempts;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\privacy\provider::class)]
/**
 * Tests for the privacy provider
 *
 * @covers     \mod_miniapp\privacy\provider
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var \stdClass */
    protected $course;
    /** @var \cm_info first activity */
    protected $cm1;
    /** @var \cm_info second activity */
    protected $cm2;
    /** @var \stdClass student with attempts in both activities */
    protected $student1;
    /** @var \stdClass student with an attempt in the first activity */
    protected $student2;

    /**
     * Two activities, the first student has two attempts in the first and one in the second, the second student one
     * attempt in the first activity
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $miniapp1 = $generator->create_module('miniapp', ['course' => $this->course->id]);
        $miniapp2 = $generator->create_module('miniapp', ['course' => $this->course->id]);
        $modinfo = get_fast_modinfo($this->course);
        $this->cm1 = $modinfo->get_cm($miniapp1->cmid);
        $this->cm2 = $modinfo->get_cm($miniapp2->cmid);
        $this->student1 = $generator->create_and_enrol($this->course, 'student');
        $this->student2 = $generator->create_and_enrol($this->course, 'student');

        $attempt = attempts::start($this->cm1, $this->student1->id, ['answers' => ['q1' => 'a']]);
        attempts::finish($this->cm1, $attempt, ['answers' => ['q1' => 'b']], 0.5);
        attempts::start($this->cm1, $this->student1->id, ['answers' => ['q1' => 'c']]);
        attempts::start($this->cm2, $this->student1->id);
        attempts::start($this->cm1, $this->student2->id, ['answers' => ['q1' => 'd']]);
    }

    /**
     * The attempts are described in the metadata
     */
    public function test_get_metadata(): void {
        $collection = provider::get_metadata(new collection('mod_miniapp'));
        $tables = [];
        foreach ($collection->get_collection() as $item) {
            $tables[$item->get_name()] = array_keys($item->get_privacy_fields());
        }
        $this->assertEqualsCanonicalizing(['userid', 'attempt', 'status', 'data', 'rawgrade', 'timecreated',
            'timemodified', 'timefinished'], $tables['miniapp_attempt']);
    }

    /**
     * The contexts of a user are the activities where they have attempts
     */
    public function test_get_contexts_for_userid(): void {
        $contextids = provider::get_contexts_for_userid($this->student1->id)->get_contextids();
        $this->assertEqualsCanonicalizing([$this->cm1->context->id, $this->cm2->context->id], $contextids);
        $contextids = provider::get_contexts_for_userid($this->student2->id)->get_contextids();
        $this->assertEquals([$this->cm1->context->id], array_values($contextids));
        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->assertEmpty(provider::get_contexts_for_userid($user->id)->get_contextids());
    }

    /**
     * The users of an activity are those with attempts in it
     */
    public function test_get_users_in_context(): void {
        $userlist = new userlist($this->cm1->context, 'mod_miniapp');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$this->student1->id, $this->student2->id], $userlist->get_userids());

        $userlist = new userlist($this->cm2->context, 'mod_miniapp');
        provider::get_users_in_context($userlist);
        $this->assertEquals([$this->student1->id], $userlist->get_userids());

        $userlist = new userlist(\context_course::instance($this->course->id), 'mod_miniapp');
        provider::get_users_in_context($userlist);
        $this->assertEmpty($userlist->get_userids());
    }

    /**
     * Each attempt is exported with its decoded data
     */
    public function test_export_user_data(): void {
        $this->export_context_data_for_user($this->student1->id, $this->cm1->context, 'mod_miniapp');
        $writer = writer::with_context($this->cm1->context);
        $this->assertTrue($writer->has_any_data());
        $this->assertEquals($this->cm1->name, $writer->get_data([])->name ?? null);

        $path = get_string('privacy:attempts', 'mod_miniapp');
        $first = $writer->get_data([$path, 1]);
        $this->assertEquals(1, $first->attempt);
        $this->assertEquals('finished', $first->status);
        $this->assertEquals(['answers' => ['q1' => 'b']], $first->data);
        $this->assertEquals(0.5, $first->rawgrade);
        $this->assertNotEmpty($first->timefinished);
        $second = $writer->get_data([$path, 2]);
        $this->assertEquals('inprogress', $second->status);
        $this->assertEquals(['answers' => ['q1' => 'c']], $second->data);
        $this->assertNull($second->rawgrade);
        $this->assertNull($second->timefinished);

        // The other student's attempt is not exported.
        $this->assertEmpty($writer->get_data([$path, 3]));
    }

    /**
     * Deleting the data of all users in a context deletes the attempts of that activity only
     */
    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;
        provider::delete_data_for_all_users_in_context($this->cm1->context);
        $this->assertEquals(0, $DB->count_records('miniapp_attempt', ['miniappid' => $this->cm1->instance]));
        $this->assertEquals(1, $DB->count_records('miniapp_attempt', ['miniappid' => $this->cm2->instance]));

        // Another context does nothing.
        provider::delete_data_for_all_users_in_context(\context_course::instance($this->course->id));
        $this->assertEquals(1, $DB->count_records('miniapp_attempt'));
    }

    /**
     * Deleting the data of a user deletes their attempts in the approved activities only
     */
    public function test_delete_data_for_user(): void {
        global $DB;
        $contextlist = new approved_contextlist($this->student1, 'mod_miniapp', [$this->cm1->context->id]);
        provider::delete_data_for_user($contextlist);
        $this->assertEquals(0, $DB->count_records(
            'miniapp_attempt',
            ['miniappid' => $this->cm1->instance, 'userid' => $this->student1->id]
        ));
        $this->assertEquals(1, $DB->count_records(
            'miniapp_attempt',
            ['miniappid' => $this->cm2->instance, 'userid' => $this->student1->id]
        ));
        $this->assertEquals(1, $DB->count_records('miniapp_attempt', ['userid' => $this->student2->id]));
    }

    /**
     * Deleting the data of several users in an activity deletes their attempts in that activity only
     */
    public function test_delete_data_for_users(): void {
        global $DB;
        $userlist = new approved_userlist($this->cm1->context, 'mod_miniapp', [$this->student1->id]);
        provider::delete_data_for_users($userlist);
        $this->assertEquals(0, $DB->count_records(
            'miniapp_attempt',
            ['miniappid' => $this->cm1->instance, 'userid' => $this->student1->id]
        ));
        $this->assertEquals(1, $DB->count_records(
            'miniapp_attempt',
            ['miniappid' => $this->cm2->instance, 'userid' => $this->student1->id]
        ));
        $this->assertEquals(1, $DB->count_records('miniapp_attempt', ['userid' => $this->student2->id]));
    }
}
