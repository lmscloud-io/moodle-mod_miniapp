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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\submissions::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\event\submission_started::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\event\submission_finished::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\event\submission_reopened::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\event\submission_graded::class)]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_update_grades')]
/**
 * Tests for the attempts of the users
 *
 * @covers     \mod_miniapp\submissions
 * @covers     \mod_miniapp\event\submission_started
 * @covers     \mod_miniapp\event\submission_finished
 * @covers     \mod_miniapp\event\submission_reopened
 * @covers     \mod_miniapp\event\submission_graded
 * @covers     ::miniapp_update_grades
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class submissions_test extends \advanced_testcase {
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
        $this->assertTrue(submissions::can_submit($cm));
        $this->setUser($generator->create_and_enrol($course, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED));
        $this->assertFalse(submissions::can_submit($cm));
        $this->setUser($generator->create_and_enrol($course, 'editingteacher'));
        $this->assertFalse(submissions::can_submit($cm));

        // A student role outside the course is not an enrolment.
        $user = $generator->create_user();
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student']);
        role_assign($studentrole, $user->id, \context_coursecat::instance($course->category)->id);
        $this->setUser($user);
        $this->assertFalse(submissions::can_submit($cm));

        $this->setUser($admin);
        $this->assertFalse(submissions::can_submit($cm));
        $generator->enrol_user($admin->id, $course->id, 'editingteacher');
        $this->assertFalse(submissions::can_submit($cm));
        $generator->enrol_user($admin->id, $course->id, 'student');
        $this->assertTrue(submissions::can_submit($cm));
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

        $attempt = submissions::start($cm, $user->id, ['answers' => []]);
        $this->assertEquals(1, $attempt->attempt);
        $this->assertSame(constants::SUBMISSION_STATUS_INPROGRESS, $attempt->status);
        $this->assertEquals($attempt->id, submissions::get_current($cm, $user->id)->id);
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\submission_started));
        $this->assertCount(1, $events);
        $this->assertEquals($user->id, $events[0]->relateduserid);
        $this->assertEquals($attempt->id, $events[0]->objectid);

        submissions::save($attempt, ['answers' => ['q1' => 'a']]);
        $this->assertSame(['answers' => ['q1' => 'a']], submissions::export(submissions::get_last($cm, $user->id))['data']);
        $this->assertEquals(COMPLETION_INCOMPLETE, $completion->get_data($cm, false, $user->id)->completionstate);

        $sink->clear();
        submissions::finish($cm, $attempt, ['answers' => ['q1' => 'b']], 1.5);
        $exported = submissions::export(submissions::get_last($cm, $user->id));
        $this->assertSame(constants::SUBMISSION_STATUS_FINISHED, $exported['status']);
        $this->assertSame(['answers' => ['q1' => 'b']], $exported['data']);
        $this->assertSame(1.0, $exported['rawgrade']);
        $this->assertGreaterThan(0, $exported['timefinished']);
        $this->assertNull(submissions::get_current($cm, $user->id));
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\submission_finished));
        $this->assertCount(1, $events);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $user->id)->completionstate);

        // A finished attempt cannot change, and the next attempt gets the next number.
        try {
            submissions::save($attempt, null);
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('attemptfinished', $e->errorcode);
        }
        $second = submissions::start($cm, $user->id);
        $this->assertEquals(2, $second->attempt);
        $this->assertNull(submissions::export($second)['data']);
        $this->assertCount(2, submissions::get_user_attempts($cm, $user->id));
        $this->expectException(\coding_exception::class);
        submissions::start($cm, $user->id);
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
            submissions::finish($cm, submissions::start($cm, $user->id), null, $score);
        }
        $this->assertEquals(8.0, $grade());

        // An attempt without a score and an attempt in progress do not count.
        submissions::finish($cm, submissions::start($cm, $user->id), null, null);
        submissions::start($cm, $user->id);
        $this->assertEquals(8.0, $grade());

        // A new maximum grade applies to the scores.
        $record = $DB->get_record('miniapp', ['id' => $miniapp->id]);
        $record->grade = 20;
        miniapp_update_grades($record);
        $this->assertEquals(16.0, $grade());

        // With a scale, the scores do not go to the gradebook.
        $record->grade = -$this->getDataGenerator()->create_scale()->id;
        $this->assertSame([], submissions::get_user_grades($record));
    }

    /**
     * Each grade method picks the score that counts
     */
    public function test_aggregate_scores(): void {
        $scores = [0.5, 0.8, 0.6];
        $this->assertEquals(0.8, submissions::aggregate_scores($scores, constants::GRADE_HIGHEST));
        $this->assertEquals(0.5, submissions::aggregate_scores($scores, constants::GRADE_FIRST));
        $this->assertEquals(0.6, submissions::aggregate_scores($scores, constants::GRADE_LAST));
        $this->assertEqualsWithDelta(0.63333, submissions::aggregate_scores($scores, constants::GRADE_AVERAGE), 0.00001);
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
            submissions::finish($cm, submissions::start($cm, $user->id), ['score' => $score], $score);
        }
        submissions::start($cm, $users['s1']->id);

        // The teacher sees only the first group.
        $this->setUser($users['teacher']);
        $this->assertSame(2, submissions::count_participants($cm));
        $last = submissions::get_for_teacher($cm, constants::ATTEMPTS_LAST);
        $this->assertSame([2, 3], array_column($last, 'attempt'));
        $statuses = [constants::SUBMISSION_STATUS_FINISHED, constants::SUBMISSION_STATUS_INPROGRESS];
        $this->assertSame($statuses, array_column($last, 'status'));
        $this->assertSame('s1 ' . $users['s1']->lastname, $last[0]['fullname']);
        $this->assertSame(['score' => 0.4], $last[0]['data']);
        $best = submissions::get_for_teacher($cm, constants::ATTEMPTS_BEST);
        $this->assertSame([1], array_column($best, 'attempt'));
        $this->assertSame(0.9, $best[0]['rawgrade']);
        $this->assertCount(3, submissions::get_for_teacher($cm, constants::ATTEMPTS_ALL));

        // A teacher without a group sees nobody.
        groups_remove_member($group1->id, $users['teacher']->id);
        $this->assertSame(0, submissions::count_participants($cm));
        $this->assertSame([], submissions::get_for_teacher($cm, constants::ATTEMPTS_ALL));

        // The administrator sees all groups.
        $this->setAdminUser();
        $this->assertSame(3, submissions::count_participants($cm));
        $all = submissions::get_for_teacher($cm, constants::ATTEMPTS_ALL);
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
        submissions::finish($cm, submissions::start($cm, $users['a']->id, ['n' => 1]), ['n' => 1], null);
        submissions::finish($cm, submissions::start($cm, $users['a']->id, ['n' => 2]), ['n' => 2], null);
        submissions::start($cm, $users['a']->id, ['n' => 3]);
        submissions::start($cm, $users['b']->id);
        submissions::finish($cm, submissions::start($cm, $users['c']->id), ['n' => 1], null);

        // The teacher and the student of the first group get only the second attempt of A.
        $this->setUser($users['teacher']);
        $last = submissions::get_last_finished($cm);
        $this->assertSame([(int)$users['a']->id], array_keys($last));
        $this->assertSame(2, $last[$users['a']->id]['attempt']);
        $this->assertSame(['n' => 2], $last[$users['a']->id]['data']);
        $this->assertArrayNotHasKey('fullname', $last[$users['a']->id]);
        $this->setUser($users['a']);
        $this->assertSame([(int)$users['a']->id], array_keys(submissions::get_last_finished($cm)));

        // The administrator sees all groups, and a student without a group sees nobody.
        $this->setAdminUser();
        $this->assertEqualsCanonicalizing([$users['a']->id, $users['c']->id], array_keys(submissions::get_last_finished($cm)));
        $this->setUser($users['nogroup']);
        $this->assertSame([], submissions::get_last_finished($cm));
    }

    /**
     * Creates an activity graded out of 10, with completion on submission, and a student and a teacher
     *
     * @return array [course, \cm_info, student, teacher]
     */
    private function create_graded_activity(): array {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/gradelib.php');
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student', ['firstname' => 'Sam', 'lastname' => 'Student']);
        $teacher = $this->getDataGenerator()->create_and_enrol(
            $course,
            'teacher',
            ['firstname' => 'Terry', 'lastname' => 'Teacher']
        );
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'grade' => 10,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1]);
        return [$course, get_fast_modinfo($course)->get_cm($miniapp->cmid), $student, $teacher];
    }

    /**
     * The gradebook grade of a user
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return float|null
     */
    private static function get_grade(\cm_info $cm, int $userid): ?float {
        $grades = grade_get_grades($cm->course, 'mod', 'miniapp', $cm->instance, $userid);
        $grade = $grades->items[0]->grades[$userid]->grade;
        return $grade === null ? null : (float)$grade;
    }

    /**
     * Asserts that a call fails with an error
     *
     * @param string $expected the error code of a translated error, or a part of the message of an api_exception
     * @param callable $call
     */
    private function assert_error(string $expected, callable $call): void {
        try {
            $call();
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            if ($e instanceof api_exception) {
                $this->assertStringContainsString($expected, $e->getMessage());
            } else {
                $this->assertSame($expected, $e->errorcode);
            }
        }
    }

    /**
     * An attempt finished as needing grading has no score, and the submission is complete
     */
    public function test_finish_needs_grading(): void {
        $this->resetAfterTest();
        [$course, $cm, $student] = $this->create_graded_activity();

        submissions::finish($cm, submissions::start($cm, $student->id), ['answers' => []], 0.8, true);
        $record = submissions::get_last($cm, $student->id);
        $this->assertEquals(1, $record->needsgrading);
        $this->assertNull($record->rawgrade);
        $exported = submissions::export($record);
        $this->assertTrue($exported['needsgrading']);
        $this->assertSame(0, $exported['timegraded']);
        $this->assertNull(self::get_grade($cm, $student->id));
        $completion = new \completion_info($course);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
    }

    /**
     * A student reopens an attempt that needs grading until a teacher starts grading it
     */
    public function test_reopen(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity();
        $completion = new \completion_info($course);
        $attempt = submissions::start($cm, $student->id, ['answers' => ['q1' => 'a']]);
        $attempt = submissions::finish($cm, $attempt, ['answers' => ['q1' => 'b']], null, true);

        $sink = $this->redirectEvents();
        $reopened = submissions::reopen($cm, $attempt);
        $record = submissions::get_last($cm, $student->id);
        $this->assertEquals($record, $reopened);
        $this->assertSame(constants::SUBMISSION_STATUS_INPROGRESS, $record->status);
        $this->assertEquals(0, $record->needsgrading);
        $this->assertEquals(0, $record->timefinished);
        $this->assertEquals(1, $record->attempt);
        $this->assertSame(['answers' => ['q1' => 'b']], submissions::decode($record->data));
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\submission_reopened));
        $this->assertCount(1, $events);
        $this->assertEquals($student->id, $events[0]->relateduserid);
        $this->assertEquals($record->id, $events[0]->objectid);
        $this->assertEquals(COMPLETION_INCOMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);

        // An attempt in progress stays as it is.
        $this->assertEquals($record, submissions::reopen($cm, $record));

        // Once a teacher has started grading it, the attempt cannot be reopened.
        $attempt = submissions::finish($cm, $record, ['answers' => ['q1' => 'b']], null, true);
        $DB->set_field('miniapp_submission', 'graderid', $teacher->id, ['id' => $attempt->id]);
        $this->assert_error('gradingstarted', fn() => submissions::reopen($cm, $attempt));

        // An attempt that does not need grading cannot be reopened.
        $second = submissions::finish($cm, submissions::start($cm, $student->id), null, 0.5);
        $this->assert_error('attemptfinished', fn() => submissions::reopen($cm, $second));

        // Nor can an attempt that waits for grading because the configuration changed.
        $DB->set_field('miniapp_submission', 'needsgrading', constants::NEEDSGRADING_LOCKED, ['id' => $second->id]);
        $this->assert_error('attemptfinished', fn() => submissions::reopen($cm, $second));

        // With another finished attempt, the submission stays complete.
        $third = submissions::finish($cm, submissions::start($cm, $student->id), null, null, true);
        submissions::reopen($cm, $third);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
    }

    /**
     * Saving, finishing and grading check the attempt as it is stored, not as the caller last read it
     */
    public function test_methods_read_the_record_again(): void {
        $this->resetAfterTest();
        [, $cm, $student] = $this->create_graded_activity();
        $stale = submissions::start($cm, $student->id);
        submissions::finish($cm, submissions::get_last($cm, $student->id), null, 1.0);
        $this->assertSame(constants::SUBMISSION_STATUS_INPROGRESS, $stale->status);

        $this->assert_error('attemptfinished', fn() => submissions::save($stale, ['n' => 1]));
        $this->assert_error('attemptfinished', fn() => submissions::finish($cm, $stale, ['n' => 1], 0.5));
        $record = submissions::get_last($cm, $student->id);
        $this->assertEquals(1.0, (float)$record->rawgrade);
        $this->assertNull(submissions::decode($record->data));

        // Grading checks the status of the stored attempt, here reopened by the student.
        $waiting = submissions::finish($cm, submissions::start($cm, $student->id), null, null, true);
        submissions::reopen($cm, $waiting);
        $timemodified = (int)submissions::get_last($cm, $student->id)->timemodified;
        $called = false;
        $update = function () use (&$called): array {
            $called = true;
            return ['data' => null, 'rawgrade' => 1.0, 'needsgrading' => false, 'feedback' => null];
        };
        $this->assert_error('Only finished attempts', fn() => submissions::grade($cm, $waiting, $timemodified, $update));
        $this->assertFalse($called);
        $this->assertSame(constants::SUBMISSION_STATUS_INPROGRESS, submissions::get_last($cm, $student->id)->status);
    }

    /**
     * A teacher grades an attempt: the backend's change, the grader, the gradebook, the event and the message
     */
    public function test_grade(): void {
        global $DB;
        $this->resetAfterTest();
        [, $cm, $student, $teacher] = $this->create_graded_activity();
        $attempt = submissions::finish($cm, submissions::start($cm, $student->id), ['answers' => []], null, true);
        $timemodified = (int)$attempt->timemodified;
        $this->setUser($teacher);
        $messages = $this->redirectMessages();
        $events = $this->redirectEvents();
        $update = fn(\stdClass $fresh): array => [
            'data' => ['answers' => [], 'grading' => ['q1' => ['mark' => 1]]],
            'rawgrade' => 0.5,
            'needsgrading' => false,
            'feedback' => 'Good',
        ];

        $graded = submissions::grade($cm, $attempt, $timemodified, $update);
        $record = submissions::get_last($cm, $student->id);
        $this->assertEquals($record, $graded);
        $this->assertSame(['answers' => [], 'grading' => ['q1' => ['mark' => 1]]], submissions::decode($record->data));
        $this->assertEquals(0.5, (float)$record->rawgrade);
        $this->assertEquals(0, $record->needsgrading);
        $this->assertSame('Good', $record->feedback);
        $this->assertEquals($teacher->id, $record->graderid);
        $this->assertGreaterThan(0, (int)$record->timegraded);
        $this->assertEquals($timemodified, $record->timemodified);
        $gradedevents = array_values(array_filter($events->get_events(), fn($e) => $e instanceof event\submission_graded));
        $this->assertCount(1, $gradedevents);
        $this->assertEquals($student->id, $gradedevents[0]->relateduserid);
        $this->assertEquals($teacher->id, $gradedevents[0]->userid);
        $this->assertEquals(5.0, self::get_grade($cm, $student->id));
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'miniapp', 'iteminstance' => $cm->instance]);
        $this->assertEquals(
            $teacher->id,
            $DB->get_field('grade_grades', 'usermodified', ['itemid' => $item->id, 'userid' => $student->id])
        );
        $sent = $messages->get_messages();
        $this->assertCount(1, $sent);
        $this->assertEquals($student->id, $sent[0]->useridto);
        $this->assertSame('mod_miniapp', $sent[0]->component);
        $this->assertSame('attemptgraded', $sent[0]->eventtype);
        $url = (new \moodle_url('/mod/miniapp/view.php', ['id' => $cm->id]))->out(false);
        $this->assertStringContainsString($url, $sent[0]->fullmessage);
        $this->assertStringNotContainsString('<a', $sent[0]->fullmessage);
        $this->assertStringContainsString('<a href="' . s($url) . '">', $sent[0]->fullmessagehtml);

        // Grading the attempt again sends no message.
        $messages->clear();
        submissions::grade($cm, $record, $timemodified, $update);
        $this->assertCount(0, $messages->get_messages());

        // An attempt that still needs grading after the teacher's change sends none either.
        $second = submissions::finish($cm, submissions::start($cm, $student->id), null, null, true);
        submissions::grade($cm, $second, (int)$second->timemodified, fn(\stdClass $fresh): array => [
            'data' => null,
            'rawgrade' => null,
            'needsgrading' => true,
            'feedback' => null,
        ]);
        $this->assertCount(0, $messages->get_messages());
        $this->assertEquals($teacher->id, submissions::get_last($cm, $student->id)->graderid);
    }

    /**
     * A teacher cannot grade an attempt that changed since the teacher saw it, or an attempt in progress
     */
    public function test_grade_checks(): void {
        $this->resetAfterTest();
        [, $cm, $student, $teacher] = $this->create_graded_activity();
        $attempt = submissions::finish($cm, submissions::start($cm, $student->id), null, null, true);
        $this->setUser($teacher);
        $called = false;
        $update = function (\stdClass $fresh) use (&$called): array {
            $called = true;
            return ['data' => null, 'rawgrade' => 1.0, 'needsgrading' => false, 'feedback' => null];
        };

        $this->assert_error('attemptchanged', fn() => submissions::grade($cm, $attempt, (int)$attempt->timemodified - 1, $update));
        $inprogress = submissions::reopen($cm, $attempt);
        $this->assert_error(
            'Only finished attempts can be graded.',
            fn() => submissions::grade($cm, $inprogress, (int)$inprogress->timemodified, $update)
        );
        $this->assertFalse($called);
    }

    /**
     * Teachers get every attempt that needs grading, whatever attempts they get otherwise, with its comment and grader
     */
    public function test_get_for_teacher_needs_grading(): void {
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity();
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        submissions::finish($cm, submissions::start($cm, $student->id), null, 1.0);
        submissions::finish($cm, submissions::start($cm, $student->id), null, null, true);
        // Both attempts of the other student wait, as after a manual question was added.
        submissions::finish($cm, submissions::start($cm, $other->id), null, null, true);
        submissions::finish($cm, submissions::start($cm, $other->id), null, null, true);
        $this->setUser($teacher);
        $first = submissions::get_attempt($cm, $student->id, 1);
        submissions::grade($cm, $first, (int)$first->timemodified, fn(\stdClass $fresh): array => [
            'data' => null,
            'rawgrade' => 1.0,
            'needsgrading' => false,
            'feedback' => 'Good',
        ]);
        $this->assertNull(submissions::get_attempt($cm, $student->id, 3));
        $keys = fn(array $attempts): array => array_map(fn($a) => [$a['userid'], $a['attempt']], $attempts);

        $best = submissions::get_for_teacher($cm, constants::ATTEMPTS_BEST);
        $this->assertSame(
            [[(int)$student->id, 1], [(int)$student->id, 2], [(int)$other->id, 1], [(int)$other->id, 2]],
            $keys($best)
        );
        $this->assertSame('Good', $best[0]['feedback']);
        $this->assertSame('Terry Teacher', $best[0]['grader']);
        $this->assertFalse($best[0]['needsgrading']);
        $this->assertNull($best[1]['feedback']);
        $this->assertNull($best[1]['grader']);
        $this->assertTrue($best[1]['needsgrading']);
        $last = submissions::get_for_teacher($cm, constants::ATTEMPTS_LAST);
        $this->assertSame([[(int)$student->id, 2], [(int)$other->id, 1], [(int)$other->id, 2]], $keys($last));
        $this->assertCount(4, submissions::get_for_teacher($cm, constants::ATTEMPTS_ALL));
    }

    /**
     * The attempts that need grading are counted for the participants that the teacher can see
     */
    public function test_count_needs_grading(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $users = [];
        foreach (['s1' => $group1, 's2' => $group2, 'teacher' => $group1] as $name => $group) {
            $users[$name] = $generator->create_and_enrol($course, $name === 'teacher' ? 'teacher' : 'student');
            $generator->create_group_member(['groupid' => $group->id, 'userid' => $users[$name]->id]);
        }
        global $DB;
        submissions::finish($cm, submissions::start($cm, $users['s1']->id), null, null, true);
        $locked = submissions::finish($cm, submissions::start($cm, $users['s1']->id), null, null, true);
        $DB->set_field('miniapp_submission', 'needsgrading', constants::NEEDSGRADING_LOCKED, ['id' => $locked->id]);
        submissions::finish($cm, submissions::start($cm, $users['s1']->id), null, 0.5);
        submissions::finish($cm, submissions::start($cm, $users['s2']->id), null, null, true);

        $this->setUser($users['teacher']);
        $this->assertSame(2, submissions::count_needs_grading($cm));
        $this->setAdminUser();
        $this->assertSame(3, submissions::count_needs_grading($cm));

        // The data of the app without a grade do not change it; a grade, even a draft, does.
        grades::save($cm, [['userid' => $users['s2']->id, 'graderdata' => ['marker' => 1]]]);
        $this->assertSame(3, submissions::count_needs_grading($cm));
        grades::save($cm, [['userid' => $users['s2']->id, 'grade' => 1.0]]);
        $this->assertSame(2, submissions::count_needs_grading($cm));
    }

    /**
     * The participants that the teacher can see, in the selected group, each with the grade that a teacher gave
     */
    public function test_get_participants(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id, 'grade' => 10]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $users = [];
        $names = ['s1' => ['Bob', 'Zed'], 's2' => ['Cat', 'Abel'], 's3' => ['Ann', 'Young'], 'teacher' => ['Terry', 'Teacher']];
        foreach ($names as $name => [$firstname, $lastname]) {
            $role = $name === 'teacher' ? 'teacher' : 'student';
            $users[$name] = $generator->create_and_enrol($course, $role, ['firstname' => $firstname, 'lastname' => $lastname]);
            $generator->create_group_member(['groupid' => $name === 's2' ? $group2->id : $group1->id,
                'userid' => $users[$name]->id]);
        }
        $suspended = $generator->create_and_enrol($course, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $suspended->id]);
        $this->setUser($users['teacher']);
        grades::save($cm, [
            ['userid' => $users['s1']->id, 'grade' => 0.8, 'feedback' => 'Good'],
            ['userid' => $users['s3']->id, 'graderdata' => ['marker' => 1], 'studentdata' => ['0' => 'first']],
        ]);

        $participants = submissions::get_participants($cm);
        $keys = ['userid', 'fullname', 'grade', 'feedback', 'released', 'graderdata', 'studentdata', 'grader',
            'timegraded', 'timemodified', 'finalgrade', 'overridden'];
        $this->assertSame($keys, array_keys($participants[1]));
        $this->assertGreaterThan(0, $participants[1]['timegraded']);
        $this->assertGreaterThan(0, $participants[0]['timemodified']);
        $participants[1]['timegraded'] = $participants[1]['timemodified'] = $participants[0]['timemodified'] = 1;
        $this->assertEquals([
            ['userid' => (int)$users['s3']->id, 'fullname' => 'Ann Young', 'grade' => null, 'feedback' => null,
                'released' => false, 'graderdata' => (object)['marker' => 1], 'studentdata' => (object)['0' => 'first'],
                'grader' => null, 'timegraded' => null, 'timemodified' => 1, 'finalgrade' => null, 'overridden' => false],
            ['userid' => (int)$users['s1']->id, 'fullname' => 'Bob Zed', 'grade' => 8.0, 'feedback' => 'Good',
                'released' => false, 'graderdata' => null, 'studentdata' => null,
                'grader' => 'Terry Teacher', 'timegraded' => 1, 'timemodified' => 1, 'finalgrade' => null, 'overridden' => false],
        ], $participants);
        // A row with data only gives null, not 0, and an object with the key 0 stays an object.
        $this->assertNull($participants[0]['grade']);
        $this->assertNull($participants[0]['timegraded']);
        $this->assertSame('{"0":"first"}', json_encode($participants[0]['studentdata']));
        grades::save($cm, [['userid' => $users['s1']->id, 'released' => true]]);
        $this->assertTrue(submissions::get_participants($cm)[1]['released']);
        $this->assertSame(8.0, submissions::get_participants($cm)[1]['finalgrade']);

        // A grade overridden in the gradebook is the one that counts.
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'miniapp', 'iteminstance' => $cm->instance]);
        $item->update_final_grade($users['s3']->id, 3, 'gradebook');
        $participants = submissions::get_participants($cm);
        $this->assertSame([3.0, true], [$participants[0]['finalgrade'], $participants[0]['overridden']]);
        $this->assertSame([8.0, false], [$participants[1]['finalgrade'], $participants[1]['overridden']]);

        // A user who can see the submissions but not grade does not get the data of the graders.
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/miniapp:grade', CAP_PROHIBIT, $roleid, $cm->context);
        $participants = submissions::get_participants($cm);
        $this->assertNull($participants[0]['graderdata']);
        $this->assertEquals((object)['0' => 'first'], $participants[0]['studentdata']);

        // A user who can access all groups sees all of them, and nobody in a group with no participants.
        $this->setAdminUser();
        $this->assertSame(['Cat Abel', 'Ann Young', 'Bob Zed'], array_column(submissions::get_participants($cm), 'fullname'));
        $empty = $generator->create_group(['courseid' => $course->id]);
        $other = $generator->create_and_enrol($course, 'teacher');
        $generator->create_group_member(['groupid' => $empty->id, 'userid' => $other->id]);
        $this->setUser($other);
        $this->assertSame([], submissions::get_participants($cm));
    }

    /**
     * Teachers grade the active participants of their groups
     */
    public function test_can_see_participant(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $roles = ['s1' => 'student', 's2' => 'student', 'teacher' => 'teacher', 'editor' => 'editingteacher'];
        $users = [];
        foreach ($roles as $name => $role) {
            $users[$name] = $generator->create_and_enrol($course, $role);
            $group = $name === 's2' ? $group2 : $group1;
            $generator->create_group_member(['groupid' => $group->id, 'userid' => $users[$name]->id]);
        }

        $this->setUser($users['teacher']);
        $this->assertTrue(submissions::can_see_participant($cm, $users['s1']->id));
        $this->assertFalse(submissions::can_see_participant($cm, $users['s2']->id));
        $this->assertFalse(submissions::can_see_participant($cm, $users['editor']->id));
        // A teacher who can access all groups sees the second group too.
        $this->setUser($users['editor']);
        $this->assertTrue(submissions::can_see_participant($cm, $users['s2']->id));
    }

    /**
     * Saves the submission of a user on a shared board, the way a write does: locked inside a transaction
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param mixed $data
     * @param bool $finish
     * @param bool $needsgrading
     * @return \stdClass[] [the submission as it was locked, as it was saved]
     */
    private static function save_shared(\cm_info $cm, int $userid, mixed $data, bool $finish, bool $needsgrading = false): array {
        global $DB;
        submissions::prepare_shared($cm, $userid);
        $transaction = $DB->start_delegated_transaction();
        $locked = submissions::lock_shared($cm, $userid);
        $saved = submissions::save_shared($locked, $data, $finish, $needsgrading);
        $transaction->allow_commit();
        return [$locked, $saved];
    }

    /**
     * The first write of a participant finishes their one submission; later writes only change its data
     */
    public function test_shared_first_write(): void {
        $this->resetAfterTest();
        [$course, $cm, $student] = $this->create_graded_activity();
        $completion = new \completion_info($course);
        $sink = $this->redirectEvents();

        [$locked, $saved] = self::save_shared($cm, $student->id, ['count' => 1], true);
        $this->assertSame([], $sink->get_events());
        $this->assertSame(constants::SUBMISSION_STATUS_INPROGRESS, $locked->status);
        $this->assertSame([constants::SUBMISSION_STATUS_FINISHED, 1, ['count' => 1], 0], [$saved->status,
            (int)$saved->attempt, submissions::decode($saved->data), (int)$saved->needsgrading]);
        $this->assertGreaterThan(0, $saved->timefinished);
        $this->assertEquals($saved, submissions::get_last($cm, $student->id));
        submissions::finished_shared($cm, $saved);
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\submission_finished));
        $this->assertCount(1, $events);
        $this->assertEquals($saved->id, $events[0]->objectid);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);

        $sink->clear();
        [$locked, $again] = self::save_shared($cm, $student->id, ['count' => 2], true, true);
        $this->assertSame([], $sink->get_events());
        $this->assertSame(
            [constants::SUBMISSION_STATUS_FINISHED, ['count' => 2], (int)$saved->timefinished, 0],
            [$again->status, submissions::decode($again->data), (int)$again->timefinished, (int)$again->needsgrading]
        );
        $this->assertCount(1, submissions::get_user_attempts($cm, $student->id));
    }

    /**
     * A contributor's writes keep the submission in progress, outside the gradebook and the completion
     */
    public function test_shared_contributor(): void {
        $this->resetAfterTest();
        [$course, $cm, $student] = $this->create_graded_activity();
        $completion = new \completion_info($course);

        [, $saved] = self::save_shared($cm, $student->id, ['count' => 1], false);
        $this->assertSame(constants::SUBMISSION_STATUS_INPROGRESS, $saved->status);
        $this->assertEquals(0, $saved->timefinished);
        $this->assertNull(self::get_grade($cm, $student->id));
        $this->assertEquals(COMPLETION_INCOMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
        $this->assertNull(submissions::lock_shared($cm, $this->getDataGenerator()->create_user()->id));
    }

    /**
     * A shared submission that needs grading is counted until a teacher gives a grade, also a draft
     */
    public function test_shared_needsgrading(): void {
        $this->resetAfterTest();
        [, $cm, $student] = $this->create_graded_activity();
        $this->setAdminUser();

        self::save_shared($cm, $student->id, ['count' => 1], true, true);
        $this->assertSame(1, submissions::count_needs_grading($cm));
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.5]]);
        $this->assertSame(0, submissions::count_needs_grading($cm));
        grades::save($cm, [['userid' => $student->id, 'grade' => null]]);
        $this->assertSame(1, submissions::count_needs_grading($cm));
    }

    /**
     * The group of the page chooses the participants instead of the group in the session; 0 gives every group that the
     * user may see
     */
    public function test_get_participants_group(): void {
        global $SESSION;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $group3 = $generator->create_group(['courseid' => $course->id]);
        $users = [];
        foreach (['s1' => [$group1], 's2' => [$group2], 's3' => [$group3], 'teacher' => [$group1, $group2]] as $name => $groups) {
            $users[$name] = $generator->create_and_enrol($course, $name === 'teacher' ? 'teacher' : 'student');
            foreach ($groups as $group) {
                $generator->create_group_member(['groupid' => $group->id, 'userid' => $users[$name]->id]);
            }
        }
        $users['editor'] = $generator->create_and_enrol($course, 'editingteacher');
        $ids = fn(?int $groupid) => array_column(submissions::get_participants($cm, $groupid), 'userid');

        $this->setUser($users['editor']);
        // The group selected above the frame, as groups_get_activity_group() keeps it for a user who can access all groups.
        $SESSION->activegroup[$course->id] = [SEPARATEGROUPS => [], VISIBLEGROUPS => [], 'aag' => [$cm->groupingid => $group1->id]];
        $this->assertEquals([$users['s1']->id], $ids(null));
        $this->assertEquals([$users['s2']->id], $ids($group2->id));
        $this->assertEqualsCanonicalizing([$users['s1']->id, $users['s2']->id, $users['s3']->id], $ids(0));

        $this->setUser($users['teacher']);
        $this->assertEqualsCanonicalizing([$users['s1']->id, $users['s2']->id], $ids(0));
        $this->assertEquals([$users['s2']->id], $ids($group2->id));
    }

    /**
     * Creating the shared submission that another request created is not an error
     */
    public function test_create_shared_exists(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        [, $cm, $student] = $this->create_graded_activity();

        submissions::create_shared($cm, $student->id);
        submissions::create_shared($cm, $student->id);
        submissions::prepare_shared($cm, $student->id);
        $this->assertSame(1, $DB->count_records('miniapp_submission', ['miniappid' => $cm->instance]));
    }
}
