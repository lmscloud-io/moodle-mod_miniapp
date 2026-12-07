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
        $this->assertSame(['id', 'type', 'optional', 'display', 'limit'], array_keys($init['questions'][1]));
        $this->assertSame(['attempt' => null, 'attemptsused' => 0, 'maxattempts' => 1, 'canstart' => true,
            'preview' => false, 'stats' => null], array_diff_key($init, ['questions' => 1]));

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

        // Text answers have at most 255 characters by default, counted as characters, not bytes.
        $save = fn(array $answers) => self::call($miniapp, $cm, 'student', 'save', ['answers' => $answers]);
        $this->assertSame(str_repeat('é', 255), $save(['why' => str_repeat('é', 255)])['attempt']['answers']['why']);
        $this->assert_error('invalidanswer', fn() => $save(['why' => str_repeat('é', 256)]));
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['why' => 'Crunchy']]);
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
        $this->assert_error('noattemptsleft', fn() => self::call($miniapp, $cm, 'student', 'save', ['answers' => []]));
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
     * A save starts an attempt when none is in progress, so a student can vote again and again
     */
    public function test_save_starts_attempt(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        [$cm, $miniapp] = $this->create_questionnaire($course, ['maxattempts' => 0, 'buildonlast' => true]);

        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c'], 'finish' => true]);
        $this->assertSame(1, $state['attempt']['attempt']);
        $this->assertSame('finished', $state['attempt']['status']);

        // The next save starts a new attempt from the last answers.
        $state = self::call($miniapp, $cm, 'student', 'save', ['finish' => true]);
        $this->assertSame(2, $state['attempt']['attempt']);
        $this->assertSame('finished', $state['attempt']['status']);
        $this->assertSame(['fruit' => 'c'], $state['attempt']['answers']);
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
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c']]);
        $state = self::call($miniapp, $cm, 'student', 'save', ['finish' => true]);
        $this->assertSame(['fruit' => 'c'], $state['attempt']['answers']);
        $this->assertEquals(0, $state['attempt']['score']);
        $this->assertTrue($state['canstart']);
        $this->assertSame(2, self::call($miniapp, $cm, 'student', 'start')['attempt']['attempt']);
        $this->assertSame(0, $DB->count_records('miniapp_attempt'));
    }

    /**
     * The limit of a text question replaces the default limit of its answers
     */
    public function test_text_limit(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $record = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'backend' => 'questionnaire',
            'backendconfig' => '{"questions": [{"id": "long", "type": "text", "limit": 300}, {"id": "short", "type": "text", '
                . '"limit": 3}]}']);
        $miniapp = $DB->get_record('miniapp', ['id' => $record->id]);
        $cm = get_fast_modinfo($course)->get_cm($record->cmid);

        $save = fn(array $answers) => self::call($miniapp, $cm, 'student', 'save', ['answers' => $answers]);
        $state = $save(['long' => str_repeat('a', 300), 'short' => 'abc']);
        $this->assertSame(300, strlen($state['attempt']['answers']['long']));
        $this->assert_error('invalidanswer', fn() => $save(['long' => str_repeat('a', 301)]));
        $this->assert_error('invalidanswer', fn() => $save(['short' => 'abcd']));
    }

    /**
     * With limited attempts, previews of users who cannot view the submissions get no review; the others do
     */
    public function test_preview_review(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($teacher);
        [$cm, $miniapp] = $this->create_questionnaire($course, ['maxattempts' => 1, 'review' => 'answers']);
        [$cmunlimited, $miniappunlimited] = $this->create_questionnaire($course, ['maxattempts' => 0, 'review' => 'answers']);
        $reviewkeys = ['score', 'maxscore', 'marks', 'correctanswers', 'feedback'];

        // The guest gets no review with limited attempts, in the reply and in the initial data.
        $this->setGuestUser();
        $attempt = self::vote($miniapp, $cm, ['fruit' => 'c'])['attempt'];
        $this->assertSame('finished', $attempt['status']);
        $this->assertSame([], array_intersect_key($attempt, array_flip($reviewkeys)));
        $attempt = self::init($miniapp, $cm, 'student')['attempt'];
        $this->assertSame([], array_intersect_key($attempt, array_flip($reviewkeys)));

        // With unlimited attempts the guest gets the review.
        $attempt = self::vote($miniappunlimited, $cmunlimited, ['fruit' => 'c'])['attempt'];
        $this->assertSame(['fruit' => ['a']], $attempt['correctanswers']);

        // A teacher previewing the student view gets the review.
        $this->setUser($teacher);
        $attempt = self::vote($miniapp, $cm, ['fruit' => 'c'])['attempt'];
        $this->assertSame(['fruit' => ['a']], $attempt['correctanswers']);

        // So does a student in their own attempt.
        $this->setUser($student);
        $attempt = self::vote($miniapp, $cm, ['fruit' => 'c'])['attempt'];
        $this->assertSame(['fruit' => ['a']], $attempt['correctanswers']);
    }

    /**
     * The initial data of a view as the app receives it
     *
     * @param \stdClass $miniapp
     * @param \cm_info $cm
     * @param string $view
     * @return array
     */
    private static function init(\stdClass $miniapp, \cm_info $cm, string $view): array {
        return json_decode(json_encode(backend::create($miniapp)->get_init_data($cm, $view)), true);
    }

    /**
     * The current user answers the fruit question in a new attempt and finishes it
     *
     * @param \stdClass $miniapp
     * @param \cm_info $cm
     * @param array $answers
     * @return array the reply to the save that finishes the attempt
     */
    private static function vote(\stdClass $miniapp, \cm_info $cm, array $answers): array {
        self::call($miniapp, $cm, 'student', 'start');
        return self::call($miniapp, $cm, 'student', 'save', ['answers' => $answers, 'finish' => true]);
    }

    /**
     * Students get the statistics as the setting allows, in the initial data, after finishing and on request
     */
    public function test_stats_release(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        // Never: the key is there, without the statistics.
        [$cm, $miniapp] = $this->create_questionnaire($course, ['stats' => 'never']);
        $this->assertArrayHasKey('stats', self::init($miniapp, $cm, 'student'));
        $this->assertNull(self::init($miniapp, $cm, 'student')['stats']);
        $this->assertArrayNotHasKey('stats', self::call($miniapp, $cm, 'student', 'start'));
        $this->assertArrayNotHasKey('stats', self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'a']]));
        $state = self::call($miniapp, $cm, 'student', 'save', ['finish' => true]);
        $this->assertArrayHasKey('stats', $state);
        $this->assertNull($state['stats']);
        $this->assertNull(self::call($miniapp, $cm, 'student', 'stats'));

        // After submission: from the reply that finishes the first attempt on, also with a new attempt in progress.
        [$cm, $miniapp] = $this->create_questionnaire($course, ['stats' => 'aftersubmission', 'maxattempts' => 0]);
        $this->assertNull(self::init($miniapp, $cm, 'student')['stats']);
        $this->assertNull(self::call($miniapp, $cm, 'student', 'stats'));
        $state = self::vote($miniapp, $cm, ['fruit' => 'a']);
        $this->assertSame(2, $state['stats']['participants']);
        $this->assertSame(1, $state['stats']['respondents']);
        self::call($miniapp, $cm, 'student', 'start');
        $this->assertSame(1, self::init($miniapp, $cm, 'student')['stats']['respondents']);
        $this->assertSame(1, self::call($miniapp, $cm, 'student', 'stats')['respondents']);

        // Always: before any attempt.
        [$cm, $miniapp] = $this->create_questionnaire($course, ['stats' => 'always']);
        $this->assertSame([
            'participants' => 2,
            'respondents' => 0,
            'questions' => [
                'fruit' => ['answered' => 0, 'answers' => [['value' => 'a', 'count' => 0], ['value' => 'c', 'count' => 0]]],
                'why' => ['answered' => 0, 'answers' => []],
            ],
        ], self::init($miniapp, $cm, 'student')['stats']);

        // An invalid configuration fails the call with its error.
        $miniapp->backendconfig = '{"stats": 1}';
        $this->assert_error('configsetting_stats', fn() => self::call($miniapp, $cm, 'student', 'stats'));
    }

    /**
     * Teachers always get the statistics
     */
    public function test_stats_teacher(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        [$cm, $miniapp] = $this->create_questionnaire($course, ['stats' => 'never']);
        self::vote($miniapp, $cm, ['fruit' => 'a']);

        $this->setUser($teacher);
        $this->assertSame(1, self::init($miniapp, $cm, 'teacher')['stats']['respondents']);
        $this->assertSame(1, self::call($miniapp, $cm, 'teacher', 'results')['stats']['respondents']);
        $this->assertSame(1, self::call($miniapp, $cm, 'teacher', 'stats')['respondents']);
    }

    /**
     * Each participant counts once with the answers that are still valid
     */
    public function test_stats_counts(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        [$cm, $miniapp] = $this->create_questionnaire($course, ['stats' => 'always']);
        foreach (['a' => 'Tasty', 'c' => ' tasty'] as $fruit => $why) {
            $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
            self::vote($miniapp, $cm, ['fruit' => $fruit, 'why' => $why]);
        }

        $this->setUser($teacher);
        $stats = self::call($miniapp, $cm, 'teacher', 'stats');
        $fruit = ['answered' => 2, 'answers' => [['value' => 'a', 'count' => 1], ['value' => 'c', 'count' => 1]]];
        $this->assertSame($fruit, $stats['questions']['fruit']);
        $this->assertSame(['answered' => 2, 'answers' => [['value' => 'Tasty', 'count' => 2]]], $stats['questions']['why']);

        // The option "c" is removed: its answer no longer counts.
        $config = json_decode($miniapp->backendconfig, true);
        $config['questions'][0]['options'] = [['id' => 'a']];
        $DB->set_field('miniapp', 'backendconfig', json_encode($config), ['id' => $miniapp->id]);
        $miniapp = $DB->get_record('miniapp', ['id' => $miniapp->id]);
        $stats = self::call($miniapp, $cm, 'teacher', 'stats');
        $this->assertSame(['answered' => 1, 'answers' => [['value' => 'a', 'count' => 1]]], $stats['questions']['fruit']);
        $this->assertSame(2, $stats['respondents']);
    }

    /**
     * A teacher who tries the student view gets the statistics after the preview, which does not count
     */
    public function test_stats_preview(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        [$cm, $miniapp] = $this->create_questionnaire($course, ['stats' => 'aftersubmission']);
        self::vote($miniapp, $cm, ['fruit' => 'a']);

        $this->setUser($teacher);
        $this->assertNull(self::init($miniapp, $cm, 'student')['stats']);
        $state = self::vote($miniapp, $cm, ['fruit' => 'c']);
        $this->assertTrue($state['preview']);
        $this->assertSame(1, $state['stats']['respondents']);
        $answers = [['value' => 'a', 'count' => 1], ['value' => 'c', 'count' => 0]];
        $this->assertSame($answers, $state['stats']['questions']['fruit']['answers']);
    }

    /**
     * Students get the statistics of their group
     */
    public function test_stats_groups(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        [$cm, $miniapp] = $this->create_questionnaire($course, ['stats' => 'always']);
        $students = [];
        $groups = [$generator->create_group(['courseid' => $course->id]), $generator->create_group(['courseid' => $course->id])];
        foreach ($groups as $group) {
            $students[] = $student = $generator->create_and_enrol($course, 'student');
            $generator->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
            $this->setUser($student);
            self::vote($miniapp, $cm, ['fruit' => 'a']);
        }

        $this->setUser($students[0]);
        $stats = self::init($miniapp, $cm, 'student')['stats'];
        $this->assertSame(1, $stats['participants']);
        $this->assertSame(1, $stats['respondents']);

        // A student without a group sees nobody.
        $this->setUser($generator->create_and_enrol($course, 'student'));
        $stats = self::init($miniapp, $cm, 'student')['stats'];
        $this->assertSame(0, $stats['participants']);
        $this->assertSame(0, $stats['respondents']);
        $answers = [['value' => 'a', 'count' => 0], ['value' => 'c', 'count' => 0]];
        $this->assertSame($answers, $stats['questions']['fruit']['answers']);
    }

    /**
     * The group selector is for teachers, and for students who get the answer statistics
     */
    public function test_show_group_selector(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $expected = ['never' => false, 'aftersubmission' => true, 'always' => true];
        foreach ($expected as $stats => $show) {
            [$cm, $miniapp] = $this->create_questionnaire($course, ['stats' => $stats]);
            $this->setUser($teacher);
            $this->assertTrue(backend::create($miniapp)->show_group_selector($cm));
            $this->setUser($student);
            $this->assertSame($show, backend::create($miniapp)->show_group_selector($cm), $stats);
        }

        // A student who cannot submit gets no selector: such a user gets the statistics only after a preview.
        [$cm, $miniapp] = $this->create_questionnaire($course, ['stats' => 'aftersubmission']);
        $roleid = $this->getDataGenerator()->create_role();
        $this->getDataGenerator()->role_assign($roleid, $student->id, $cm->context->id);
        assign_capability('mod/miniapp:submit', CAP_PROHIBIT, $roleid, $cm->context->id);
        $this->assertFalse(backend::create($miniapp)->show_group_selector($cm));

        // An invalid configuration counts as "never".
        $miniapp->backendconfig = '{"stats": 1}';
        $this->setUser($student);
        $this->assertFalse(backend::create($miniapp)->show_group_selector($cm));
        $this->setUser($teacher);
        $this->assertTrue(backend::create($miniapp)->show_group_selector($cm));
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
