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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\attempts::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\event\attempt_started::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\event\attempt_submitted::class)]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_update_grades')]
/**
 * Tests for the attempts of the users
 *
 * @covers     \mod_miniapp\attempts
 * @covers     \mod_miniapp\event\attempt_started
 * @covers     \mod_miniapp\event\attempt_submitted
 * @covers     ::miniapp_update_grades
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class attempts_test extends \advanced_testcase {
    /**
     * Only active participants make attempts that are stored, administrators only when they are enrolled as students
     */
    public function test_can_submit(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $admin = get_admin();

        $this->setUser($generator->create_and_enrol($course, 'student'));
        $this->assertTrue(attempts::can_submit($cm));
        $this->setUser($generator->create_and_enrol($course, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED));
        $this->assertFalse(attempts::can_submit($cm));
        $this->setUser($generator->create_and_enrol($course, 'editingteacher'));
        $this->assertFalse(attempts::can_submit($cm));

        // A student role outside the course is not an enrolment.
        $user = $generator->create_user();
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student']);
        role_assign($studentrole, $user->id, \context_coursecat::instance($course->category)->id);
        $this->setUser($user);
        $this->assertFalse(attempts::can_submit($cm));

        $this->setUser($admin);
        $this->assertFalse(attempts::can_submit($cm));
        $generator->enrol_user($admin->id, $course->id, 'editingteacher');
        $this->assertFalse(attempts::can_submit($cm));
        $generator->enrol_user($admin->id, $course->id, 'student');
        $this->assertTrue(attempts::can_submit($cm));
    }

    /**
     * Starting, saving and finishing attempts, with the events and the completion
     */
    public function test_lifecycle(): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $completion = new \completion_info($course);
        $sink = $this->redirectEvents();

        $attempt = attempts::start($cm, $user->id, ['answers' => []]);
        $this->assertEquals(1, $attempt->attempt);
        $this->assertSame(constants::ATTEMPT_STATUS_INPROGRESS, $attempt->status);
        $this->assertEquals($attempt->id, attempts::get_current($cm, $user->id)->id);
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\attempt_started));
        $this->assertCount(1, $events);
        $this->assertEquals($user->id, $events[0]->relateduserid);
        $this->assertEquals($attempt->id, $events[0]->objectid);

        attempts::save($attempt, ['answers' => ['q1' => 'a']]);
        $this->assertSame(['answers' => ['q1' => 'a']], attempts::export(attempts::get_last($cm, $user->id))['data']);
        $this->assertEquals(COMPLETION_INCOMPLETE, $completion->get_data($cm, false, $user->id)->completionstate);

        $sink->clear();
        attempts::finish($cm, $attempt, ['answers' => ['q1' => 'b']], 1.5);
        $exported = attempts::export(attempts::get_last($cm, $user->id));
        $this->assertSame(constants::ATTEMPT_STATUS_FINISHED, $exported['status']);
        $this->assertSame(['answers' => ['q1' => 'b']], $exported['data']);
        $this->assertSame(1.0, $exported['rawgrade']);
        $this->assertGreaterThan(0, $exported['timefinished']);
        $this->assertNull(attempts::get_current($cm, $user->id));
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\attempt_submitted));
        $this->assertCount(1, $events);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $user->id)->completionstate);

        // A finished attempt cannot change, and the next attempt gets the next number.
        try {
            attempts::save($attempt, null);
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('attemptfinished', $e->errorcode);
        }
        $second = attempts::start($cm, $user->id);
        $this->assertEquals(2, $second->attempt);
        $this->assertNull(attempts::export($second)['data']);
        $this->assertCount(2, attempts::get_user_attempts($cm, $user->id));
        $this->expectException(\coding_exception::class);
        attempts::start($cm, $user->id);
    }

    /**
     * The gradebook gets the highest score of the finished attempts, times the maximum grade
     */
    public function test_grades(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'grade' => 10]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $grade = function () use ($course, $miniapp, $user) {
            $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $user->id);
            return $grades->items[0]->grades[$user->id]->grade;
        };

        foreach ([0.5, 0.8, 0.6] as $score) {
            attempts::finish($cm, attempts::start($cm, $user->id), null, $score);
        }
        $this->assertEquals(8.0, $grade());

        // An attempt without a score and an attempt in progress do not count.
        attempts::finish($cm, attempts::start($cm, $user->id), null, null);
        attempts::start($cm, $user->id);
        $this->assertEquals(8.0, $grade());

        // A new maximum grade applies to the scores.
        $record = $DB->get_record('miniapp', ['id' => $miniapp->id]);
        $record->grade = 20;
        miniapp_update_grades($record);
        $this->assertEquals(16.0, $grade());

        // With a scale, the scores do not go to the gradebook.
        $record->grade = -$this->getDataGenerator()->create_scale()->id;
        $this->assertSame([], attempts::get_user_grades($record));
    }

    /**
     * Each grade method picks the score that counts
     */
    public function test_aggregate_scores(): void {
        $scores = [0.5, 0.8, 0.6];
        $this->assertEquals(0.8, attempts::aggregate_scores($scores, constants::GRADE_HIGHEST));
        $this->assertEquals(0.5, attempts::aggregate_scores($scores, constants::GRADE_FIRST));
        $this->assertEquals(0.6, attempts::aggregate_scores($scores, constants::GRADE_LAST));
        $this->assertEqualsWithDelta(0.63333, attempts::aggregate_scores($scores, constants::GRADE_AVERAGE), 0.00001);
    }

    /**
     * Teachers get the attempts of the active participants of their groups
     */
    public function test_get_for_teacher(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $users = [];
        $members = ['s1' => $group1, 's2' => $group2, 's3' => $group1, 'suspended' => $group1, 'teacher' => $group1];
        foreach ($members as $name => $group) {
            $users[$name] = $generator->create_and_enrol($course, $name === 'teacher' ? 'teacher' : 'student', [
                'firstname' => $name,
            ], 'manual', 0, 0, $name === 'suspended' ? ENROL_USER_SUSPENDED : ENROL_USER_ACTIVE);
            $generator->create_group_member(['groupid' => $group->id, 'userid' => $users[$name]->id]);
        }
        foreach ([[$users['s1'], 0.9], [$users['s1'], 0.4], [$users['s2'], 0.7], [$users['suspended'], 1]] as [$user, $score]) {
            attempts::finish($cm, attempts::start($cm, $user->id), ['score' => $score], $score);
        }
        attempts::start($cm, $users['s1']->id);

        // The teacher sees only the first group.
        $this->setUser($users['teacher']);
        $this->assertSame(2, attempts::count_participants($cm));
        $last = attempts::get_for_teacher($cm, constants::ATTEMPTS_LAST);
        $this->assertSame([2, 3], array_column($last, 'attempt'));
        $statuses = [constants::ATTEMPT_STATUS_FINISHED, constants::ATTEMPT_STATUS_INPROGRESS];
        $this->assertSame($statuses, array_column($last, 'status'));
        $this->assertSame('s1 ' . $users['s1']->lastname, $last[0]['fullname']);
        $this->assertSame(['score' => 0.4], $last[0]['data']);
        $best = attempts::get_for_teacher($cm, constants::ATTEMPTS_BEST);
        $this->assertSame([1], array_column($best, 'attempt'));
        $this->assertSame(0.9, $best[0]['rawgrade']);
        $this->assertCount(3, attempts::get_for_teacher($cm, constants::ATTEMPTS_ALL));

        // A teacher without a group sees nobody.
        groups_remove_member($group1->id, $users['teacher']->id);
        $this->assertSame(0, attempts::count_participants($cm));
        $this->assertSame([], attempts::get_for_teacher($cm, constants::ATTEMPTS_ALL));

        // The administrator sees all groups.
        $this->setAdminUser();
        $this->assertSame(3, attempts::count_participants($cm));
        $all = attempts::get_for_teacher($cm, constants::ATTEMPTS_ALL);
        $this->assertEqualsCanonicalizing(
            [$users['s1']->id, $users['s1']->id, $users['s1']->id, $users['s2']->id],
            array_column($all, 'userid')
        );
    }

    /**
     * The statistics take the last finished attempt of each participant that the current user can see
     */
    public function test_get_last_finished(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $users = [];
        foreach (['a' => $group1, 'b' => $group1, 'c' => $group2, 'teacher' => $group1, 'nogroup' => null] as $name => $group) {
            $users[$name] = $generator->create_and_enrol($course, $name === 'teacher' ? 'teacher' : 'student');
            if ($group) {
                $generator->create_group_member(['groupid' => $group->id, 'userid' => $users[$name]->id]);
            }
        }
        attempts::finish($cm, attempts::start($cm, $users['a']->id, ['n' => 1]), ['n' => 1], null);
        attempts::finish($cm, attempts::start($cm, $users['a']->id, ['n' => 2]), ['n' => 2], null);
        attempts::start($cm, $users['a']->id, ['n' => 3]);
        attempts::start($cm, $users['b']->id);
        attempts::finish($cm, attempts::start($cm, $users['c']->id), ['n' => 1], null);

        // The teacher and the student of the first group get only the second attempt of A.
        $this->setUser($users['teacher']);
        $last = attempts::get_last_finished($cm);
        $this->assertSame([(int)$users['a']->id], array_keys($last));
        $this->assertSame(2, $last[$users['a']->id]['attempt']);
        $this->assertSame(['n' => 2], $last[$users['a']->id]['data']);
        $this->assertArrayNotHasKey('fullname', $last[$users['a']->id]);
        $this->setUser($users['a']);
        $this->assertSame([(int)$users['a']->id], array_keys(attempts::get_last_finished($cm)));

        // The administrator sees all groups, and a student without a group sees nobody.
        $this->setAdminUser();
        $this->assertEqualsCanonicalizing([$users['a']->id, $users['c']->id], array_keys(attempts::get_last_finished($cm)));
        $this->setUser($users['nogroup']);
        $this->assertSame([], attempts::get_last_finished($cm));
    }
}
