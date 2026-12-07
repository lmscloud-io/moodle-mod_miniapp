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

namespace miniappbackend_questionnaire;

use core_external\external_api;
use mod_miniapp\attempts;

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_questionnaire\backend::class)]
/**
 * Tests for the questionnaire backend: the initial data and the calls of the app
 *
 * @covers     \miniappbackend_questionnaire\backend
 * @package    miniappbackend_questionnaire
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class backend_test extends \advanced_testcase {
    /**
     * Creates a questionnaire with a graded choice question and an optional text question
     *
     * @param \stdClass $course
     * @param array $settings settings of the configuration
     * @return array [\cm_info, record from the miniapp table]
     */
    private function create_questionnaire(\stdClass $course, array $settings = []): array {
        global $DB;
        $config = json_encode(['questions' => [
            ['id' => 'fruit', 'type' => 'choice', 'display' => ['text' => 'Which is a fruit?'],
                'options' => [['id' => 'a', 'display' => ['text' => 'Apple']], ['id' => 'c', 'display' => ['text' => 'Carrot']]],
                'grading' => ['maxgrade' => 2, 'correct' => ['a']],
                'feedback' => ['correct' => 'Yes!', 'incorrect' => 'Not quite.']],
            ['id' => 'why', 'type' => 'text', 'optional' => true, 'display' => ['text' => 'Why?'],
                'teacheronly' => ['note' => 'Read these.']],
        ]] + $settings);
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire', 'backendconfig' => $config, 'grade' => 10]);
        return [get_fast_modinfo($course)->get_cm($miniapp->cmid), $DB->get_record('miniapp', ['id' => $miniapp->id])];
    }

    /**
     * Calls the backend and returns the result as the app receives it
     *
     * @param \stdClass $miniapp
     * @param \cm_info $cm
     * @param string $view
     * @param string $action
     * @param mixed $data
     * @return mixed
     */
    private static function call(\stdClass $miniapp, \cm_info $cm, string $view, string $action, mixed $data = null): mixed {
        $result = backend::create($miniapp)->handle_call($cm, $view, $action, $data);
        return json_decode(json_encode($result), true);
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
     * A student starts an attempt, saves answers and finishes it, within the number of attempts
     */
    public function test_student_attempt(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$cm, $miniapp] = $this->create_questionnaire($course);
        $this->setUser($student);

        $init = json_decode(json_encode(backend::create($miniapp)->get_init_data($cm, 'student')), true);
        $this->assertSame(['id', 'type', 'display', 'options'], array_keys($init['questions'][0]));
        $this->assertSame(['id', 'type', 'optional', 'display'], array_keys($init['questions'][1]));
        $this->assertSame(['attempt' => null, 'attemptsused' => 0, 'maxattempts' => 1, 'canstart' => true,
            'preview' => false], array_diff_key($init, ['questions' => 1]));

        // The app starts the attempt through the web service, and the answers are an object even when empty.
        $_POST['sesskey'] = sesskey();
        $response = external_api::call_external_function(
            'mod_miniapp_call_backend',
            ['cmid' => $cm->id, 'view' => 'student', 'calls' => [['action' => 'start', 'data' => 'null']]],
            true
        );
        $this->assertStringContainsString('"answers":{}', $response['data']['results'][0]['result']);
        $state = self::call($miniapp, $cm, 'student', 'start');
        $this->assertSame(1, $state['attempt']['attempt']);
        $this->assertSame(1, $state['attemptsused']);

        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c', 'why' => 'Crunchy']]);
        $this->assertSame(['fruit' => 'c', 'why' => 'Crunchy'], $state['attempt']['answers']);
        $this->assertSame('inprogress', $state['attempt']['status']);

        $this->assert_error('invalidanswer', fn() => self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'x']]));
        $this->assert_error('unknownquestion', fn() => self::call($miniapp, $cm, 'student', 'save', ['answers' => ['q9' => 1]]));
        $this->assert_error('invaliddata', fn() => self::call($miniapp, $cm, 'student', 'save', ['finish' => 'yes']));
        $this->assert_error('answersmissing', fn() => self::call(
            $miniapp,
            $cm,
            'student',
            'save',
            ['answers' => ['fruit' => null], 'finish' => true]
        ));
        $this->assert_error('backendactionnotsupported', fn() => self::call($miniapp, $cm, 'student', 'results'));

        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'a', 'why' => ''], 'finish' => true]);
        $this->assertSame('finished', $state['attempt']['status']);
        $this->assertSame(['fruit' => 'a'], $state['attempt']['answers']);
        $this->assertEquals(2, $state['attempt']['score']);
        $this->assertEquals(2, $state['attempt']['maxscore']);
        $this->assertEquals(['fruit' => ['mark' => 2, 'maxmark' => 2, 'correct' => true]], $state['attempt']['marks']);
        $this->assertArrayNotHasKey('correctanswers', $state['attempt']);
        $this->assertArrayNotHasKey('feedback', $state['attempt']);
        $this->assertFalse($state['canstart']);
        $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertEquals(10, $grades->items[0]->grades[$student->id]->grade);

        $this->assert_error('noattemptsleft', fn() => self::call($miniapp, $cm, 'student', 'start'));
        $this->assert_error('noattemptinprogress', fn() => self::call($miniapp, $cm, 'student', 'save', ['answers' => []]));
    }

    /**
     * New attempts can start from the last answers, and the review setting decides what students get
     */
    public function test_buildonlast_and_review(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        [$cm, $miniapp] = $this->create_questionnaire($course, ['maxattempts' => 0, 'buildonlast' => true, 'review' => 'answers']);

        self::call($miniapp, $cm, 'student', 'start');
        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c'], 'finish' => true]);
        $this->assertEquals(0, $state['attempt']['score']);
        $this->assertSame(['fruit' => ['a']], $state['attempt']['correctanswers']);
        $this->assertSame(['fruit' => ['correct' => 'Yes!', 'incorrect' => 'Not quite.']], $state['attempt']['feedback']);
        $this->assertTrue($state['canstart']);

        $state = self::call($miniapp, $cm, 'student', 'start');
        $this->assertSame(2, $state['attempt']['attempt']);
        $this->assertSame(['fruit' => 'c'], $state['attempt']['answers']);
        $this->assertArrayNotHasKey('marks', $state['attempt']);

        // With review "none" the finished attempt has no score.
        $config = json_decode($miniapp->backendconfig, true);
        $config['review'] = 'none';
        $miniapp->backendconfig = json_encode($config);
        $state = self::call($miniapp, $cm, 'student', 'save', ['finish' => true]);
        $this->assertSame('finished', $state['attempt']['status']);
        $this->assertArrayNotHasKey('score', $state['attempt']);
        $this->assertArrayNotHasKey('correctanswers', $state['attempt']);
    }

    /**
     * Users who cannot submit get a preview in the session: nothing is stored and the attempts are not limited
     */
    public function test_preview(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        [$cm, $miniapp] = $this->create_questionnaire($course);

        $this->assertTrue(backend::create($miniapp)->get_init_data($cm, 'student')['preview']);
        self::call($miniapp, $cm, 'student', 'start');
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c']]);
        $state = self::call($miniapp, $cm, 'student', 'save', ['finish' => true]);
        $this->assertSame(['fruit' => 'c'], $state['attempt']['answers']);
        $this->assertEquals(0, $state['attempt']['score']);
        $this->assertTrue($state['canstart']);
        $this->assertSame(2, self::call($miniapp, $cm, 'student', 'start')['attempt']['attempt']);
        $this->assertSame(0, $DB->count_records('miniapp_attempt'));
    }

    /**
     * Teachers get the questions without the grading data and the attempts with their marks
     */
    public function test_teacher_results(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student', ['firstname' => 'Sam', 'lastname' => 'Student']);
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        [$cm, $miniapp] = $this->create_questionnaire($course, ['maxattempts' => 0]);
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'start');
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c', 'why' => 'Orange'], 'finish' => true]);
        self::call($miniapp, $cm, 'student', 'start');

        $this->setUser($teacher);
        $init = json_decode(json_encode(backend::create($miniapp)->get_init_data($cm, 'teacher')), true);
        $this->assertSame(['id', 'type', 'display', 'options', 'feedback'], array_keys($init['questions'][0]));
        $this->assertSame(['note' => 'Read these.'], $init['questions'][1]['teacheronly']);
        $this->assertSame(2, $init['participants']);
        $this->assertSame([1, 2], array_column($init['attempts'], 'attempt'));
        $this->assertSame('Sam Student', $init['attempts'][0]['fullname']);
        $this->assertSame(['fruit' => 'c', 'why' => 'Orange'], $init['attempts'][0]['answers']);
        $this->assertEquals(['fruit' => ['mark' => 0, 'maxmark' => 2, 'correct' => false]], $init['attempts'][0]['marks']);
        $this->assertArrayNotHasKey('correctanswers', $init['attempts'][0]);
        $this->assertSame(array_diff_key($init, ['questions' => 1]), self::call($miniapp, $cm, 'teacher', 'results'));
        $this->assert_error('backendactionnotsupported', fn() => self::call($miniapp, $cm, 'teacher', 'start'));
    }

    /**
     * A new correct answer in the configuration changes the scores of the finished attempts and the gradebook
     */
    public function test_regrade(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$cm, $miniapp] = $this->create_questionnaire($course);
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'start');
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c'], 'finish' => true]);
        $this->assertEquals(0, (float)attempts::get_last($cm, $student->id)->rawgrade);

        $this->setAdminUser();
        $config = json_decode($miniapp->backendconfig, true);
        $config['questions'][0]['grading']['correct'] = ['a', 'c'];
        $data = clone $miniapp;
        $data->instance = $miniapp->id;
        $data->coursemodule = $cm->id;
        $data->backendconfig = json_encode($config);
        miniapp_update_instance($data);

        $this->assertEquals(1, (float)attempts::get_last($cm, $student->id)->rawgrade);
        $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertEquals(10, $grades->items[0]->grades[$student->id]->grade);

        // Without graded questions the attempts have no score and the grade is removed.
        unset($config['questions'][0]['grading']);
        $data->backendconfig = json_encode($config);
        miniapp_update_instance($data);
        $this->assertNull(attempts::get_last($cm, $student->id)->rawgrade);
        $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertNull($grades->items[0]->grades[$student->id]->grade);
        $this->assertSame(1, $DB->count_records('miniapp_attempt'));
    }
}
