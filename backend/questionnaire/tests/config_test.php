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

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_questionnaire\config::class)]
/**
 * Tests for the configuration of the questionnaire
 *
 * @covers     \miniappbackend_questionnaire\config
 * @package    miniappbackend_questionnaire
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class config_test extends \advanced_testcase {
    /**
     * Example configuration with every type, the reserved keys and display fields
     *
     * @return string
     */
    public static function get_example(): string {
        return json_encode([
            'questions' => [
                ['id' => 'fruit', 'type' => 'choice', 'display' => ['text' => 'Which is a fruit?'],
                    'options' => [['id' => 'a', 'display' => ['text' => 'Apple']], ['id' => 'c']],
                    'grading' => ['maxgrade' => 2, 'correct' => ['a']],
                    'feedback' => ['correct' => 'Yes!', 'options' => ['c' => 'A carrot is a root.']]],
                ['id' => 'word', 'type' => 'text', 'optional' => true, 'stats' => false, 'limit' => 40,
                    'display' => ['text' => 'Name a red fruit.'],
                    'grading' => ['correct' => ['apple', 'an apple'], 'casesensitive' => false]],
                ['id' => 'rate', 'type' => 'number', 'min' => 1, 'max' => 5, 'step' => 1,
                    'display' => ['text' => 'How much?', 'style' => new \stdClass()],
                    'teacheronly' => ['note' => 'Compare with last term.']],
                ['id' => 'essay', 'type' => 'text', 'optional' => true, 'grading' => ['manual' => true, 'maxgrade' => 5]],
            ],
            'maxattempts' => 0,
            'buildonlast' => true,
            'teacherattempts' => 'all',
            'grademethod' => 'average',
            'review' => 'answers',
            'stats' => 'aftersubmission',
        ]);
    }

    /**
     * A valid configuration is parsed with its settings, and the views get the questions without the hidden keys
     */
    public function test_parse(): void {
        $config = config::parse(self::get_example());
        $this->assertCount(4, $config->questions);
        $this->assertSame(0, $config->maxattempts);
        $this->assertTrue($config->buildonlast);
        $this->assertSame('all', $config->teacherattempts);
        $this->assertSame('average', $config->grademethod);
        $this->assertSame('answers', $config->review);
        $this->assertSame('aftersubmission', $config->stats);
        $this->assertTrue($config->is_graded());
        $this->assertSame(2.0, config::get_maxmark($config->get_question('fruit')));
        $this->assertSame(1.0, config::get_maxmark($config->get_question('word')));
        $this->assertSame(0.0, config::get_maxmark($config->get_question('rate')));
        $this->assertSame(5.0, config::get_maxmark($config->get_question('essay')));
        $this->assertTrue(config::is_manual($config->get_question('essay')));
        $this->assertFalse(config::is_manual($config->get_question('fruit')));
        $this->assertFalse(config::is_manual($config->get_question('rate')));
        $manual = config::parse('{"questions": [{"id": "q", "type": "number", "grading": {"manual": true}}]}');
        $this->assertSame(1.0, config::get_maxmark($manual->get_question('q')));
        $this->assertTrue($manual->is_graded());
        $this->assertNull($config->get_question('other'));

        // Students get no grading, feedback or teacher-only data; teachers get no grading data.
        // The display fields stay as they were, an empty object included.
        $student = json_decode(json_encode($config->export_questions('student')), true);
        $this->assertSame(['id', 'type', 'display', 'options'], array_keys($student[0]));
        $this->assertFalse($student[1]['stats']);
        $this->assertSame(40, $student[1]['limit']);
        $this->assertSame(
            '{"id":"rate","type":"number","min":1,"max":5,"step":1,"display":{"text":"How much?","style":{}}}',
            json_encode($config->export_questions('student')[2])
        );
        $teacher = json_decode(json_encode($config->export_questions('teacher')), true);
        $this->assertSame(['id', 'type', 'display', 'options', 'feedback'], array_keys($teacher[0]));
        $this->assertSame(['note' => 'Compare with last term.'], $teacher[2]['teacheronly']);
        $this->assertArrayHasKey('grading', (array)$config->get_question('fruit'));

        // The views get the default limit of a text question without one.
        $config = config::parse('{"questions": [{"id": "q", "type": "text"}]}');
        $this->assertSame(255, $config->export_questions('student')[0]->limit);
        $this->assertSame(255, config::get_text_limit($config->get_question('q')));
        $this->assertFalse(isset($config->get_question('q')->limit));

        // An empty configuration is a questionnaire without questions, with the default settings.
        $config = config::parse('');
        $this->assertSame([], $config->questions);
        $this->assertSame(1, $config->maxattempts);
        $this->assertSame('marks', $config->review);
        $this->assertSame('never', $config->stats);
        $this->assertFalse($config->is_graded());
    }

    /**
     * Invalid configurations and the problem reported for each
     *
     * @return array
     */
    public static function invalid_provider(): array {
        $q = ['id' => 'q1', 'type' => 'text'];
        $choice = ['id' => 'q1', 'type' => 'choice', 'options' => [['id' => 'a'], ['id' => 'b']]];
        $config = fn(array ...$questions) => json_encode(['questions' => $questions]);
        return [
            'list' => ['[]', 'The configuration must be a JSON object.'],
            'unknown key' => ['{"maxattempt": 1}', 'Unknown key "maxattempt"'],
            'setting' => ['{"maxattempts": -1}', '"maxattempts" must be a whole number'],
            'review' => ['{"review": "all"}', '"review" must be'],
            'stats setting' => ['{"stats": "after"}', '"stats" must be "never", "aftersubmission" or "always".'],
            'questions' => ['{"questions": {}}', '"questions" must be a list'],
            'no id' => [$config(['type' => 'text']), 'Question #1: every question needs an "id"'],
            'duplicate id' => [$config($q, $q), 'Question "q1": another question has the same id.'],
            'type' => [$config(['type' => 'essay'] + $q), 'Question "q1": "type" must be'],
            'optional' => [$config(['optional' => 1] + $q), '"optional" must be true or false.'],
            'question stats' => [$config(['stats' => 'no'] + $q), '"stats" must be true or false.'],
            'display field' => [$config(['text' => 'Hi'] + $q), 'Question "q1": unknown key "text". The allowed keys'],
            'key of another type' => [$config(['multiple' => true] + $q), 'unknown key "multiple"'],
            'display string' => [$config(['display' => 'Hi'] + $q), '"display" must be a JSON object.'],
            'feedback string' => [$config(['feedback' => 'Well done'] + $q), '"feedback" must be a JSON object.'],
            'no options' => [$config(['id' => 'q1', 'type' => 'choice']), 'a choice question needs "options"'],
            'option ids' => [$config(['options' => [['id' => 'a'], ['id' => 'a']]] + $choice), 'needs "options"'],
            'option field' => [
                $config(['options' => [['id' => 'a', 'text' => 'A']]] + $choice),
                'unknown key "text" in an option. The allowed keys are: id, display.',
            ],
            'option display' => [
                $config(['options' => [['id' => 'a', 'display' => []]]] + $choice),
                '"options.display" must be a JSON object.',
            ],
            'min max' => [$config(['id' => 'q1', 'type' => 'number', 'min' => 5, 'max' => 1]), '"min" must not be'],
            'step' => [$config(['id' => 'q1', 'type' => 'number', 'step' => 0]), '"step" must be greater than 0.'],
            'limit zero' => [$config(['limit' => 0] + $q), '"limit" must be a whole number from 1 to 10000.'],
            'limit above the cap' => [$config(['limit' => 10001] + $q), '"limit" must be a whole number from 1 to 10000.'],
            'limit string' => [$config(['limit' => '50'] + $q), '"limit" must be a whole number from 1 to 10000.'],
            'limit in choice' => [$config(['limit' => 5] + $choice), 'unknown key "limit"'],
            'grading key' => [$config(['grading' => ['case-sensitive' => true]] + $q), 'unknown key "case-sensitive"'],
            'maxgrade' => [$config(['grading' => ['maxgrade' => -1, 'correct' => ['x']]] + $q), '"grading.maxgrade" must be'],
            'maxgrade without correct' => [$config(['grading' => ['maxgrade' => 2]] + $q), '"grading.correct" is missing'],
            'casesensitive in choice' => [
                $config(['grading' => ['correct' => ['a'], 'casesensitive' => true]] + $choice),
                '"grading.casesensitive"',
            ],
            'correct option' => [$config(['grading' => ['correct' => ['c']]] + $choice), 'a list of ids of the options'],
            'correct text' => [$config(['grading' => ['correct' => 'apple']] + $q), 'a list of accepted answers'],
            'manual not boolean' => [$config(['grading' => ['manual' => 'yes']] + $q), '"grading.manual" must be true or false.'],
            'manual with correct' => [
                $config(['grading' => ['manual' => true, 'correct' => ['x']]] + $q),
                'cannot have "correct"',
            ],
            'manual case' => [$config(['grading' => ['manual' => true, 'casesensitive' => true]] + $q), 'cannot have "correct"'],
            'manual maxgrade' => [$config(['grading' => ['manual' => true, 'maxgrade' => 0]] + $q), 'must be greater than 0'],
            'correct number' => [
                $config(['id' => 'q1', 'type' => 'number', 'grading' => ['correct' => [['value' => 1, 'tolerance' => -1]]]]),
                'a list of numbers',
            ],
            'correct text with a tag' => [
                $config(['grading' => ['correct' => ['<b>apple</b>']]] + $q),
                'each a non-empty string without HTML tags',
            ],
            'correct html with a tag' => [
                $config(['id' => 'q1', 'type' => 'html', 'grading' => ['correct' => ['a<br>b']]]),
                'each a non-empty string without HTML tags',
            ],
            'limit in html' => [$config(['id' => 'q1', 'type' => 'html', 'limit' => 0]), '"limit" must be a whole number'],
            'limit in rawtext' => [
                $config(['id' => 'q1', 'type' => 'rawtext', 'limit' => 10001]),
                '"limit" must be a whole number',
            ],
            'correct rawtext' => [
                $config(['id' => 'q1', 'type' => 'rawtext', 'grading' => ['correct' => ['x']]]),
                'A rawtext question is not graded automatically',
            ],
            'casesensitive rawtext' => [
                $config(['id' => 'q1', 'type' => 'rawtext', 'grading' => ['casesensitive' => true]]),
                'A rawtext question is not graded automatically',
            ],
            'rawtext in statistics' => [
                $config(['id' => 'q1', 'type' => 'rawtext', 'stats' => true]),
                'a rawtext question is never in the answer statistics',
            ],
            'file without accept' => [$config(['id' => 'q1', 'type' => 'file']), '"accept" must be a list of file types'],
            'file accept not a list' => [
                $config(['id' => 'q1', 'type' => 'file', 'accept' => 'web_image']),
                '"accept" must be a list of file types',
            ],
            'file accept empty' => [$config(['id' => 'q1', 'type' => 'file', 'accept' => []]), '"accept" must be a list'],
            'file unknown type' => [
                $config(['id' => 'q1', 'type' => 'file', 'accept' => ['web_image', 'nosuchtype']]),
                'unknown file types in "accept": .nosuchtype.',
            ],
            'file maxfiles 0' => [
                $config(['id' => 'q1', 'type' => 'file', 'accept' => ['*'], 'maxfiles' => 0]),
                '"maxfiles" must be a whole number from 1 to 20.',
            ],
            'file maxfiles 21' => [
                $config(['id' => 'q1', 'type' => 'file', 'accept' => ['*'], 'maxfiles' => 21]),
                '"maxfiles" must be a whole number from 1 to 20.',
            ],
            'file maxbytes' => [
                $config(['id' => 'q1', 'type' => 'file', 'accept' => ['*'], 'maxbytes' => -1]),
                '"maxbytes" must be a whole number of bytes, greater than 0.',
            ],
            'file in statistics' => [
                $config(['id' => 'q1', 'type' => 'file', 'accept' => ['*'], 'stats' => true]),
                'a file question is never in the answer statistics',
            ],
            'correct file' => [
                $config(['id' => 'q1', 'type' => 'file', 'accept' => ['*'], 'grading' => ['correct' => ['a.png']]]),
                'A file question is not graded automatically',
            ],
            'file limit' => [
                $config(['id' => 'q1', 'type' => 'file', 'accept' => ['*'], 'limit' => 10]),
                'unknown key "limit"',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_provider')]
    /**
     * Each problem is reported with a message that names the question
     *
     * @dataProvider invalid_provider
     * @param string $json
     * @param string $message
     */
    public function test_invalid(string $json, string $message): void {
        try {
            config::parse($json);
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * The three text types take a limit, html takes the grading of text, and rawtext is graded by hand only
     */
    public function test_text_types(): void {
        $config = config::parse(json_encode(['questions' => [
            ['id' => 'plain', 'type' => 'text', 'limit' => 20, 'grading' => ['correct' => ['x < 5']]],
            ['id' => 'rich', 'type' => 'html', 'limit' => 500, 'grading' => ['correct' => ['Paris'], 'casesensitive' => true]],
            ['id' => 'raw', 'type' => 'rawtext', 'limit' => 10000, 'stats' => false, 'grading' => ['manual' => true]],
            ['id' => 'raw2', 'type' => 'rawtext'],
        ]]));
        $limits = array_column($config->export_questions('student'), 'limit', 'id');
        $this->assertSame(['plain' => 20, 'rich' => 500, 'raw' => 10000, 'raw2' => 255], $limits);
    }

    /**
     * A file question accepts the listed types, one file by default, up to the smaller of its limit and the course's;
     * the frame may record what it accepts
     */
    public function test_file_type(): void {
        $config = config::parse(json_encode(['questions' => [
            ['id' => 'photo', 'type' => 'file', 'accept' => ['web_image'], 'maxbytes' => 1000, 'grading' => ['manual' => true]],
            ['id' => 'voice', 'type' => 'file', 'accept' => ['web_audio', '.webm'], 'maxfiles' => 3, 'stats' => false],
            ['id' => 'any', 'type' => 'file', 'accept' => ['*'], 'optional' => true],
        ]]));
        $questions = [];
        foreach ($config->export_questions('student', 5000) as $question) {
            $questions[$question->id] = $question;
        }
        $this->assertStringContainsString('.jpg', $questions['photo']->accept);
        $this->assertStringContainsString('.webp', $questions['photo']->accept);
        $this->assertStringNotContainsString('.mp3', $questions['photo']->accept);
        $this->assertSame(explode(',', $questions['photo']->accept), array_unique(explode(',', $questions['photo']->accept)));
        $this->assertStringContainsString('.mp3', $questions['voice']->accept);
        $this->assertStringContainsString('.webm', $questions['voice']->accept);
        $this->assertSame('', $questions['any']->accept);
        $this->assertSame([1, 3, 1], [$questions['photo']->maxfiles, $questions['voice']->maxfiles, $questions['any']->maxfiles]);
        $this->assertSame([1000, 5000, 5000], [$questions['photo']->maxbytes, $questions['voice']->maxbytes,
            $questions['any']->maxbytes]);
        $this->assertSame(1000, config::get_maxbytes($config->get_question('photo'), 5000));
        $this->assertSame(500, config::get_maxbytes($config->get_question('photo'), 500));
    }

    /**
     * The example in the instructions for the skills is a valid configuration
     */
    public function test_instructions_example(): void {
        $this->assertSame(1, preg_match('/\x60{3}json\n(.*?)\x60{3}/s', backend::get_instructions(), $matches));
        $config = config::parse($matches[1]);
        $this->assertCount(1, $config->questions);
        $this->assertSame('answers', $config->review);
    }

    /**
     * The skill tells apps to show what students typed as text, since it reaches the frames of other users
     */
    public function test_instructions_answers_as_text(): void {
        $this->assertStringContainsString('never as HTML', backend::get_instructions());
    }
}
