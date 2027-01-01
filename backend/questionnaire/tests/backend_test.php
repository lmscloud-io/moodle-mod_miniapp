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
use mod_miniapp\api_exception;
use mod_miniapp\app_files;
use mod_miniapp\submissions;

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
     * Outside the dates of the activity a student cannot start or save, and an attempt in progress stays unfinished; a
     * preview always works
     */
    public function test_dates(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        [$cm, $miniapp] = $this->create_questionnaire($course, ['maxattempts' => 0]);
        $dates = function (int $timeopen, int $timeclose) use ($DB, $miniapp): \stdClass {
            $DB->update_record('miniapp', ['id' => $miniapp->id, 'timeopen' => $timeopen, 'timeclose' => $timeclose]);
            return $DB->get_record('miniapp', ['id' => $miniapp->id]);
        };
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c']]);

        foreach ([[time() + 100, 0], [0, time() - 1]] as [$timeopen, $timeclose]) {
            $closed = $dates($timeopen, $timeclose);
            $init = backend::create($closed)->get_init_data($cm, 'student');
            $this->assertSame([true, false, 'inprogress'], [$init['closed'], $init['canstart'], $init['attempt']['status']]);
            $this->assert_error('activityclosed', fn() => self::call($closed, $cm, 'student', 'start'));
            $this->assert_error(
                'activityclosed',
                fn() => self::call($closed, $cm, 'student', 'save', ['answers' => ['fruit' => 'a']])
            );
        }
        $this->assertSame('{"answers":{"fruit":"c"}}', $DB->get_field('miniapp_submission', 'data', ['userid' => $student->id]));

        // A teacher's preview works.
        $this->setUser($teacher);
        $state = self::call($closed, $cm, 'student', 'start');
        $this->assertSame([false, true, 'inprogress'], [$state['closed'], $state['preview'], $state['attempt']['status']]);

        // Within the dates the student goes on.
        $this->setUser($student);
        $open = $dates(time() - 100, time() + 100);
        $state = self::call($open, $cm, 'student', 'save', ['answers' => ['fruit' => 'a'], 'finish' => true]);
        $this->assertSame([false, 'finished'], [$state['closed'], $state['attempt']['status']]);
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
        $this->assertSame(
            ['attempt' => null, 'attemptsused' => 0, 'maxattempts' => 1, 'canstart' => true,
            'closed' => false, 'preview' => false, 'overallgrade' => null, 'stats' => null],
            array_diff_key($init, ['questions' => 1])
        );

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

        $this->assert_error(
            'is not valid: ',
            fn() => self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'x']])
        );

        // Text answers have at most 255 characters by default, counted as characters, not bytes.
        $save = fn(array $answers) => self::call($miniapp, $cm, 'student', 'save', ['answers' => $answers]);
        $this->assertSame(str_repeat('é', 255), $save(['why' => str_repeat('é', 255)])['attempt']['answers']['why']);
        $this->assert_error('valuetexttoolong', fn() => $save(['why' => str_repeat('é', 256)]));
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['why' => 'Crunchy']]);
        $this->assert_error(
            'There is no question with the id',
            fn() => self::call($miniapp, $cm, 'student', 'save', ['answers' => ['q9' => 1]])
        );
        $this->assert_error(
            'The data must be an object',
            fn() => self::call($miniapp, $cm, 'student', 'save', ['finish' => 'yes'])
        );
        $this->assert_error('answersmissing', fn() => self::call(
            $miniapp,
            $cm,
            'student',
            'save',
            ['answers' => ['fruit' => null], 'finish' => true]
        ));
        $this->assert_error('The backend does not support the action', fn() => self::call($miniapp, $cm, 'student', 'results'));

        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'a', 'why' => ''], 'finish' => true]);
        $this->assertSame('finished', $state['attempt']['status']);
        $this->assertSame(['fruit' => 'a'], $state['attempt']['answers']);
        $this->assertEquals(2, $state['attempt']['score']);
        $this->assertEquals(2, $state['attempt']['maxscore']);
        $this->assertEquals(
            ['fruit' => ['mark' => 2, 'maxmark' => 2, 'correct' => true, 'manual' => false, 'teacher' => false, 'comment' => null]],
            $state['attempt']['marks']
        );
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
        $this->assertSame(0, $DB->count_records('miniapp_submission'));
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
        $this->assert_error('valuetexttoolong', fn() => $save(['long' => str_repeat('a', 301)]));
        $this->assert_error('valuetexttoolong', fn() => $save(['short' => 'abcd']));
    }

    /**
     * A number outside the limits of its question, or between its steps, is refused with a message for the user
     */
    public function test_number_answers(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $record = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'backend' => 'questionnaire',
            'backendconfig' => '{"questions": [{"id": "n", "type": "number", "min": 1, "max": 5, "step": 0.5}]}']);
        $miniapp = $DB->get_record('miniapp', ['id' => $record->id]);
        $cm = get_fast_modinfo($course)->get_cm($record->cmid);
        $save = fn(mixed $answer) => self::call($miniapp, $cm, 'student', 'save', ['answers' => ['n' => $answer]]);

        $this->assertSame(4.5, $save(4.5)['attempt']['answers']['n']);
        $this->assert_error('valuenumbermin', fn() => $save(0.5));
        $this->assert_error('valuenumbermax', fn() => $save(5.5));
        $this->assert_error('valuenumberstep', fn() => $save(1.2));
        $this->assert_error('is not valid: ', fn() => $save('3'));
        $this->assertSame('The number must be at least 1.', get_string('valuenumbermin', 'mod_miniapp', 1));
    }

    /**
     * Plain text rejects tags, html is cleaned before it is stored, and raw text is stored as it is sent
     */
    public function test_text_types(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $record = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'backend' => 'questionnaire',
            'backendconfig' => json_encode(['questions' => [
                ['id' => 'plain', 'type' => 'text', 'optional' => true],
                ['id' => 'rich', 'type' => 'html', 'optional' => true, 'limit' => 70],
                ['id' => 'raw', 'type' => 'rawtext', 'optional' => true],
            ]])]);
        $miniapp = $DB->get_record('miniapp', ['id' => $record->id]);
        $cm = get_fast_modinfo($course)->get_cm($record->cmid);
        $save = fn(array $answers) => self::call($miniapp, $cm, 'student', 'save', ['answers' => $answers])['attempt']['answers'];

        // Plain text: a "<" that starts a tag, an end tag, a comment or a declaration is rejected.
        foreach (['<b>bold</b>', 'a</p', '<!-- note', '<?xml', '<img src=x onerror=alert(1)', 'x<y'] as $answer) {
            $this->assert_error('valuetexttags', fn() => $save(['plain' => $answer]));
        }
        $this->assertSame('x < 5, a<5 and <3 & more', $save(['plain' => 'x < 5, a<5 and <3 & more'])['plain']);

        // Html: scripts and event attributes are removed, and "&" is encoded.
        $answers = $save(['rich' => '<p onclick="steal()">Tom & Jerry</p><script>alert(1)</script>']);
        $this->assertSame('<p>Tom &amp; Jerry</p>', $answers['rich']);
        $data = json_decode($DB->get_field('miniapp_submission', 'data', ['miniappid' => $miniapp->id]), true);
        $this->assertSame('<p>Tom &amp; Jerry</p>', $data['answers']['rich']);
        // An answer with no text and no image is no answer.
        $this->assertArrayNotHasKey('rich', $save(['rich' => '<p><br></p>']));
        $this->assertSame(
            '<p><img src="https://example.com/a.png" alt="a" /></p>',
            $save(['rich' => '<p><img src="https://example.com/a.png" alt="a"></p>'])['rich']
        );
        // The limit counts the answer as sent: 70 "&" are accepted, and still there when the answers are read again.
        $this->assertSame(str_repeat('&amp;', 70), $save(['rich' => str_repeat('&', 70)])['rich']);
        $this->assertSame(str_repeat('&amp;', 70), self::call($miniapp, $cm, 'student', 'start')['attempt']['answers']['rich']);
        $this->assert_error('valuetexttoolong', fn() => $save(['rich' => str_repeat('a', 71)]));

        // Raw text: kept exactly, spaces included; only an empty string is no answer.
        $this->assertSame('  <b>raw</b> & more ', $save(['raw' => '  <b>raw</b> & more '])['raw']);
        $this->assertSame('   ', $save(['raw' => '   '])['raw']);
        $this->assertArrayNotHasKey('raw', $save(['raw' => '']));

        // A URL of file.php of the activity is stored without the key of the user: as the placeholder, which each reader
        // gets with their own key, when it starts the answer, and with no key elsewhere.
        $url = \moodle_url::make_file_url('/mod/miniapp/file.php', '/' . $cm->id . '/abc123/user/2/f1')->out(false);
        $nokey = \moodle_url::make_file_url('/mod/miniapp/file.php', '/' . $cm->id . '/nokey/user/2/f1')->out(false);
        $this->assertSame(
            ['See ' . $nokey, '@@FILEURL@@/user/2/f1'],
            array_values(array_intersect_key($save(['plain' => 'See ' . $url, 'raw' => $url]), ['plain' => 1, 'raw' => 1]))
        );
        $data = json_decode($DB->get_field('miniapp_submission', 'data', ['miniappid' => $miniapp->id]), true);
        $this->assertSame('@@FILEURL@@/user/2/f1', $data['answers']['raw']);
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
        $this->assert_error('"stats" must be', fn() => self::call($miniapp, $cm, 'student', 'stats'));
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
        $this->assertEquals(
            ['fruit' => ['mark' => 0, 'maxmark' => 2, 'correct' => false, 'manual' => false, 'teacher' => false,
                'comment' => null]],
            $init['attempts'][0]['marks']
        );
        // Teachers get the full review, and the state of grading.
        $this->assertSame(['fruit' => ['a']], $init['attempts'][0]['correctanswers']);
        $this->assertSame(['fruit' => ['correct' => 'Yes!', 'incorrect' => 'Not quite.']], $init['attempts'][0]['feedback']);
        $this->assertEquals(0, $init['attempts'][0]['score']);
        $this->assertFalse($init['attempts'][0]['needsgrading']);
        $this->assertNull($init['attempts'][0]['comment']);
        $this->assertNull($init['attempts'][0]['grader']);
        $this->assertSame(0, $init['attempts'][0]['timegraded']);
        $this->assertArrayNotHasKey('needsgrading', $init['attempts'][1]);
        $this->assertTrue($init['cangrade']);
        $this->assertSame(array_diff_key($init, ['questions' => 1]), self::call($miniapp, $cm, 'teacher', 'results'));
        $this->assert_error('The backend does not support the action', fn() => self::call($miniapp, $cm, 'teacher', 'start'));

        // A role that can view the submissions but not grade them.
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('mod/miniapp:viewsubmissions', CAP_ALLOW, $roleid, $cm->context->id);
        $viewer = $this->getDataGenerator()->create_and_enrol($course, 'student');
        role_assign($roleid, $viewer->id, $cm->context->id);
        $this->setUser($viewer);
        $this->assertFalse(self::call($miniapp, $cm, 'teacher', 'results')['cangrade']);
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
        $this->assertEquals(0, (float)submissions::get_last($cm, $student->id)->rawgrade);

        $this->setAdminUser();
        $config = json_decode($miniapp->backendconfig, true);
        $config['questions'][0]['grading']['correct'] = ['a', 'c'];
        $data = clone $miniapp;
        $data->instance = $miniapp->id;
        $data->coursemodule = $cm->id;
        $data->backendconfig = json_encode($config);
        miniapp_update_instance($data);

        $this->assertEquals(1, (float)submissions::get_last($cm, $student->id)->rawgrade);
        $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertEquals(10, $grades->items[0]->grades[$student->id]->grade);

        // Without graded questions the attempts have no score and the grade is removed.
        unset($config['questions'][0]['grading']);
        $data->backendconfig = json_encode($config);
        miniapp_update_instance($data);
        $this->assertNull(submissions::get_last($cm, $student->id)->rawgrade);
        $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertNull($grades->items[0]->grades[$student->id]->grade);
        $this->assertSame(1, $DB->count_records('miniapp_submission'));
    }

    /**
     * Grades an attempt as a teacher with the marks of the test
     *
     * @param \cm_info $cm
     * @param \stdClass $attempt record from the miniapp_submission table
     * @param array $grading question id => mark and comment, as stored
     * @param float|null $rawgrade
     * @param bool $needsgrading
     */
    private static function grade_attempt(
        \cm_info $cm,
        \stdClass $attempt,
        array $grading,
        ?float $rawgrade,
        bool $needsgrading
    ): void {
        submissions::grade($cm, $attempt, (int)$attempt->timemodified, fn(\stdClass $fresh): array => [
            'data' => ['answers' => (object)submissions::decode($fresh->data)['answers'], 'grading' => (object)$grading],
            'rawgrade' => $rawgrade,
            'needsgrading' => $needsgrading,
            'feedback' => null,
        ]);
    }

    /**
     * A new manual question makes the finished attempts need grading; a lower maximum drops the marks above it
     */
    public function test_regrade_manual(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        [$cm, $miniapp] = $this->create_questionnaire($course);
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'start');
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c'], 'finish' => true]);
        $this->setUser($teacher);
        self::grade_attempt($cm, submissions::get_last($cm, $student->id), ['fruit' => ['mark' => 2]], 1.0, false);
        $grade = function () use ($course, $miniapp, $student): ?float {
            $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
            return $grades->items[0]->grades[$student->id]->grade === null ? null
                : (float)$grades->items[0]->grades[$student->id]->grade;
        };
        $this->assertEquals(10.0, $grade());

        $this->setAdminUser();
        $config = json_decode($miniapp->backendconfig, true);
        $config['questions'][] = ['id' => 'essay', 'type' => 'text', 'optional' => true,
            'grading' => ['manual' => true, 'maxgrade' => 4]];
        $data = clone $miniapp;
        $data->instance = $miniapp->id;
        $data->coursemodule = $cm->id;
        $data->backendconfig = json_encode($config);
        miniapp_update_instance($data);
        $record = submissions::get_last($cm, $student->id);
        $this->assertEquals(\mod_miniapp\constants::NEEDSGRADING_LOCKED, $record->needsgrading);
        $this->assertNull($record->rawgrade);
        $this->assertNull($grade());
        $this->assertEquals(['fruit' => ['mark' => 2]], submissions::decode($record->data)['grading']);

        $this->setUser($teacher);
        self::grade_attempt($cm, $record, ['fruit' => ['mark' => 2], 'essay' => ['mark' => 3, 'comment' => 'Good']], 5 / 6, false);
        $this->setAdminUser();
        $config['questions'][2]['grading']['maxgrade'] = 2;
        $data->backendconfig = json_encode($config);
        miniapp_update_instance($data);
        $record = submissions::get_last($cm, $student->id);
        $this->assertEquals(\mod_miniapp\constants::NEEDSGRADING_LOCKED, $record->needsgrading);
        $this->assertNull($record->rawgrade);
        $this->assertEquals(
            ['fruit' => ['mark' => 2], 'essay' => ['comment' => 'Good']],
            submissions::decode($record->data)['grading']
        );
        $this->assertSame(['fruit' => 'c'], submissions::decode($record->data)['answers']);
    }

    /**
     * Adds an optional manual question "essay" out of 4 to an activity, as the activity form does
     *
     * @param \cm_info $cm
     * @param \stdClass $miniapp record from the miniapp table
     * @return \stdClass the record with the new configuration
     */
    private static function add_essay(\cm_info $cm, \stdClass $miniapp): \stdClass {
        $config = json_decode($miniapp->backendconfig, true);
        $config['questions'][] = ['id' => 'essay', 'type' => 'text', 'optional' => true,
            'grading' => ['manual' => true, 'maxgrade' => 4]];
        return self::update_config($cm, $miniapp, $config);
    }

    /**
     * Changes the configuration of an activity, as the activity form does
     *
     * @param \cm_info $cm
     * @param \stdClass $miniapp record from the miniapp table
     * @param array $config the new configuration
     * @return \stdClass the record with the new configuration
     */
    private static function update_config(\cm_info $cm, \stdClass $miniapp, array $config): \stdClass {
        global $DB;
        $data = clone $miniapp;
        $data->instance = $miniapp->id;
        $data->coursemodule = $cm->id;
        $data->backendconfig = json_encode($config);
        miniapp_update_instance($data);
        return $DB->get_record('miniapp', ['id' => $miniapp->id]);
    }

    /**
     * Grades the essay of an attempt through the grade call of the teacher view
     *
     * @param \stdClass $miniapp
     * @param \cm_info $cm
     * @param int $userid
     * @param int $attempt the attempt number
     * @param float|null $mark
     * @return array the attempt as the teacher view gets it
     */
    private static function grade_essay(\stdClass $miniapp, \cm_info $cm, int $userid, int $attempt, ?float $mark): array {
        $record = submissions::get_attempt($cm, $userid, $attempt);
        return self::call($miniapp, $cm, 'teacher', 'grade', ['userid' => $userid, 'attempt' => $attempt,
            'timemodified' => (int)$record->timemodified, 'marks' => ['essay' => ['mark' => $mark]]]);
    }

    /**
     * The gradebook grade of a user
     *
     * @param \stdClass $miniapp
     * @param int $userid
     * @return float|null
     */
    private static function get_grade(\stdClass $miniapp, int $userid): ?float {
        $grades = grade_get_grades($miniapp->course, 'mod', 'miniapp', $miniapp->id, $userid);
        $grade = $grades->items[0]->grades[$userid]->grade;
        return $grade === null ? null : (float)$grade;
    }

    /**
     * Grade methods, with the grade of a correct first attempt and a wrong second attempt
     *
     * @return array
     */
    public static function grade_methods_provider(): array {
        return [
            'highest' => ['highest', 10.0],
            'last' => ['last', 0.0],
            'first' => ['first', 10.0],
            'average' => ['average', 5.0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('grade_methods_provider')]
    /**
     * With every grade method, an attempt that waits for grading does not count, whether it is the first or the last
     *
     * @dataProvider grade_methods_provider
     * @param string $method
     * @param float $bothgraded the grade when both attempts count
     */
    public function test_grades_with_waiting_attempt(string $method, float $bothgraded): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        [$cm, $miniapp] = $this->create_questionnaire($course, ['maxattempts' => 0, 'grademethod' => $method]);
        $this->setUser($student);
        foreach (['a', 'c'] as $answer) {
            self::call($miniapp, $cm, 'student', 'start');
            self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => $answer], 'finish' => true]);
        }
        $this->assertEquals($bothgraded, self::get_grade($miniapp, $student->id));

        $this->setAdminUser();
        $miniapp = self::add_essay($cm, $miniapp);
        $this->assertNull(self::get_grade($miniapp, $student->id));

        $this->setUser($teacher);
        self::grade_essay($miniapp, $cm, $student->id, 1, 4);
        $this->assertEquals(10.0, self::get_grade($miniapp, $student->id));
        self::grade_essay($miniapp, $cm, $student->id, 2, 0);
        $this->assertEquals($bothgraded, self::get_grade($miniapp, $student->id));
        self::grade_essay($miniapp, $cm, $student->id, 1, null);
        $this->assertEquals(0.0, self::get_grade($miniapp, $student->id));
    }

    /**
     * When an earlier attempt waits for grading and the last one is graded, the student starts a new attempt
     */
    public function test_start_with_earlier_waiting_attempt(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        [$cm, $miniapp] = $this->create_questionnaire($course, ['maxattempts' => 0]);
        $this->setUser($student);
        foreach (['a', 'c'] as $answer) {
            self::call($miniapp, $cm, 'student', 'start');
            self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => $answer], 'finish' => true]);
        }
        $this->setAdminUser();
        $miniapp = self::add_essay($cm, $miniapp);
        $this->setUser($teacher);
        self::grade_essay($miniapp, $cm, $student->id, 2, 1);

        $this->setUser($student);
        $state = self::init($miniapp, $cm, 'student');
        $this->assertSame(2, $state['attempt']['attempt']);
        $this->assertFalse($state['attempt']['needsgrading']);
        $this->assertTrue($state['canstart']);
        $state = self::call($miniapp, $cm, 'student', 'start');
        $this->assertSame(3, $state['attempt']['attempt']);
        $this->assertSame('inprogress', $state['attempt']['status']);
        $first = submissions::get_attempt($cm, $student->id, 1);
        $this->assertSame('finished', $first->status);
        $this->assertEquals(\mod_miniapp\constants::NEEDSGRADING_LOCKED, $first->needsgrading);
    }

    /**
     * Attempts that wait for grading because a manual question was added are locked: the student cannot change them,
     * and starts another attempt if one is left. An attempt that waited already stays as it is.
     */
    public function test_regrade_locks_finished_attempts(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        [$cm, $miniapp] = $this->create_questionnaire($course, ['maxattempts' => 2]);
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'start');
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'a'], 'finish' => true]);
        $this->setAdminUser();
        $miniapp = self::add_essay($cm, $miniapp);

        $this->setUser($student);
        $state = self::init($miniapp, $cm, 'student');
        $this->assertTrue($state['attempt']['needsgrading']);
        $this->assertFalse($state['attempt']['editable']);
        $this->assertTrue($state['canstart']);
        $state = self::call($miniapp, $cm, 'student', 'start');
        $this->assertSame(2, $state['attempt']['attempt']);
        $this->assertSame('inprogress', $state['attempt']['status']);
        $state = self::call(
            $miniapp,
            $cm,
            'student',
            'save',
            ['answers' => ['fruit' => 'a', 'essay' => 'Because'], 'finish' => true]
        );
        $this->assertTrue($state['attempt']['editable']);

        // Another change of the configuration keeps both attempts as they are.
        $this->setAdminUser();
        $config = json_decode($miniapp->backendconfig, true);
        $config['questions'][2]['grading']['maxgrade'] = 3;
        $miniapp = self::update_config($cm, $miniapp, $config);
        $locked = \mod_miniapp\constants::NEEDSGRADING_LOCKED;
        $this->assertEquals($locked, submissions::get_attempt($cm, $student->id, 1)->needsgrading);
        $this->assertEquals(1, submissions::get_attempt($cm, $student->id, 2)->needsgrading);

        // Teachers get both.
        $this->setUser($teacher);
        $attempts = self::init($miniapp, $cm, 'teacher')['attempts'];
        $this->assertSame([[1, true], [2, true]], array_map(fn($a) => [$a['attempt'], $a['needsgrading']], $attempts));
        $this->assertSame(2, submissions::count_needs_grading($cm));

        // With no attempt left, the student can neither change the locked attempt nor start another.
        [$cm, $miniapp] = $this->create_questionnaire($course);
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'start');
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'a'], 'finish' => true]);
        $this->setAdminUser();
        $miniapp = self::add_essay($cm, $miniapp);
        $this->setUser($student);
        $this->assertFalse(self::init($miniapp, $cm, 'student')['canstart']);
        $this->assert_error('noattemptsleft', fn() => self::call($miniapp, $cm, 'student', 'start'));
        $this->assert_error('noattemptsleft', fn() => self::call($miniapp, $cm, 'student', 'save', ['answers' => []]));
        $this->assertSame('finished', submissions::get_last($cm, $student->id)->status);
    }

    /**
     * A mark that reaches the maximum only in floating point, such as 0.1 + 0.2 out of 0.3, is the full mark
     */
    public function test_grade_call_float_mark(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $config = json_encode(['questions' => [
            ['id' => 'essay', 'type' => 'text', 'grading' => ['manual' => true, 'maxgrade' => 0.3]],
        ]]);
        $record = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire', 'backendconfig' => $config, 'grade' => 10]);
        $cm = get_fast_modinfo($course)->get_cm($record->cmid);
        $miniapp = $DB->get_record('miniapp', ['id' => $record->id]);
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'start');
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['essay' => 'Because'], 'finish' => true]);

        $this->setUser($teacher);
        $result = self::grade_essay($miniapp, $cm, $student->id, 1, 0.1 + 0.2);
        $this->assertTrue($result['marks']['essay']['correct']);
        $this->assertFalse($result['needsgrading']);
        $this->assertEquals(1.0, (float)submissions::get_last($cm, $student->id)->rawgrade);
    }

    /**
     * Creates a questionnaire with an automatic choice question and a manual text question
     *
     * @param \stdClass $course
     * @param array $settings settings of the configuration
     * @param array $options options of the activity
     * @return array [\cm_info, record from the miniapp table]
     */
    private function create_essay(\stdClass $course, array $settings = [], array $options = []): array {
        global $DB;
        $config = json_encode(['questions' => [
            ['id' => 'fruit', 'type' => 'choice', 'options' => [['id' => 'a'], ['id' => 'c']],
                'grading' => ['maxgrade' => 2, 'correct' => ['a']], 'feedback' => ['correct' => 'Yes!']],
            ['id' => 'essay', 'type' => 'text', 'grading' => ['manual' => true, 'maxgrade' => 2]],
        ]] + $settings);
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire', 'backendconfig' => $config, 'grade' => 10] + $options);
        return [get_fast_modinfo($course)->get_cm($miniapp->cmid), $DB->get_record('miniapp', ['id' => $miniapp->id])];
    }

    /**
     * An attempt with a manual question waits for grading; the student reopens it until a teacher starts grading it
     */
    public function test_waiting_attempt(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        require_once($CFG->libdir . '/completionlib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        [$cm, $miniapp] = $this->create_essay(
            $course,
            [],
            ['completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1]
        );
        $this->setUser($student);

        self::call($miniapp, $cm, 'student', 'start');
        $state = self::call(
            $miniapp,
            $cm,
            'student',
            'save',
            ['answers' => ['fruit' => 'a', 'essay' => 'Because'], 'finish' => true]
        );
        $this->assertSame('finished', $state['attempt']['status']);
        $this->assertTrue($state['attempt']['needsgrading']);
        $this->assertTrue($state['attempt']['editable']);
        foreach (['score', 'maxscore', 'marks', 'comment', 'correctanswers', 'feedback'] as $key) {
            $this->assertArrayNotHasKey($key, $state['attempt']);
        }
        $this->assertSame(1, $state['attemptsused']);
        $this->assertTrue($state['canstart']);
        $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertNull($grades->items[0]->grades[$student->id]->grade);
        $completion = new \completion_info($course);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);

        // Starting again reopens the same attempt, with its answers, without using an attempt.
        $state = self::call($miniapp, $cm, 'student', 'start');
        $this->assertSame(1, $state['attempt']['attempt']);
        $this->assertSame('inprogress', $state['attempt']['status']);
        $this->assertSame(['fruit' => 'a', 'essay' => 'Because'], $state['attempt']['answers']);
        $this->assertSame(1, $state['attemptsused']);
        $this->assertTrue($state['canstart']);
        // Saving reopens it too.
        self::call($miniapp, $cm, 'student', 'save', ['answers' => [], 'finish' => true]);
        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['essay' => 'Because it is sweet']]);
        $this->assertSame('inprogress', $state['attempt']['status']);
        $this->assertSame(1, $state['attempt']['attempt']);
        self::call($miniapp, $cm, 'student', 'save', ['answers' => [], 'finish' => true]);

        // Once a teacher has started grading it, the student can neither change it nor start another attempt.
        $this->setUser($teacher);
        $record = submissions::get_last($cm, $student->id);
        submissions::grade($cm, $record, (int)$record->timemodified, fn(\stdClass $fresh): array => [
            'data' => submissions::decode($fresh->data),
            'rawgrade' => null,
            'needsgrading' => true,
            'feedback' => 'Reading it',
        ]);
        $this->setUser($student);
        $state = self::init($miniapp, $cm, 'student');
        $this->assertTrue($state['attempt']['needsgrading']);
        $this->assertFalse($state['attempt']['editable']);
        $this->assertArrayNotHasKey('comment', $state['attempt']);
        $this->assertFalse($state['canstart']);
        $this->assert_error('gradingstarted', fn() => self::call($miniapp, $cm, 'student', 'start'));
        $this->assert_error('gradingstarted', fn() => self::call($miniapp, $cm, 'student', 'save', ['answers' => []]));
    }

    /**
     * Once graded, the review setting decides what the student gets of the marks and the comments
     */
    public function test_graded_review(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        [$cm, $miniapp] = $this->create_essay($course);
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'c', 'essay' => 'Because'], 'finish' => true]);
        $this->setUser($teacher);
        $record = submissions::get_last($cm, $student->id);
        submissions::grade($cm, $record, (int)$record->timemodified, fn(\stdClass $fresh): array => [
            'data' => submissions::decode($fresh->data) + ['grading' => [
                'fruit' => ['comment' => 'Look again'],
                'essay' => ['mark' => 1.5, 'comment' => 'Short'],
            ]],
            'rawgrade' => 0.375,
            'needsgrading' => false,
            'feedback' => 'Well done',
        ]);
        $this->setUser($student);
        $config = json_decode($miniapp->backendconfig, true);
        $review = function (string $review) use ($miniapp, $cm, $config): array {
            $miniapp->backendconfig = json_encode(['review' => $review] + $config);
            return self::init($miniapp, $cm, 'student')['attempt'];
        };

        $attempt = $review('grade');
        $this->assertFalse($attempt['needsgrading']);
        $this->assertFalse($attempt['editable']);
        $this->assertEquals(1.5, $attempt['score']);
        $this->assertEquals(4, $attempt['maxscore']);
        $this->assertSame('Well done', $attempt['comment']);
        $this->assertArrayNotHasKey('marks', $attempt);

        $attempt = $review('marks');
        $this->assertEquals(
            ['mark' => 1.5, 'maxmark' => 2, 'correct' => false, 'manual' => true, 'teacher' => true, 'comment' => 'Short'],
            $attempt['marks']['essay']
        );
        $this->assertSame('Look again', $attempt['marks']['fruit']['comment']);
        $this->assertArrayNotHasKey('correctanswers', $attempt);

        $attempt = $review('answers');
        $this->assertSame(['fruit' => ['a']], $attempt['correctanswers']);
        $this->assertSame(['fruit' => ['correct' => 'Yes!']], $attempt['feedback']);

        $attempt = $review('none');
        $this->assertArrayNotHasKey('comment', $attempt);
        $this->assertArrayNotHasKey('score', $attempt);
    }

    /**
     * A finished preview with a manual question waits for grading, and starting again reopens it
     */
    public function test_preview_waiting(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        [$cm, $miniapp] = $this->create_essay($course);
        $this->setUser($teacher);

        $state = self::call(
            $miniapp,
            $cm,
            'student',
            'save',
            ['answers' => ['fruit' => 'a', 'essay' => 'Because'], 'finish' => true]
        );
        $this->assertTrue($state['preview']);
        $this->assertTrue($state['attempt']['needsgrading']);
        $this->assertTrue($state['attempt']['editable']);
        $this->assertArrayNotHasKey('score', $state['attempt']);
        $state = self::call($miniapp, $cm, 'student', 'start');
        $this->assertSame('inprogress', $state['attempt']['status']);
        $this->assertSame(1, $state['attempt']['attempt']);
        $this->assertSame(['fruit' => 'a', 'essay' => 'Because'], $state['attempt']['answers']);
    }

    /**
     * Teachers set the marks and comments of an attempt in parts, clear them, and override automatic marks
     */
    public function test_grade_call(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student', ['firstname' => 'Sam', 'lastname' => 'Student']);
        $teacher = $this->getDataGenerator()->create_and_enrol(
            $course,
            'teacher',
            ['firstname' => 'Terry', 'lastname' => 'Teacher']
        );
        [$cm, $miniapp] = $this->create_essay($course);
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'a', 'essay' => 'Because'], 'finish' => true]);
        $record = submissions::get_last($cm, $student->id);
        $this->setUser($teacher);
        $messages = $this->redirectMessages();
        $grade = fn(array $data): array => self::call($miniapp, $cm, 'teacher', 'grade', [
            'userid' => (int)$student->id,
            'attempt' => 1,
            'timemodified' => (int)$record->timemodified,
        ] + $data);

        $result = $grade(['marks' => ['essay' => ['mark' => 1, 'comment' => 'Short']]]);
        $this->assertSame((int)$student->id, $result['userid']);
        $this->assertSame('Sam Student', $result['fullname']);
        $this->assertFalse($result['needsgrading']);
        $this->assertEquals(3, $result['score']);
        $this->assertSame('Terry Teacher', $result['grader']);
        $this->assertEquals(
            ['mark' => 1, 'maxmark' => 2, 'correct' => false, 'manual' => true, 'teacher' => true, 'comment' => 'Short'],
            $result['marks']['essay']
        );
        $this->assertEquals(0.75, (float)submissions::get_last($cm, $student->id)->rawgrade);
        $grades = grade_get_grades($course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertEquals(7.5, $grades->items[0]->grades[$student->id]->grade);
        $this->assertCount(1, $messages->get_messages());

        // The attempt comment alone keeps the marks.
        $result = $grade(['comment' => ' Well done ']);
        $this->assertSame('Well done', $result['comment']);
        $this->assertEquals(1, $result['marks']['essay']['mark']);
        $this->assertSame('Short', $result['marks']['essay']['comment']);

        // Clearing a mark keeps its comment, and the attempt needs grading again.
        $result = $grade(['marks' => ['essay' => ['mark' => null]]]);
        $this->assertNull($result['marks']['essay']['mark']);
        $this->assertSame('Short', $result['marks']['essay']['comment']);
        $this->assertTrue($result['needsgrading']);
        $this->assertNull($result['score']);
        $this->assertNull(submissions::get_last($cm, $student->id)->rawgrade);

        // A teacher mark overrides an automatic mark until it is cleared.
        $result = $grade(['marks' => ['essay' => ['mark' => 2], 'fruit' => ['mark' => 1]]]);
        $this->assertTrue($result['marks']['fruit']['teacher']);
        $this->assertFalse($result['marks']['fruit']['correct']);
        $this->assertEquals(3, $result['score']);
        $result = $grade(['marks' => ['fruit' => ['mark' => null]]]);
        $this->assertFalse($result['marks']['fruit']['teacher']);
        $this->assertEquals(4, $result['score']);
        $this->assertCount(2, $messages->get_messages());

        // Blank comments are removed.
        $result = $grade(['comment' => '  ', 'marks' => ['essay' => ['comment' => '']]]);
        $this->assertNull($result['comment']);
        $this->assertNull($result['marks']['essay']['comment']);
        $data = submissions::decode(submissions::get_last($cm, $student->id)->data);
        $this->assertEquals(['essay' => ['mark' => 2]], $data['grading']);
    }

    /**
     * The call "grade" checks the capability, the data, the attempt and the marks
     */
    public function test_grade_call_checks(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $student = $generator->create_and_enrol($course, 'student');
        $other = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $other->id]);
        [$cm, $miniapp] = $this->create_essay($course);
        foreach ([$student, $other] as $user) {
            $this->setUser($user);
            self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'a', 'essay' => 'Because'], 'finish' => true]);
        }
        $record = submissions::get_last($cm, $student->id);
        $base = ['userid' => (int)$student->id, 'attempt' => 1, 'timemodified' => (int)$record->timemodified];
        $grade = fn(mixed $data): mixed => self::call($miniapp, $cm, 'teacher', 'grade', $data);
        $this->setUser($teacher);

        $this->assert_error('The data must be an object', fn() => $grade('x'));
        $this->assert_error('The data must be an object', fn() => $grade($base));
        $this->assert_error('The data must be an object', fn() => $grade(['attempt' => 1, 'timemodified' => 1, 'comment' => 'x']));
        $this->assert_error('The data must be an object', fn() => $grade($base + ['marks' => ['essay' => 2]]));
        $this->assert_error('The data must be an object', fn() => $grade($base + ['marks' => ['essay' => ['points' => 2]]]));
        $this->assert_error('This attempt does not exist', fn() => $grade(['attempt' => 5] + $base + ['comment' => 'x']));
        $this->assert_error(
            'This attempt does not exist',
            fn() => $grade(['userid' => (int)$other->id] + $base + ['comment' => 'x'])
        );
        $this->assert_error('attemptchanged', fn() => $grade(['timemodified' => 1] + $base + ['comment' => 'x']));
        $this->assert_error('does not exist or is not graded', fn() => $grade($base + ['marks' => ['nope' => ['mark' => 1]]]));
        $this->assert_error('grademark', fn() => $grade($base + ['marks' => ['essay' => ['mark' => 3]]]));
        $this->assert_error('grademark', fn() => $grade($base + ['marks' => ['essay' => ['mark' => -1]]]));
        $this->assert_error('grademark', fn() => $grade($base + ['marks' => ['essay' => ['mark' => '2']]]));
        $this->assert_error('gradecomment', fn() => $grade($base + ['comment' => str_repeat('a', 5001)]));
        $this->assert_error('gradecomment', fn() => $grade($base + ['marks' => ['essay' => ['comment' => 5]]]));
        $this->assert_error('does not support the action', fn() => self::call($miniapp, $cm, 'student', 'grade', $base));
        $this->assertSame([], grader::get_grading(submissions::decode(submissions::get_last($cm, $student->id)->data)));
        // A comment of 5000 characters is accepted.
        $this->assertSame(5000, \core_text::strlen($grade($base + ['comment' => str_repeat('é', 5000)])['comment']));

        // An attempt in progress cannot be graded.
        $this->setUser($other);
        self::call($miniapp, $cm, 'student', 'start');
        $this->setAdminUser();
        $record = submissions::get_last($cm, $other->id);
        $this->assert_error('Only finished attempts can be graded.', fn() => $grade(['userid' => (int)$other->id,
            'timemodified' => (int)$record->timemodified] + $base + ['comment' => 'x']));

        // Without the capability.
        $this->setUser($teacher);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/miniapp:grade', CAP_PROHIBIT, $roleid, $cm->context->id);
        $this->assert_error('nopermissions', fn() => $grade($base + ['comment' => 'x']));
    }

    /**
     * Teachers see every student of the group with the grade they gave, set grades in points with a comment, change and
     * clear them; students see their grade and the comment as the review allows
     */
    public function test_overall_grades(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_and_enrol($course, 'student', ['firstname' => 'Sam', 'lastname' => 'Student']);
        $other = $generator->create_and_enrol($course, 'student', ['firstname' => 'Olly', 'lastname' => 'Other']);
        $teacher = $generator->create_and_enrol($course, 'teacher', ['firstname' => 'Terry', 'lastname' => 'Teacher']);
        [$cm, $miniapp] = $this->create_questionnaire($course);
        $this->setUser($student);
        self::call($miniapp, $cm, 'student', 'save', ['answers' => ['fruit' => 'a'], 'finish' => true]);
        $this->assertNull(self::init($miniapp, $cm, 'student')['overallgrade']);

        $this->setUser($teacher);
        $init = self::init($miniapp, $cm, 'teacher');
        $this->assertSame(10, $init['maxgrade']);
        $none = ['grade' => null, 'comment' => null, 'released' => false, 'graderdata' => null, 'studentdata' => null,
            'grader' => null, 'timegraded' => null, 'timemodified' => null];
        $this->assertSame([
            ['userid' => (int)$other->id, 'fullname' => 'Olly Other'] + $none
                + ['attemptsgrade' => null, 'finalgrade' => null, 'overridden' => false],
            ['userid' => (int)$student->id, 'fullname' => 'Sam Student'] + $none
                + ['attemptsgrade' => 10, 'finalgrade' => 10, 'overridden' => false],
        ], $init['students']);
        $this->assertSame(['students' => $init['students'], 'maxgrade' => 10], array_intersect_key(
            self::call($miniapp, $cm, 'teacher', 'results'),
            ['students' => 1, 'maxgrade' => 1]
        ));

        // New grades are drafts, which the students do not see; the data for the student reach them at once.
        $result = self::call($miniapp, $cm, 'teacher', 'setgrades', ['grades' => [
            ['userid' => (int)$other->id, 'grade' => 7, 'comment' => ' Good work ', 'graderdata' => ['marker' => 1],
                'studentdata' => ['rubric' => [3, 2]]],
            ['userid' => (int)$student->id, 'grade' => 8.5],
        ]]);
        $this->assertSame(['students'], array_keys($result));
        [$first, $second] = $result['students'];
        $this->assertSame([7, 'Good work', 'Terry Teacher', false], [$first['grade'], $first['comment'], $first['grader'],
            $first['released']]);
        $this->assertSame([['marker' => 1], ['rubric' => [3, 2]]], [$first['graderdata'], $first['studentdata']]);
        $this->assertGreaterThan(0, $first['timegraded']);
        $this->assertGreaterThan(0, $first['timemodified']);
        $this->assertSame([8.5, null, 10, false], [$second['grade'], $second['comment'], $second['attemptsgrade'],
            $second['released']]);
        $this->assertSame($result['students'], self::init($miniapp, $cm, 'teacher')['students']);
        $this->assertEquals(10, self::get_grade($miniapp, $student->id));
        $this->assertNull(self::get_grade($miniapp, $other->id));
        $this->setUser($other);
        $draft = ['grade' => null, 'maxgrade' => 10, 'comment' => null, 'studentdata' => ['rubric' => [3, 2]],
            'overridden' => false];
        $this->assertSame($draft, self::init($miniapp, $cm, 'student')['overallgrade']);
        $this->setUser($student);
        $this->assertNull(self::init($miniapp, $cm, 'student')['overallgrade']);

        // The release sends the grades to the gradebook and shows them to the students.
        $this->setUser($teacher);
        $result = self::call($miniapp, $cm, 'teacher', 'setgrades', ['grades' => [
            ['userid' => (int)$other->id, 'released' => true],
            ['userid' => (int)$student->id, 'released' => true],
        ]]);
        $this->assertSame([true, true], array_column($result['students'], 'released'));
        $this->assertEquals(8.5, self::get_grade($miniapp, $student->id));
        $this->assertEquals(7, self::get_grade($miniapp, $other->id));

        // Without a comment, a grade keeps its comment; null clears a grade.
        $result = self::call($miniapp, $cm, 'teacher', 'setgrades', ['grades' => [
            ['userid' => (int)$other->id, 'grade' => 6],
            ['userid' => (int)$student->id, 'grade' => null],
        ]]);
        $this->assertSame([6, 'Good work', true], [$result['students'][0]['grade'], $result['students'][0]['comment'],
            $result['students'][0]['released']]);
        $this->assertSame([null, null], [$result['students'][1]['grade'], $result['students'][1]['grader']]);
        $this->assertEquals(10, self::get_grade($miniapp, $student->id));

        // Students see their released grade and the comment, and the review "none" leaves only the data for them.
        $this->setUser($other);
        $expected = ['grade' => 6, 'maxgrade' => 10, 'comment' => 'Good work', 'studentdata' => ['rubric' => [3, 2]],
            'overridden' => false];
        $this->assertSame($expected, self::init($miniapp, $cm, 'student')['overallgrade']);
        $this->assertSame($expected, self::call($miniapp, $cm, 'student', 'start')['overallgrade']);
        $this->setUser($student);
        $this->assertNull(self::init($miniapp, $cm, 'student')['overallgrade']);
        $miniapp = self::update_config($cm, $miniapp, ['review' => 'none'] + json_decode($miniapp->backendconfig, true));
        $this->setUser($other);
        $this->assertSame($draft, self::init($miniapp, $cm, 'student')['overallgrade']);

        // A preview has no grade.
        $this->setUser($teacher);
        $this->assertNull(self::init($miniapp, $cm, 'student')['overallgrade']);
    }

    /**
     * The call "setgrades" checks its data, the points, the participants and the capability, and saves nothing on
     * an error
     */
    public function test_setgrades_checks(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $student = $generator->create_and_enrol($course, 'student');
        $other = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $other->id]);
        [$cm, $miniapp] = $this->create_questionnaire($course);
        $set = fn(mixed $data): mixed => self::call($miniapp, $cm, 'teacher', 'setgrades', $data);
        $valid = ['userid' => (int)$student->id, 'grade' => 5];
        $this->setUser($teacher);

        // The call checks its data in the base plugin, and only the teacher view has it.
        $this->assert_error('The data must be an object', fn() => $set(['grades' => []]));
        $this->assert_error(
            'is not a participant',
            fn() => $set(['grades' => [$valid, ['userid' => (int)$other->id, 'grade' => 5]]])
        );
        $this->assert_error(
            'The backend does not support the action',
            fn() => self::call($miniapp, $cm, 'student', 'setgrades', ['grades' => [$valid]])
        );
        $this->assertFalse($DB->record_exists('miniapp_grade', []));

        // Without the capability.
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        assign_capability('mod/miniapp:grade', CAP_PROHIBIT, $roleid, $cm->context->id);
        $this->assert_error('nopermissions', fn() => $set(['grades' => [$valid]]));

        // An activity graded with a scale has no grades in points.
        $scale = $generator->create_scale();
        $DB->set_field('miniapp', 'grade', -$scale->id, ['id' => $miniapp->id]);
        $miniapp->grade = -$scale->id;
        $this->setAdminUser();
        $this->assert_error('not graded in points', fn() => $set(['grades' => [$valid]]));
        $this->assertSame(0, self::init($miniapp, $cm, 'teacher')['maxgrade']);
    }

    /**
     * Creates a questionnaire with a photo question, graded by hand, and an optional question for documents
     *
     * @param \stdClass $course
     * @param array $settings settings of the configuration
     * @param bool $manual whether the photo is graded by hand
     * @return array [\cm_info, record from the miniapp table]
     */
    private function create_file_questionnaire(\stdClass $course, array $settings = [], bool $manual = true): array {
        global $DB;
        $config = json_encode(['questions' => [
            ['id' => 'photo', 'type' => 'file', 'accept' => ['web_image'], 'maxfiles' => 2, 'maxbytes' => 100]
                + ($manual ? ['grading' => ['manual' => true]] : []),
            ['id' => 'docs', 'type' => 'file', 'accept' => ['document'], 'optional' => true, 'maxfiles' => 3],
        ]] + $settings);
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire', 'backendconfig' => $config, 'grade' => 10]);
        return [get_fast_modinfo($course)->get_cm($miniapp->cmid), $DB->get_record('miniapp', ['id' => $miniapp->id])];
    }

    /**
     * Creates a file in a new draft area of the current user, as upload.php of an activity does
     *
     * @param \cm_info $cm
     * @param string $filename
     * @param string $content
     * @return int the draft item id
     */
    private static function create_upload(\cm_info $cm, string $filename, string $content = 'content'): int {
        global $USER;
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => $filename,
            'source' => 'mod_miniapp/' . $cm->id,
        ], $content);
        return $draftid;
    }

    /**
     * Saves the answer to the photo question
     *
     * @param \stdClass $miniapp
     * @param \cm_info $cm
     * @param mixed $files the answer
     * @param bool $finish
     * @return array the answers of the attempt, as the app receives them
     */
    private static function save_photo(\stdClass $miniapp, \cm_info $cm, mixed $files, bool $finish = false): array {
        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['photo' => $files], 'finish' => $finish]);
        return $state['attempt']['answers'];
    }

    /**
     * An uploaded file moves into the attempt; the attempt stores its name and the app gets it with its URL
     */
    public function test_file_answer_save(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$cm, $miniapp] = $this->create_file_questionnaire($course);
        $this->setUser($student);

        $init = json_decode(json_encode(backend::create($miniapp)->get_init_data($cm, 'student')), true);
        $this->assertStringContainsString('.jpg', $init['questions'][0]['accept']);
        $this->assertSame([2, 100], [$init['questions'][0]['maxfiles'], $init['questions'][0]['maxbytes']]);

        $draftid = self::create_upload($cm, 'cat.jpg', 'meow');
        $answers = self::save_photo($miniapp, $cm, [['draftid' => $draftid, 'filename' => 'cat.jpg', 'url' => 'ignored']]);
        $record = submissions::get_last($cm, $student->id);
        $this->assertSame(['photo'], array_keys($answers));
        $this->assertSame(['filename', 'filesize', 'mimetype', 'url'], array_keys($answers['photo'][0]));
        $this->assertSame(['cat.jpg', 4, 'image/jpeg'], array_slice(array_values($answers['photo'][0]), 0, 3));
        $this->assertStringContainsString("/submission/{$record->id}/cat.jpg", $answers['photo'][0]['url']);
        $this->assertNull(app_files::get_draft_file($draftid, 'cat.jpg'));
        $this->assertSame(['photo' => [['filename' => 'cat.jpg']]], submissions::decode($record->data)['answers']);
        $this->assertSame(['cat.jpg'], array_keys(app_files::get_files($cm, $record->id)));

        // Finished, the attempt waits for the teacher to grade the photo.
        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => [], 'finish' => true]);
        $this->assertTrue($state['attempt']['needsgrading']);
        $this->assertSame('cat.jpg', $state['attempt']['answers']['photo'][0]['filename']);
        $this->assertTrue($DB->record_exists('miniapp_submission', ['id' => $record->id, 'status' => 'finished']));
    }

    /**
     * The app keeps a file by sending it back, adds new ones, and the files it leaves out are deleted
     */
    public function test_file_answer_keep_and_remove(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$cm, $miniapp] = $this->create_file_questionnaire($course);
        $this->setUser($student);

        $draftid = self::create_upload($cm, 'cat.jpg', 'one');
        $answers = self::save_photo($miniapp, $cm, [['draftid' => $draftid, 'filename' => 'cat.jpg']]);
        $answers = self::save_photo($miniapp, $cm, [$answers['photo'][0], ['draftid' => self::create_upload($cm, 'cat.jpg', 'two'),
            'filename' => 'cat.jpg']]);
        $this->assertSame(['cat.jpg', 'cat (1).jpg'], array_column($answers['photo'], 'filename'));
        $attemptid = (int)submissions::get_last($cm, $student->id)->id;
        $this->assertSame('two', app_files::get_files($cm, $attemptid)['cat (1).jpg']->get_content());

        // Another question keeps its files when the photo changes.
        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['docs' => [
            ['draftid' => self::create_upload($cm, 'essay.pdf'), 'filename' => 'essay.pdf']]]]);
        $this->assertSame(['photo', 'docs'], array_keys($state['attempt']['answers']));
        $answers = self::save_photo($miniapp, $cm, [['filename' => 'cat (1).jpg']]);
        $this->assertSame(['cat (1).jpg'], array_column($answers['photo'], 'filename'));
        $this->assertSame(['cat (1).jpg', 'essay.pdf'], array_keys(app_files::get_files($cm, $attemptid)));

        $answers = self::save_photo($miniapp, $cm, []);
        $this->assertSame(['docs'], array_keys($answers));
        $this->assertSame(['essay.pdf'], array_keys(app_files::get_files($cm, $attemptid)));
    }

    /**
     * A file of the wrong type, too large, not found or one too many fails the save, which changes nothing
     */
    public function test_file_answer_errors(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$cm, $miniapp] = $this->create_file_questionnaire($course);
        [$othercm] = $this->create_file_questionnaire($course);
        $this->setUser($other);
        $otherdraft = self::create_upload($cm, 'theirs.jpg');
        $this->setUser($student);
        self::save_photo($miniapp, $cm, [['draftid' => self::create_upload($cm, 'cat.jpg'), 'filename' => 'cat.jpg']]);

        $text = self::create_upload($cm, 'notes.txt');
        $elsewhere = self::create_upload($othercm, 'cat.jpg');
        // The user gets a message about the file they chose; a wrong answer from the app names the question.
        $cases = [
            'type' => ['valuefiletype', [['draftid' => self::create_upload($cm, 'cat.jpg'), 'filename' => 'cat.jpg'],
                ['draftid' => $text, 'filename' => 'notes.txt']]],
            'too large' => ['valuefiletoolarge',
                [['draftid' => self::create_upload($cm, 'big.jpg', str_repeat('x', 101)), 'filename' => 'big.jpg']]],
            'too many' => ['valuefilestoomany', [['filename' => 'cat.jpg'],
                ['draftid' => self::create_upload($cm, 'a.jpg'), 'filename' => 'a.jpg'],
                ['draftid' => self::create_upload($cm, 'b.jpg'), 'filename' => 'b.jpg']]],
            'other user' => ['valuefilenotfound', [['draftid' => $otherdraft, 'filename' => 'theirs.jpg']]],
            'other activity' => ['valuefilenotfound', [['draftid' => $elsewhere, 'filename' => 'cat.jpg']]],
            'unknown' => ['valuefilenotfound', [['filename' => 'nothere.jpg']]],
            'not a list' => ['is not valid: ', 'cat.jpg'],
            'no filename' => ['is not valid: ', [['draftid' => $text]]],
        ];
        foreach ($cases as $name => [$expected, $files]) {
            $this->assert_error($expected, fn() => self::save_photo($miniapp, $cm, $files));
        }
        $attemptid = (int)submissions::get_last($cm, $student->id)->id;
        $this->assertSame(['cat.jpg'], array_keys(app_files::get_files($cm, $attemptid)));
        $this->assertNotNull(app_files::get_draft_file($text, 'notes.txt'));
        $this->setUser($other);
        $this->assertNotNull(app_files::get_draft_file($otherdraft, 'theirs.jpg'));
    }

    /**
     * A finish that fails on a missing answer moves no file, so the app can send the same uploads again
     */
    public function test_file_answer_finish_missing(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$cm, $miniapp] = $this->create_file_questionnaire($course);
        $this->setUser($student);
        $docs = [['draftid' => self::create_upload($cm, 'essay.pdf'), 'filename' => 'essay.pdf']];
        try {
            self::call($miniapp, $cm, 'student', 'save', ['answers' => ['docs' => $docs], 'finish' => true]);
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('answersmissing', $e->errorcode);
        }
        $this->assertNotNull(app_files::get_draft_file($docs[0]['draftid'], 'essay.pdf'));
        $attemptid = (int)submissions::get_last($cm, $student->id)->id;
        $this->assertSame([], app_files::get_files($cm, $attemptid));

        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['docs' => $docs], 'finish' => false]);
        $this->assertSame('essay.pdf', $state['attempt']['answers']['docs'][0]['filename']);
        $this->assertSame(['essay.pdf'], array_keys(app_files::get_files($cm, $attemptid)));
    }

    /**
     * In a preview the files stay in the draft area, and the app gets them with their draft ids
     */
    public function test_file_answer_preview(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        [$cm, $miniapp] = $this->create_file_questionnaire($course);
        $this->setUser($teacher);

        $draftid = self::create_upload($cm, 'cat.jpg');
        $answers = self::save_photo($miniapp, $cm, [['draftid' => $draftid, 'filename' => 'cat.jpg']]);
        $this->assertSame($draftid, $answers['photo'][0]['draftid']);
        $this->assertStringContainsString("/draft/{$draftid}/cat.jpg", $answers['photo'][0]['url']);
        $this->assertNotNull(app_files::get_draft_file($draftid, 'cat.jpg'));

        $state = self::call($miniapp, $cm, 'student', 'save', ['answers' => ['photo' => $answers['photo']], 'finish' => true]);
        $this->assertSame('cat.jpg', $state['attempt']['answers']['photo'][0]['filename']);
        $this->assertFalse($DB->record_exists('miniapp_submission', []));
        $this->assert_error('valuefilenotfound', fn() => self::save_photo($miniapp, $cm, [['filename' => 'cat.jpg']]));

        // A draft file that was uploaded in another activity is not found.
        [$othercm] = $this->create_file_questionnaire($course);
        $elsewhere = [['draftid' => self::create_upload($othercm, 'dog.jpg'), 'filename' => 'dog.jpg']];
        $this->assert_error('valuefilenotfound', fn() => self::save_photo($miniapp, $cm, $elsewhere));
    }

    /**
     * A new attempt that builds on the last one gets its own copies of the files
     */
    public function test_file_answer_buildonlast(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$cm, $miniapp] = $this->create_file_questionnaire($course, ['maxattempts' => 0, 'buildonlast' => true], false);
        $this->setUser($student);

        $draftid = self::create_upload($cm, 'cat.jpg', 'meow');
        self::save_photo($miniapp, $cm, [['draftid' => $draftid, 'filename' => 'cat.jpg']], true);
        $first = submissions::get_last($cm, $student->id);
        $state = self::call($miniapp, $cm, 'student', 'start');
        $second = submissions::get_last($cm, $student->id);
        $this->assertNotEquals($first->id, $second->id);
        $this->assertStringContainsString("/submission/{$second->id}/cat.jpg", $state['attempt']['answers']['photo'][0]['url']);
        self::save_photo($miniapp, $cm, []);
        $this->assertSame([], app_files::get_files($cm, $second->id));
        $this->assertSame('meow', app_files::get_files($cm, $first->id)['cat.jpg']->get_content());
    }

    /**
     * The teacher view gets the files of the attempts with URLs for the teacher
     */
    public function test_file_teacher_view(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        [$cm, $miniapp] = $this->create_file_questionnaire($course);
        $this->setUser($student);
        self::save_photo($miniapp, $cm, [['draftid' => self::create_upload($cm, 'cat.jpg'), 'filename' => 'cat.jpg']], true);
        $attemptid = submissions::get_last($cm, $student->id)->id;

        $this->setUser($teacher);
        $results = self::call($miniapp, $cm, 'teacher', 'results');
        $file = $results['attempts'][0]['answers']['photo'][0];
        $this->assertSame('cat.jpg', $file['filename']);
        $key = $DB->get_field('user_private_key', 'value', ['userid' => $teacher->id, 'instance' => $cm->id]);
        $this->assertStringContainsString("/{$cm->id}/{$key}/submission/{$attemptid}/cat.jpg", $file['url']);
        $this->assertSame('cat.jpg', app_files::get_served_file($cm, "submission/{$attemptid}/cat.jpg")->get_filename());
    }

    /**
     * The student view accepts files up to the largest limit of the file questions
     */
    public function test_file_limits(): void {
        global $CFG;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        [$cm, $miniapp] = $this->create_file_questionnaire($course);
        $courselimit = get_max_upload_file_size($CFG->maxbytes, $course->maxbytes);
        $backend = backend::create($miniapp);
        // The documents have no limit of their own.
        $this->assertSame($courselimit, $backend->get_upload_limit($cm, 'student'));
        $this->assertSame(0, $backend->get_upload_limit($cm, 'teacher'));

        $config = json_decode($miniapp->backendconfig);
        $config->questions = [$config->questions[0]];
        $miniapp = self::update_config($cm, $miniapp, (array)$config);
        $this->assertSame(100, backend::create($miniapp)->get_upload_limit($cm, 'student'));

        $config->questions[] = (object)['id' => 'voice', 'type' => 'file', 'accept' => ['web_audio']];
        $miniapp = self::update_config($cm, $miniapp, (array)$config);
        $backend = backend::create($miniapp);
        $this->assertSame($courselimit, $backend->get_upload_limit($cm, 'student'));
        $this->assertSame($courselimit, app_files::get_upload_limit($cm, 'student'));

        [$cm, $miniapp] = $this->create_questionnaire($course);
        $this->assertSame(0, backend::create($miniapp)->get_upload_limit($cm, 'student'));
    }
}
