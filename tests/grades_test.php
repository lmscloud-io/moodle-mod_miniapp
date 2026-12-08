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
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_update_grades')]
/**
 * Tests for the grades that teachers give to users
 *
 * @covers     \mod_miniapp\grades
 * @covers     \mod_miniapp\event\grade_updated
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
     * @param string $errorcode
     * @param callable $call
     */
    private function assert_error(string $errorcode, callable $call): void {
        try {
            $call();
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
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

        $result = grades::save($cm, [['userid' => $student->id, 'grade' => 0.8, 'feedback' => 'Good']]);
        $record = $DB->get_record('miniapp_grade', ['miniappid' => $cm->instance, 'userid' => $student->id]);
        $this->assertEquals([$student->id => $record], $result);
        $this->assertEquals(0.8, (float)$record->grade);
        $this->assertSame('Good', $record->feedback);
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
        $sent = $messages->get_messages();
        $this->assertCount(1, $sent);
        $this->assertEquals($student->id, $sent[0]->useridto);
        $this->assertSame('attemptgraded', $sent[0]->eventtype);

        // The same grade again changes nothing: no event and no message.
        $messages->clear();
        $events->clear();
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.8, 'feedback' => 'Good']]);
        $this->assertCount(0, $gradeevents());
        $this->assertCount(0, $messages->get_messages());

        // Without feedback, the grade keeps its feedback; a new feedback is a change.
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.8]]);
        $this->assertCount(0, $gradeevents());
        grades::save($cm, [['userid' => $student->id, 'grade' => 0.8, 'feedback' => 'Better']]);
        $this->assertCount(1, $gradeevents());
        $this->assertCount(1, $messages->get_messages());
        $this->assertSame([8.0, 'Better'], self::get_gradebook($cm, $student->id));

        // Clearing the grade deletes it with its feedback, and sends no message.
        $messages->clear();
        $events->clear();
        $this->assertSame([$student->id => null], grades::save($cm, [['userid' => $student->id, 'grade' => null]]));
        $this->assertFalse($DB->record_exists('miniapp_grade', ['miniappid' => $cm->instance]));
        $this->assertSame([null, null], self::get_gradebook($cm, $student->id));
        $this->assertCount(1, $gradeevents());
        $this->assertCount(0, $messages->get_messages());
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
        $this->assertSame([9.0, 'Great'], self::get_gradebook($cm, $student->id));
        // A new submission does not change it.
        submissions::finish($cm, submissions::start($cm, $student->id), null, 1.0);
        $this->assertSame([9.0, 'Great'], self::get_gradebook($cm, $student->id));

        grades::save($cm, [['userid' => $student->id, 'grade' => null]]);
        $this->assertSame([10.0, null], self::get_gradebook($cm, $student->id));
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
        grades::save($cm, [['userid' => $student->id, 'grade' => grades::from_points($miniapp, 7), 'feedback' => 'Seven']]);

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

        // With a scale, the grades do not go to the gradebook.
        $miniapp->grade = -$this->getDataGenerator()->create_scale()->id;
        $this->assertSame([], submissions::get_user_grades($miniapp));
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
            $this->assert_error('gradeunknownuser', fn() => grades::save($cm, [$valid, ['userid' => $userid, 'grade' => 1.0]]));
        }
        foreach ([1.5, -0.1] as $grade) {
            $this->assert_error('codingerror', fn() => grades::save($cm, [$valid, ['userid' => $student->id, 'grade' => $grade]]));
        }
        $this->assert_error('codingerror', fn() => grades::save($cm, [$valid, $valid]));
        $this->assertFalse($DB->record_exists('miniapp_grade', []));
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
        $this->assert_error('gradenotpoints', fn() => grades::from_points($miniapp, 5));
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
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
    }
}
