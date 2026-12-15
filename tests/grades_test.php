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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\grades::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\event\grade_updated::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\task\send_grade_messages::class)]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_update_grades')]
/**
 * Tests for the grades that teachers give to users
 *
 * @covers     \mod_miniapp\grades
 * @covers     \mod_miniapp\event\grade_updated
 * @covers     \mod_miniapp\task\send_grade_messages
 * @covers     ::miniapp_update_grades
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class grades_test extends \advanced_testcase {
    /**
     * Creates an activity graded out of 10, and a student and a teacher
     *
     * @param array $options more fields of the activity
     * @return array [course, \cm_info, student, teacher]
     */
    private function create_graded_activity(array $options = []): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        require_once($CFG->libdir . '/completionlib.php');
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', $options + ['course' => $course->id, 'grade' => 10]);
        return [$course, get_fast_modinfo($course)->get_cm($miniapp->cmid), $student, $teacher];
    }

    /**
     * The gradebook grade and feedback of a user
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array [grade or null, feedback or null]
     */
    private static function get_gradebook(\cm_info $cm, int $userid): array {
        $grades = grade_get_grades($cm->course, 'mod', 'miniapp', $cm->instance, $userid);
        $grade = $grades->items[0]->grades[$userid];
        return [$grade->grade === null ? null : (float)$grade->grade, $grade->feedback];
    }

    /**
     * Asserts that a call fails with an error
     *
     * @param string $expected the error code of a translated error, or a part of the message of an api_exception
     * @param callable $call
     * @return \moodle_exception the error
     */
    private function assert_error(string $expected, callable $call): \moodle_exception {
        try {
            $call();
        } catch (\moodle_exception $e) {
            if ($e instanceof api_exception) {
                $this->assertStringContainsString($expected, $e->getMessage());
            } else {
                $this->assertSame($expected, $e->errorcode);
            }
            return $e;
        }
        $this->fail('Exception expected');
    }

    /**
     * The messages that a sink caught, after the tasks that send the notifications of grades ran
     *
     * @param \phpunit_message_sink $sink
     * @return \stdClass[]
     */
    private function get_sent(\phpunit_message_sink $sink): array {
        $this->runAdhocTasks(task\send_grade_messages::class);
        return $sink->get_messages();
    }

    /**
     * The grade_updated events that a sink caught
     *
     * @param \phpunit_event_sink $sink
     * @return event\grade_updated[]
     */
    private static function grade_events(\phpunit_event_sink $sink): array {
        return array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\grade_updated));
    }

    /**
     * A teacher gives a grade to a student without a submission, changes it and clears it: the gradebook, the event
     * and the message follow, and nothing happens when nothing changes
     */
    public function test_save(): void {
        global $DB;
        $this->resetAfterTest();
        [, $cm, $student, $teacher] = $this->create_graded_activity();
        $this->setUser($teacher);
        $messages = $this->redirectMessages();
        $events = $this->redirectEvents();
        $gradeevents = fn() => array_values(array_filter($events->get_events(), fn($e) => $e instanceof event\grade_updated));

        $result = grades::save($cm, [['userid' => $student->id, 'grade' => 0.8, 'feedback' => 'Good', 'released' => true]]);
        $record = $DB->get_record('miniapp_grade', ['miniappid' => $cm->instance, 'userid' => $student->id]);
        $this->assertEquals([$student->id => $record], $result);
        $this->assertEquals(0.8, (float)$record->grade);
        $this->assertSame('Good', $record->feedback);
        $this->assertEquals(1, $record->released);
        $this->assertNull($record->graderdata);
        $this->assertNull($record->studentdata);
        $this->assertEquals($record->timegraded, $record->timemodified);
        $this->assertEquals($teacher->id, $record->graderid);
        $this->assertGreaterThan(0, (int)$record->timegraded);
        $this->assertEquals([$student->id => $record], grades::get($cm->instance));
        $this->assertSame([8.0, 'Good'], self::get_gradebook($cm, $student->id));
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'miniapp', 'iteminstance' => $cm->instance]);
        $this->assertEquals(
            $teacher->id,
            $DB->get_field('grade_grades', 'usermodified', ['itemid' => $item->id, 'userid' => $student->id])
        );
        $this->assertCount(1, $gradeevents());
        $this->assertEquals($student->id, $gradeevents()[0]->relateduserid);
        $this->assertEquals($teacher->id, $gradeevents()[0]->userid);
        $this->assertEquals($record->id, $gradeevents()[0]->objectid);
        $this->assertSame(['deleted' => false, 'released' => true], $gradeevents()[0]->other);
        $sent = $this->get_sent($messages);
        $this->assertCount(1, $sent);
        $this->assertEquals($student->id, $sent[0]->useridto);
        $this->assertSame('attemptgraded', $sent[0]->eventtype);

        // The same grade again changes nothing: no event and no message.
        $messages->clear();
        $events->clear();
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.8, 'feedback' => 'Good']]);
        $this->assertCount(0, $gradeevents());
        $this->assertCount(0, $this->get_sent($messages));

        // Without feedback, the grade keeps its feedback; a new feedback is a change.
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.8]]);
        $this->assertCount(0, $gradeevents());
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.8, 'feedback' => 'Better']]);
        $this->assertCount(1, $gradeevents());
        $this->assertCount(1, $this->get_sent($messages));
        $this->assertSame([8.0, 'Better'], self::get_gradebook($cm, $student->id));

        // Clearing the grade and its feedback deletes the record, and sends no message.
        $messages->clear();
        $events->clear();
        $result = grades::save($cm, [['userid' => $student->id, 'grade' => null, 'feedback' => null]]);
        $this->assertSame([$student->id => null], $result);
        $this->assertFalse($DB->record_exists('miniapp_grade', ['miniappid' => $cm->instance]));
        $this->assertSame([null, null], self::get_gradebook($cm, $student->id));
        $this->assertCount(1, $gradeevents());
        $this->assertSame(['deleted' => true, 'released' => false], $gradeevents()[0]->other);
        $this->assertCount(0, $this->get_sent($messages));
    }

    /**
     * The grade that a teacher gives replaces the grade from the submissions, which comes back when it is cleared
     */
    public function test_save_replaces_submissions(): void {
        $this->resetAfterTest();
        [, $cm, $student, $teacher] = $this->create_graded_activity();
        submissions::finish($cm, submissions::start($cm, $student->id), null, 0.5);
        $this->assertSame([5.0, null], self::get_gradebook($cm, $student->id));
        $this->setUser($teacher);

        grades::save($cm, [['userid' => $student->id, 'grade' => 0.9, 'feedback' => 'Great']]);
        $this->assertSame([5.0, null], self::get_gradebook($cm, $student->id));
        grades::save($cm, [['userid' => $student->id, 'released' => true]]);
        $this->assertSame([9.0, 'Great'], self::get_gradebook($cm, $student->id));
        // A new submission does not change it.
        submissions::finish($cm, submissions::start($cm, $student->id), null, 1.0);
        $this->assertSame([9.0, 'Great'], self::get_gradebook($cm, $student->id));

        grades::save($cm, [['userid' => $student->id, 'grade' => null]]);
        $this->assertSame([10.0, null], self::get_gradebook($cm, $student->id));
    }

    /**
     * A new grade is a draft that only the release sends to the gradebook, and taking the release back removes it
     */
    public function test_save_draft_and_release(): void {
        global $DB;
        $this->resetAfterTest();
        [, $cm, $student, $teacher] = $this->create_graded_activity();
        $this->setUser($teacher);
        $messages = $this->redirectMessages();
        $events = $this->redirectEvents();

        grades::save($cm, [['userid' => $student->id, 'grade' => 0.6, 'feedback' => 'Draft']]);
        $this->assertEquals(0, $DB->get_field('miniapp_grade', 'released', ['userid' => $student->id]));
        $this->assertSame([null, null], self::get_gradebook($cm, $student->id));
        $this->assertCount(0, $this->get_sent($messages));
        $this->assertSame(['deleted' => false, 'released' => false], self::grade_events($events)[0]->other);

        $events->clear();
        grades::save($cm, [['userid' => $student->id, 'released' => true]]);
        $this->assertSame([6.0, 'Draft'], self::get_gradebook($cm, $student->id));
        $this->assertCount(1, $this->get_sent($messages));
        $this->assertSame(['deleted' => false, 'released' => true], self::grade_events($events)[0]->other);

        $events->clear();
        grades::save($cm, [['userid' => $student->id, 'released' => false]]);
        $this->assertSame([null, null], self::get_gradebook($cm, $student->id));
        $this->assertCount(1, $this->get_sent($messages));
        $this->assertSame(['deleted' => false, 'released' => false], self::grade_events($events)[0]->other);
        $this->assertEquals(0.6, (float)$DB->get_field('miniapp_grade', 'grade', ['userid' => $student->id]));
    }

    /**
     * The student gets a message when a grade becomes visible or a visible grade or its comment changes, and only then
     */
    public function test_save_messages(): void {
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity();
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($teacher);
        $messages = $this->redirectMessages();
        $count = function (array $entry) use ($cm, $messages, $student): int {
            $messages->clear();
            grades::save($cm, [$entry + ['userid' => $student->id]]);
            return count($this->get_sent($messages));
        };

        $this->assertSame(0, $count(['grade' => 0.5]), 'A draft');
        $this->assertSame(1, $count(['released' => true]), 'Releasing a draft');
        $this->assertSame(1, $count(['grade' => 0.6]), 'A change of a released grade');
        $this->assertSame(1, $count(['feedback' => 'Better']), 'A change of the comment of a released grade');
        $this->assertSame(0, $count(['released' => true]), 'Releasing a released grade');
        $this->assertSame(0, $count(['graderdata' => ['a' => 1], 'studentdata' => ['b' => 2]]), 'A change of the data');
        $this->assertSame(0, $count(['released' => false]), 'Taking a release back');
        $this->assertSame(0, $count(['grade' => 0.7]), 'A change of a draft');
        $this->assertSame(1, $count(['released' => true]), 'Releasing again');
        $this->assertSame(0, $count(['grade' => null]), 'Clearing a released grade');
        $this->assertSame(0, $count(['grade' => null, 'feedback' => null]), 'Nothing to change');

        $messages->clear();
        grades::save($cm, [['userid' => $other->id, 'grade' => 1.0, 'released' => true]]);
        $sent = $this->get_sent($messages);
        $this->assertCount(1, $sent, 'A grade saved released');
        $this->assertEquals($other->id, $sent[0]->useridto);
    }

    /**
     * The messages wait for the next run of the tasks, which sends none for a grade that is no longer visible
     */
    public function test_save_messages_queued(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity();
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($teacher);
        $messages = $this->redirectMessages();

        grades::save($cm, [
            ['userid' => $student->id, 'grade' => 0.5, 'released' => true],
            ['userid' => $other->id, 'grade' => 0.6, 'released' => true],
        ]);
        $this->assertCount(0, $messages->get_messages());
        grades::save($cm, [['userid' => $other->id, 'released' => false]]);
        $sent = $this->get_sent($messages);
        $this->assertCount(1, $sent);
        $this->assertEquals($student->id, $sent[0]->useridto);
        $this->assertSame('attemptgraded', $sent[0]->eventtype);

        // An activity deleted before the task runs gets no message.
        $messages->clear();
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.7]]);
        $DB->delete_records('course_modules', ['id' => $cm->id]);
        $this->assertCount(0, $this->get_sent($messages));
    }

    /**
     * Releasing a grade keeps the grade, the comment, the data and the grader, and changes the time of the record
     */
    public function test_save_release_only(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity();
        $other = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        grades::save($cm, [[
            'userid' => $student->id, 'grade' => 0.7, 'feedback' => 'Fine',
            'graderdata' => ['marker' => 1], 'studentdata' => ['rubric' => [3, 2]],
        ]]);
        $DB->set_field('miniapp_grade', 'timegraded', 100, ['userid' => $student->id]);
        $DB->set_field('miniapp_grade', 'timemodified', 100, ['userid' => $student->id]);

        $this->setUser($other);
        $result = grades::save($cm, [['userid' => $student->id, 'released' => true]]);
        $record = $DB->get_record('miniapp_grade', ['userid' => $student->id]);
        $this->assertEquals([$student->id => $record], $result);
        $this->assertEquals(1, $record->released);
        $this->assertEquals(0.7, (float)$record->grade);
        $this->assertSame('Fine', $record->feedback);
        $this->assertSame('{"marker":1}', $record->graderdata);
        $this->assertSame('{"rubric":[3,2]}', $record->studentdata);
        $this->assertEquals($teacher->id, $record->graderid);
        $this->assertEquals(100, $record->timegraded);
        $this->assertGreaterThan(100, (int)$record->timemodified);
        $this->assertSame([7.0, 'Fine'], self::get_gradebook($cm, $student->id));
    }

    /**
     * The data of the app merge at the top level, and a record without a grade, comment or data is deleted
     */
    public function test_save_data_merge(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity();
        $other = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $events = $this->redirectEvents();
        $field = fn(string $name) => $DB->get_field('miniapp_grade', $name, ['userid' => $student->id]);
        $this->setUser($teacher);

        // The data alone create a record without a grade and without a grader.
        grades::save($cm, [['userid' => $student->id, 'graderdata' => ['m1' => ['criteria' => [3, 2]]]]]);
        $record = $DB->get_record('miniapp_grade', ['userid' => $student->id]);
        $this->assertNull($record->grade);
        $this->assertNull($record->feedback);
        $this->assertEquals(0, $record->released);
        $this->assertEquals(0, $record->graderid);
        $this->assertEquals(0, $record->timegraded);
        $this->assertGreaterThan(0, (int)$record->timemodified);
        $this->assertSame('{"m1":{"criteria":[3,2]}}', $record->graderdata);
        $this->assertNull($record->studentdata);
        $this->assertCount(1, self::grade_events($events));
        $this->assertSame([null, null], self::get_gradebook($cm, $student->id));

        // Another grader adds a key: both stay, and the grader of the record does not change.
        $events->clear();
        $this->setUser($other);
        grades::save($cm, [['userid' => $student->id, 'graderdata' => ['m2' => 5]]]);
        $this->assertSame('{"m1":{"criteria":[3,2]},"m2":5}', $field('graderdata'));
        $this->assertEquals(0, $field('graderid'));
        $this->assertCount(1, self::grade_events($events));

        // A key with null is removed; an empty array changes nothing; keys that are numbers stay keys of an object.
        grades::save($cm, [['userid' => $student->id, 'graderdata' => ['m1' => null]]]);
        $this->assertSame('{"m2":5}', $field('graderdata'));
        $events->clear();
        grades::save($cm, [['userid' => $student->id, 'graderdata' => []]]);
        $this->assertCount(0, self::grade_events($events));
        grades::save($cm, [['userid' => $student->id, 'studentdata' => [0 => 'first', 12 => 'marker']]]);
        $this->assertSame('{"0":"first","12":"marker"}', $field('studentdata'));
        $this->assertSame([0 => 'first', 12 => 'marker'], json_decode($field('studentdata'), true));

        // Null clears the field, and the other one stays.
        grades::save($cm, [['userid' => $student->id, 'graderdata' => null]]);
        $this->assertNull($field('graderdata'));
        $this->assertSame('{"0":"first","12":"marker"}', $field('studentdata'));

        // Data of 16384 bytes are accepted.
        grades::save($cm, [['userid' => $student->id, 'graderdata' => ['x' => str_repeat('a', 16376)]]]);
        $this->assertSame(16384, strlen($field('graderdata')));

        // Removing the last keys of both fields deletes the record.
        $events->clear();
        $result = grades::save($cm, [['userid' => $student->id, 'graderdata' => ['x' => null], 'studentdata' => null]]);
        $this->assertSame([$student->id => null], $result);
        $this->assertFalse($DB->record_exists('miniapp_grade', []));
        $this->assertSame(['deleted' => true, 'released' => false], self::grade_events($events)[0]->other);
    }

    /**
     * Saving grades waits for the lock of the activity, and fails without saving when another save holds it
     */
    public function test_save_locked(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [, $cm, $student, $teacher] = $this->create_graded_activity();
        // The default factories give the lock again to the same process; this one refuses a second owner.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $this->setUser($teacher);
        $grades = new class extends grades {
            /** @var int Seconds to wait for the lock */
            protected const LOCK_TIMEOUT = 0;
        };
        $entries = [['userid' => $student->id, 'grade' => 0.5]];

        $lock = \core\lock\lock_config::get_lock_factory('mod_miniapp')->get_lock('grades' . $cm->instance, 0);
        $this->assertNotFalse($lock);
        try {
            $this->assert_error('gradelocked', fn() => $grades::save($cm, $entries));
        } finally {
            $lock->release();
        }
        $this->assertFalse($DB->record_exists('miniapp_grade', []));

        $grades::save($cm, $entries);
        $this->assertTrue($DB->record_exists('miniapp_grade', ['userid' => $student->id]));
    }

    /**
     * The gradebook gets the grades that teachers gave, also of users without submissions, and the points of a
     * fraction with many decimals
     */
    public function test_get_user_grades(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity(['grade' => 30]);
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        submissions::finish($cm, submissions::start($cm, $other->id), null, 0.5);
        $this->setUser($teacher);
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance]);
        grades::save($cm, [
            ['userid' => $student->id, 'grade' => grades::from_points($miniapp, 7), 'feedback' => 'Seven', 'released' => true],
        ]);

        $grades = submissions::get_user_grades($miniapp);
        $this->assertEqualsCanonicalizing([$student->id, $other->id], array_keys($grades));
        $this->assertSame(7.0, $grades[$student->id]->rawgrade);
        $this->assertSame('Seven', $grades[$student->id]->feedback);
        $this->assertEquals(FORMAT_PLAIN, $grades[$student->id]->feedbackformat);
        $this->assertEquals($teacher->id, $grades[$student->id]->usermodified);
        $this->assertGreaterThan(0, $grades[$student->id]->dategraded);
        $this->assertEquals(15.0, $grades[$other->id]->rawgrade);
        $this->assertNull($grades[$other->id]->feedback);
        $this->assertEquals([$student->id], array_keys(submissions::get_user_grades($miniapp, $student->id)));
        $this->assertSame([7.0, 'Seven'], self::get_gradebook($cm, $student->id));

        // A draft and data without a grade leave the grade from the submissions, also when all grades are updated after
        // a change of the maximum grade.
        $third = $this->getDataGenerator()->create_and_enrol($course, 'student');
        submissions::finish($cm, submissions::start($cm, $third->id), null, 1.0);
        grades::save($cm, [
            ['userid' => $other->id, 'grade' => 0.2, 'feedback' => 'Draft'],
            ['userid' => $third->id, 'studentdata' => ['rubric' => 1]],
        ]);
        $grades = submissions::get_user_grades($miniapp);
        $this->assertEquals(15.0, $grades[$other->id]->rawgrade);
        $this->assertNull($grades[$other->id]->feedback);
        $this->assertEquals(30.0, $grades[$third->id]->rawgrade);
        $miniapp->grade = 20;
        $DB->update_record('miniapp', $miniapp);
        $miniapp->cmidnumber = $cm->idnumber;
        miniapp_update_grades($miniapp);
        $this->assertSame([10.0, null], self::get_gradebook($cm, $other->id));
        $this->assertSame([20.0, null], self::get_gradebook($cm, $third->id));
        $this->assertSame([round(7 / 30 * 20, 5), 'Seven'], self::get_gradebook($cm, $student->id));

        // With a scale, the grades do not go to the gradebook.
        $miniapp->grade = -$this->getDataGenerator()->create_scale()->id;
        $this->assertSame([], submissions::get_user_grades($miniapp));
    }

    /**
     * The student gets the data for the student at once, and the grade and the comment once they are released
     */
    public function test_export_for_student(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity();
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance]);
        $this->setUser($teacher);
        $this->assertNull(grades::export_for_student($miniapp, $student->id));

        grades::save($cm, [
            ['userid' => $student->id, 'grade' => 0.6, 'feedback' => 'Draft', 'graderdata' => ['marker' => 1],
                'studentdata' => ['0' => 'first']],
            ['userid' => $other->id, 'grade' => 0.5, 'feedback' => 'Hidden'],
        ]);
        $studentdata = (object)['0' => 'first'];
        $draft = ['grade' => null, 'maxgrade' => 10, 'comment' => null, 'studentdata' => $studentdata, 'overridden' => false];
        $this->assertEquals($draft, grades::export_for_student($miniapp, $student->id));
        $this->assertSame('{"0":"first"}', json_encode(grades::export_for_student($miniapp, $student->id)['studentdata']));
        $this->assertNull(grades::export_for_student($miniapp, $other->id));
        $record = grades::get($cm->instance)[$student->id];
        $draftpart = ['grade' => null, 'feedback' => null, 'timegraded' => null, 'studentdata' => $studentdata];
        $this->assertEquals($draftpart, grades::get_student_part($record));

        grades::save($cm, [['userid' => $student->id, 'released' => true]]);
        $released = ['grade' => 6.0, 'maxgrade' => 10, 'comment' => 'Draft', 'studentdata' => $studentdata, 'overridden' => false];
        $this->assertEquals($released, grades::export_for_student($miniapp, $student->id));
        $this->assertEquals($draft, grades::export_for_student($miniapp, $student->id, false));
        $record = grades::get($cm->instance)[$student->id];
        $part = ['grade' => 0.6, 'feedback' => 'Draft', 'timegraded' => (int)$record->timegraded, 'studentdata' => $studentdata];
        $this->assertEquals($part, grades::get_student_part($record));
        $this->assertNull(grades::get_student_part(grades::get($cm->instance)[$other->id]));

        // Without a grade in points, the data still come.
        $DB->set_field('miniapp', 'grade', -$this->getDataGenerator()->create_scale()->id, ['id' => $cm->instance]);
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance]);
        grades::save($cm, [['userid' => $other->id, 'grade' => null, 'feedback' => null, 'studentdata' => ['a' => 1]]]);
        $nopoints = ['grade' => null, 'maxgrade' => 0, 'comment' => null, 'studentdata' => (object)['a' => 1],
            'overridden' => false];
        $this->assertEquals($nopoints, grades::export_for_student($miniapp, $other->id));
    }

    /**
     * Only users who grade can save grades, of the participants they can see; a wrong entry saves nothing
     */
    public function test_save_checks(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity(['groupmode' => SEPARATEGROUPS]);
        $cm = get_fast_modinfo($course)->get_cm($cm->id);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);
        $other = $generator->create_and_enrol($course, 'student');
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $other->id]);
        $othergroup = $generator->create_and_enrol($course, 'student');
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $othergroup->id]);
        $notenrolled = $generator->create_user();

        $this->setUser($student);
        try {
            grades::save($cm, [['userid' => $student->id, 'grade' => 1.0]]);
            $this->fail('Exception expected');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }

        $this->setUser($teacher);
        $valid = ['userid' => $student->id, 'grade' => 1.0];
        foreach ([$othergroup->id, $notenrolled->id, $teacher->id] as $userid) {
            $this->assert_error('is not a participant', fn() => grades::save($cm, [$valid, ['userid' => $userid, 'grade' => 1.0]]));
        }
        foreach ([1.5, -0.1] as $grade) {
            $this->assert_error('codingerror', fn() => grades::save($cm, [$valid, ['userid' => $student->id, 'grade' => $grade]]));
        }
        $this->assert_error('codingerror', fn() => grades::save($cm, [$valid, $valid]));
        $release = ['userid' => $other->id, 'released' => true];
        $this->assert_error(
            'The user with id ' . $other->id . ' has no grade to release.',
            fn() => grades::save($cm, [$valid, $release])
        );
        $large = ['userid' => $other->id, 'studentdata' => ['x' => str_repeat('a', 16377)]];
        $this->assert_error('The grading data of a user are larger than', fn() => grades::save($cm, [$valid, $large]));
        $this->assertFalse($DB->record_exists('miniapp_grade', []));
    }

    /**
     * The call of the app changes the grades in points: each key that is sent, and only those
     */
    public function test_handle_call(): void {
        global $DB;
        $this->resetAfterTest();
        [, $cm, $student, $teacher] = $this->create_graded_activity();
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance]);
        $field = fn(string $name) => $DB->get_field('miniapp_grade', $name, ['userid' => $student->id]);
        $call = fn(array $entry) => grades::handle_call($cm, $miniapp, ['grades' => [['userid' => (int)$student->id] + $entry]]);
        $this->setUser($teacher);

        $call(['grade' => 8.5, 'comment' => '  Well done ', 'graderdata' => ['marker' => ['criteria' => [3, 2]]],
            'studentdata' => ['rubric' => [3, 2]], 'released' => true]);
        $this->assertEquals(0.85, (float)$field('grade'));
        $this->assertSame('Well done', $field('feedback'));
        $this->assertSame('{"marker":{"criteria":[3,2]}}', $field('graderdata'));
        $this->assertSame('{"rubric":[3,2]}', $field('studentdata'));
        $this->assertEquals(1, $field('released'));
        $this->assertSame([8.5, 'Well done'], self::get_gradebook($cm, $student->id));

        // Keys left out keep their values; an empty comment clears it; {} changes nothing.
        $call(['comment' => '', 'graderdata' => [], 'grade' => 7]);
        $this->assertEquals(0.7, (float)$field('grade'));
        $this->assertNull($field('feedback'));
        $this->assertSame('{"marker":{"criteria":[3,2]}}', $field('graderdata'));
        $this->assertSame('{"rubric":[3,2]}', $field('studentdata'));
        $this->assertEquals(1, $field('released'));
        $this->assertSame([7.0, null], self::get_gradebook($cm, $student->id));

        // A grade of null takes the release back and keeps the data.
        $call(['grade' => null]);
        $this->assertNull($field('grade'));
        $this->assertEquals(0, $field('released'));
        $this->assertSame([null, null], self::get_gradebook($cm, $student->id));
        $call(['graderdata' => null, 'studentdata' => null]);
        $this->assertFalse($DB->record_exists('miniapp_grade', []));
    }

    /**
     * An activity that is not graded in points takes the data, the comment and drafts, but no grade
     */
    public function test_handle_call_not_points(): void {
        global $DB;
        $this->resetAfterTest();
        [, $cm, $student, $teacher] = $this->create_graded_activity(['grade' => -$this->getDataGenerator()->create_scale()->id]);
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance]);
        $this->setUser($teacher);
        $entry = ['userid' => (int)$student->id, 'grade' => null, 'comment' => 'Note', 'graderdata' => ['a' => 1],
            'studentdata' => ['b' => 2], 'released' => false];
        grades::handle_call($cm, $miniapp, ['grades' => [$entry]]);
        $record = $DB->get_record('miniapp_grade', ['userid' => $student->id]);
        $this->assertNull($record->grade);
        $this->assertSame('Note', $record->feedback);
        $this->assertSame('{"a":1}', $record->graderdata);
        $this->assertSame('{"b":2}', $record->studentdata);
        $this->assert_error(
            'not graded in points',
            fn() => grades::handle_call($cm, $miniapp, ['grades' => [['grade' => 5] + $entry]])
        );
        $this->assert_error(
            'has no grade to release',
            fn() => grades::handle_call($cm, $miniapp, ['grades' => [['released' => true] + $entry]])
        );
    }

    /**
     * The call of the app needs the capability to grade and checks its data, saving nothing when an entry is wrong
     */
    public function test_handle_call_checks(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity(['groupmode' => SEPARATEGROUPS]);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $other = $generator->create_and_enrol($course, 'student');
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $other->id]);
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance]);
        $set = fn(mixed $data) => grades::handle_call($cm, $miniapp, $data);
        $valid = ['userid' => (int)$student->id, 'grade' => 5];
        $this->setUser($teacher);

        $invalid = [
            'x',
            [],
            ['grades' => []],
            ['grades' => $valid],
            ['grades' => [$valid], 'more' => 1],
            ['grades' => [['userid' => (int)$student->id]]],
            ['grades' => [['userid' => (string)$student->id, 'grade' => 5]]],
            ['grades' => [$valid + ['mark' => 1]]],
            ['grades' => [$valid, $valid]],
            ['grades' => ['x']],
            ['grades' => [$valid + ['released' => 1]]],
            ['grades' => [$valid + ['released' => null]]],
        ];
        foreach ($invalid as $data) {
            $this->assert_error('The data must be an object', fn() => $set($data));
        }
        foreach ([11, -1, '5', true] as $grade) {
            $this->assert_error('gradeoutofrange', fn() => $set(['grades' => [['grade' => $grade] + $valid]]));
        }
        foreach ([str_repeat('a', 5001), 5, ['x']] as $comment) {
            $this->assert_error('gradecomment', fn() => $set(['grades' => [$valid + ['comment' => $comment]]]));
        }
        foreach ([[1, 2], 'x', 5, true] as $data) {
            $this->assert_error('must be a JSON object', fn() => $set(['grades' => [$valid + ['graderdata' => $data]]]));
            $this->assert_error('must be a JSON object', fn() => $set(['grades' => [$valid + ['studentdata' => $data]]]));
        }
        $this->assert_error(
            'is not a participant',
            fn() => $set(['grades' => [$valid, ['userid' => (int)$other->id, 'grade' => 5]]])
        );
        $this->assertFalse($DB->record_exists('miniapp_grade', []));

        // Without the capability.
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/miniapp:grade', CAP_PROHIBIT, $roleid, $cm->context->id);
        try {
            $set(['grades' => [$valid]]);
            $this->fail('Exception expected');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
    }

    /**
     * The gradebook has the last word: an overridden or locked grade replaces the grade in the student view, a hidden
     * grade is not shown, and neither gets a notification
     */
    public function test_gradebook_overrides(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity();
        [$other, $locked, $new] = array_map(fn() => $this->getDataGenerator()->create_and_enrol($course, 'student'), [1, 2, 3]);
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance]);
        $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'miniapp', 'iteminstance' => $cm->instance]);
        $this->setUser($teacher);
        $messages = $this->redirectMessages();
        grades::save($cm, [
            ['userid' => $student->id, 'grade' => 0.6, 'feedback' => 'Fine', 'studentdata' => ['a' => 1], 'released' => true],
            ['userid' => $locked->id, 'grade' => 0.5, 'released' => true],
        ]);
        $this->assertCount(2, $this->get_sent($messages));

        // An overridden grade comes from the gradebook, with its feedback as text, also without a grade from the app.
        $item->update_final_grade($student->id, 9, 'gradebook', '<p>Set by hand</p>', FORMAT_HTML);
        $item->update_final_grade($other->id, 4, 'gradebook');
        $studentdata = (object)['a' => 1];
        $overridden = ['grade' => 9.0, 'maxgrade' => 10, 'comment' => 'Set by hand', 'studentdata' => $studentdata,
            'overridden' => true];
        $this->assertEquals($overridden, grades::export_for_student($miniapp, $student->id));
        $otherexport = ['grade' => 4.0, 'maxgrade' => 10, 'comment' => null, 'studentdata' => null, 'overridden' => true];
        $this->assertEquals($otherexport, grades::export_for_student($miniapp, $other->id));
        // With the review "none", the grade is left out as before.
        $nograde = ['grade' => null, 'maxgrade' => 10, 'comment' => null, 'studentdata' => $studentdata, 'overridden' => false];
        $this->assertEquals($nograde, grades::export_for_student($miniapp, $student->id, false));
        $this->assertNull(grades::export_for_student($miniapp, $other->id, false));

        // A change of an overridden grade is saved without a notification, and the gradebook keeps the override.
        $messages->clear();
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.7]]);
        $this->assertCount(0, $this->get_sent($messages));
        $this->assertSame([9.0, '<p>Set by hand</p>'], self::get_gradebook($cm, $student->id));
        $this->assertEquals(0.7, (float)grades::get($cm->instance)[$student->id]->grade);

        // A locked grade stays as it is in the gradebook and in the student view, without a notification.
        \grade_grade::fetch(['itemid' => $item->id, 'userid' => $locked->id])->set_locked(1);
        grades::save($cm, [['userid' => $locked->id, 'grade' => 0.8]]);
        $this->assertCount(0, $this->get_sent($messages));
        $lockedexport = ['grade' => 5.0, 'maxgrade' => 10, 'comment' => null, 'studentdata' => null, 'overridden' => true];
        $this->assertEquals($lockedexport, grades::export_for_student($miniapp, $locked->id));

        // A hidden grade is not shown, and a hidden item hides every grade, without notifications.
        \grade_grade::fetch(['itemid' => $item->id, 'userid' => $student->id])->set_hidden(1);
        $this->assertEquals($nograde, grades::export_for_student($miniapp, $student->id));
        $item->set_hidden(1);
        $this->assertNull(grades::export_for_student($miniapp, $other->id));
        grades::save($cm, [['userid' => $new->id, 'grade' => 1.0, 'released' => true]]);
        $this->assertCount(0, $this->get_sent($messages));
        $this->assertNull(grades::export_for_student($miniapp, $new->id));
    }

    /**
     * Grades in points convert to fractions of the maximum grade and back
     */
    public function test_points(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $cm] = $this->create_graded_activity(['grade' => 30]);
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance]);
        $this->assertEqualsWithDelta(7 / 30, grades::from_points($miniapp, 7), 1e-9);
        $this->assertSame(0.0, grades::from_points($miniapp, 0));
        $this->assertSame(1.0, grades::from_points($miniapp, 30.0));
        $this->assertSame(7.0, grades::to_points($miniapp, round(7 / 30, 7)));
        $this->assertNull(grades::to_points($miniapp, null));
        foreach ([-1, 30.5, '5', null, true] as $points) {
            $this->assert_error('gradeoutofrange', fn() => grades::from_points($miniapp, $points));
        }

        // Without a grade in points, there are no points.
        $miniapp->grade = -$this->getDataGenerator()->create_scale()->id;
        $this->assert_error('not graded in points', fn() => grades::from_points($miniapp, 5));
        $this->assertNull(grades::to_points($miniapp, 0.5));
    }

    /**
     * A grade from a teacher completes "Receive a grade" without a submission
     */
    public function test_completion_receive_grade(): void {
        $this->resetAfterTest();
        [$course, $cm, $student, $teacher] = $this->create_graded_activity([
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionusegrade' => 1,
        ]);
        $completion = new \completion_info($course);
        $this->assertEquals(COMPLETION_INCOMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
        $this->setUser($teacher);
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.5]]);
        $this->assertEquals(COMPLETION_INCOMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
        grades::save($cm, [['userid' => $student->id, 'released' => true]]);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
    }
}
