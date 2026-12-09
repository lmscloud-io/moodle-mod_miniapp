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

use mod_miniapp\constants;
use mod_miniapp\task\send_grade_messages;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/miniapp/backend/collaboration/tests/fixtures/board_calls.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
/**
 * Tests for the teacher view: the participation of the students and their grades
 *
 * @covers     \miniappbackend_collaboration\backend
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class teacher_test extends \advanced_testcase {
    use board_calls;

    /** @var string A collection of the participants and one of the contributors */
    const CONFIG = '{"collections": [
        {"id": "notes", "fields": {"t": {"type": "text"}}, "visible": ["t"]},
        {"id": "news", "fields": {"t": {"type": "text"}}, "write": ["contributors"], "visible": ["t"]}
    ]}';

    /** @var \stdClass */
    protected \stdClass $course;

    /** @var \cm_info */
    protected \cm_info $cm;

    /** @var backend */
    protected backend $backend;

    /** @var int[] group name => id */
    protected array $groups = [];

    /**
     * Skips the tests on a site without tool_realtime 2026120900 or later; creates a course with groups A and B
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
        foreach (['A', 'B'] as $name) {
            $this->groups[$name] = (int)$this->getDataGenerator()->create_group(['courseid' => $this->course->id,
                'name' => $name])->id;
        }
    }

    /**
     * Creates an activity graded out of 10 points and makes it the one of the calls
     *
     * @param int $groupmode
     */
    protected function create_activity(int $groupmode): void {
        global $DB;
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'backend' => 'collaboration', 'backendconfig' => self::CONFIG, 'groupmode' => $groupmode, 'grade' => 10]);
        $this->cm = get_fast_modinfo($this->course)->get_cm($miniapp->cmid);
        $this->backend = backend::create($DB->get_record('miniapp', ['id' => $miniapp->id]));
    }

    /**
     * Creates a user enrolled with a role, in groups
     *
     * @param string $role
     * @param string[] $groups names of groups
     * @param string $firstname
     * @return \stdClass
     */
    protected function create_user(string $role, array $groups = [], string $firstname = ''): \stdClass {
        $user = $this->getDataGenerator()->create_and_enrol($this->course, $role, $firstname ? ['firstname' => $firstname] : []);
        foreach ($groups as $name) {
            $this->getDataGenerator()->create_group_member(['groupid' => $this->groups[$name], 'userid' => $user->id]);
        }
        return $user;
    }

    /**
     * Logs a user in with a new session, so that no group is selected
     *
     * @param \stdClass $user
     */
    protected function login(\stdClass $user): void {
        global $SESSION;
        $this->setUser($user);
        $SESSION = new \stdClass();
    }

    /**
     * The students of a result by user id
     *
     * @param array $result with students
     * @return array[]
     */
    protected static function by_user(array $result): array {
        return array_column($result['students'], null, 'userid');
    }

    /**
     * The teacher reads the participants of the page's group with their counts for the whole activity
     */
    public function test_participants(): void {
        $this->create_activity(SEPARATEGROUPS);
        $student1 = $this->create_user('student', ['A']);
        $student2 = $this->create_user('student', ['A', 'B']);
        $student3 = $this->create_user('student', ['B']);
        $silent = $this->create_user('student', ['A']);
        $teacher = $this->create_user('editingteacher');
        [$a, $b] = [$this->groups['A'], $this->groups['B']];

        $this->login($student1);
        $note = $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']], $a);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'b']], $a);
        $this->login($student2);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'c']], $a);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'd']], $b);
        $this->login($student3);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'e']], $b);
        $this->login($teacher);
        $this->ok('write', ['collection' => 'news', 'values' => ['t' => 'f']], $a);
        $this->ok('hide', ['collection' => 'notes', 'id' => $note['id']], $a);

        $this->view = constants::VIEW_TEACHER;
        $students = self::by_user($this->ok('participation', [], $a));
        $this->assertEqualsCanonicalizing([$student1->id, $student2->id, $silent->id], array_keys($students));
        $this->assertSame(['userid', 'fullname', 'grade', 'comment', 'released', 'graderdata', 'studentdata', 'grader',
            'timegraded', 'timemodified', 'finalgrade', 'overridden', 'counts', 'lastwrite'], array_keys($students[$student1->id]));
        $this->assertSame(
            ['notes' => ['writes' => 2, 'hidden' => 1], 'news' => ['writes' => 0, 'hidden' => 0]],
            $students[$student1->id]['counts']
        );
        $this->assertGreaterThan(0, $students[$student1->id]['lastwrite']);
        $this->assertSame(
            ['notes' => ['writes' => 0, 'hidden' => 0], 'news' => ['writes' => 0, 'hidden' => 0]],
            $students[$silent->id]['counts']
        );
        $this->assertNull($students[$silent->id]['lastwrite']);
        $this->assertSame(2, $students[$student2->id]['counts']['notes']['writes']);

        // Under group B, the student of both groups has the same counts.
        $studentsb = self::by_user($this->ok('participation', [], $b));
        $this->assertEqualsCanonicalizing([$student2->id, $student3->id], array_keys($studentsb));
        $this->assertSame($students[$student2->id]['counts'], $studentsb[$student2->id]['counts']);

        // The initial data of the teacher view, on "All participants".
        $data = json_decode(json_encode($this->backend->get_init_data($this->cm, constants::VIEW_TEACHER)), true);
        $this->assertSame([true, 10], [$data['cangrade'], $data['maxgrade']]);
        $this->assertCount(4, $data['students']);
        $this->assertArrayNotHasKey('students', $this->backend->get_init_data($this->cm, constants::VIEW_STUDENT));
    }

    /**
     * Grades are saved as in the questionnaire, for participants who never wrote too, and never change a submission
     */
    public function test_setgrades(): void {
        global $DB;
        $this->create_activity(SEPARATEGROUPS);
        $writer = $this->create_user('student', ['A']);
        $silent = $this->create_user('student', ['A']);
        $other = $this->create_user('student', ['B']);
        $teacher = $this->create_user('teacher', ['A']);
        $a = $this->groups['A'];
        $this->login($writer);
        $this->ok('write', ['collection' => 'notes', 'values' => ['t' => 'a']], $a);
        $submission = $DB->get_record('miniapp_submission', ['userid' => $writer->id]);

        $this->login($teacher);
        $this->view = constants::VIEW_TEACHER;
        $messages = $this->redirectMessages();
        $students = self::by_user($this->ok('setgrades', ['grades' => [['userid' => (int)$silent->id, 'grade' => 7,
            'comment' => 'Good', 'studentdata' => ['badge' => 'gold']]]], $a));
        $this->assertEquals(
            [7, 'Good', false, ['badge' => 'gold'], null, false],
            array_values(array_intersect_key($students[$silent->id], array_flip(['grade', 'comment', 'released',
                'studentdata', 'finalgrade', 'overridden'])))
        );
        $this->assertFalse($DB->record_exists('miniapp_submission', ['userid' => $silent->id]));

        $students = self::by_user($this->ok('setgrades', ['grades' => [['userid' => (int)$silent->id, 'released' => true]]], $a));
        $this->assertTrue($students[$silent->id]['released']);
        $this->assertEquals(7, $students[$silent->id]['finalgrade']);
        $this->runAdhocTasks(send_grade_messages::class);
        $this->assertCount(1, $messages->get_messages());

        // Grading the writer leaves their submission as it was. The tasks ran as another user.
        $this->login($teacher);
        $this->ok('setgrades', ['grades' => [['userid' => (int)$writer->id, 'grade' => 5, 'released' => true]]], $a);
        $this->assertEquals($submission, $DB->get_record('miniapp_submission', ['userid' => $writer->id]));

        // A student of another group, with separate groups.
        $this->assertSame(get_string('gradeunknownuser', 'mod_miniapp', $other->id), $this->refused(
            'setgrades',
            ['grades' => [['userid' => (int)$other->id, 'grade' => 5]]],
            $a
        ));
        $this->view = constants::VIEW_STUDENT;
        $this->assertSame(get_string('backendactionnotsupported', 'mod_miniapp', 'setgrades'), $this->refused(
            'setgrades',
            ['grades' => [['userid' => (int)$silent->id, 'grade' => 5]]],
            $a
        ));
        $this->assertSame(
            get_string('backendactionnotsupported', 'mod_miniapp', 'participation'),
            $this->refused('participation', [], $a)
        );
    }

    /**
     * On "All participants" the page has no board, and the list and the grades still work
     */
    public function test_without_board(): void {
        $this->create_activity(SEPARATEGROUPS);
        $student = $this->create_user('student', ['A']);
        $editingteacher = $this->create_user('editingteacher');
        $teacher = $this->create_user('teacher');
        $this->view = constants::VIEW_TEACHER;

        $this->login($editingteacher);
        $this->assertSame([(int)$student->id], array_keys(self::by_user($this->ok('participation', []))));
        $students = self::by_user($this->ok('setgrades', ['grades' => [['userid' => (int)$student->id, 'grade' => 4]]]));
        $this->assertEquals(4, $students[$student->id]['grade']);
        $this->assertSame(self::str('noboard'), $this->refused('write', ['collection' => 'news', 'values' => ['t' => 'a']]));

        // A teacher in no group, without moodle/site:accessallgroups, sees nobody.
        $this->login($teacher);
        $this->assertSame(['students' => []], $this->ok('participation', []));
        $this->assertSame(self::str('noboard'), $this->refused('write', ['collection' => 'news', 'values' => ['t' => 'a']]));
    }

    /**
     * The student reads their own part of the grade: the data of a draft, the grade and the comment once released
     */
    public function test_student_sees_grade(): void {
        $this->create_activity(VISIBLEGROUPS);
        $student = $this->create_user('student', ['A']);
        $nogroup = $this->create_user('student');
        $teacher = $this->create_user('editingteacher');
        $grade = fn() => $this->backend->get_init_data($this->cm, constants::VIEW_STUDENT)['overallgrade'];

        $this->login($teacher);
        $this->view = constants::VIEW_TEACHER;
        $messages = $this->redirectMessages();
        $this->ok('setgrades', ['grades' => [
            ['userid' => (int)$student->id, 'grade' => 8, 'comment' => 'Fine', 'studentdata' => ['stars' => 3]],
            ['userid' => (int)$nogroup->id, 'grade' => 6, 'comment' => 'Late'],
        ]]);
        $this->runAdhocTasks(send_grade_messages::class);
        $this->assertCount(0, $messages->get_messages());

        $this->login($student);
        $this->assertSame(['grade' => null, 'maxgrade' => 10, 'comment' => null, 'studentdata' => ['stars' => 3],
            'overridden' => false], json_decode(json_encode($grade()), true));
        $this->login($nogroup);
        $this->assertNull($grade());

        $this->login($teacher);
        $this->ok('setgrades', ['grades' => [['userid' => (int)$student->id, 'released' => true],
            ['userid' => (int)$nogroup->id, 'released' => true]]]);
        $this->runAdhocTasks(send_grade_messages::class);
        $this->assertCount(2, $messages->get_messages());

        // On the board of another group, and in no group.
        $this->login($student);
        $_GET['group'] = $this->groups['B'];
        $this->assertSame($this->groups['B'], $this->backend->get_page_group($this->cm));
        $this->assertSame([8, 'Fine'], [(int)$grade()['grade'], $grade()['comment']]);
        unset($_GET['group']);
        $this->login($nogroup);
        $data = $this->backend->get_init_data($this->cm, constants::VIEW_STUDENT);
        $this->assertTrue($data['nogroup']);
        $this->assertSame([6, 'Late'], [(int)$data['overallgrade']['grade'], $data['overallgrade']['comment']]);
    }
}
