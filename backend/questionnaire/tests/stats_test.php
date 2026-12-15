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

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_questionnaire\stats::class)]
/**
 * Tests for the answer statistics of the questionnaire
 *
 * @covers     \miniappbackend_questionnaire\stats
 * @package    miniappbackend_questionnaire
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class stats_test extends \advanced_testcase {
    /**
     * Counts of the answers of one question, as the app receives them
     *
     * @param array $question
     * @param array $answers the answers of the respondents to this question, null for a respondent without one
     * @return array with answered and answers
     */
    private static function count_answers(array $question, array $answers): array {
        $config = config::parse(json_encode(['questions' => [$question]]));
        $answersets = array_map(fn($answer) => $answer === null ? [] : [$question['id'] => $answer], $answers);
        return json_decode(json_encode(stats::count($config, $answersets)), true)[$question['id']];
    }

    /**
     * Choice questions get every option in its order, those nobody picked included
     */
    public function test_choice(): void {
        $options = [['id' => 'a'], ['id' => 'b'], ['id' => 'c']];
        $single = ['id' => 'q', 'type' => 'choice', 'options' => $options];
        $this->assertSame(['answered' => 3, 'answers' => [
            ['value' => 'a', 'count' => 2],
            ['value' => 'b', 'count' => 0],
            ['value' => 'c', 'count' => 1],
        ]], self::count_answers($single, ['a', 'a', 'c']));

        // With several options, a respondent counts once for each option picked.
        $multiple = ['multiple' => true] + $single;
        $this->assertSame(['answered' => 2, 'answers' => [
            ['value' => 'a', 'count' => 2],
            ['value' => 'b', 'count' => 1],
            ['value' => 'c', 'count' => 0],
        ]], self::count_answers($multiple, [['a', 'b'], ['a']]));
    }

    /**
     * Text answers are matched as the grader matches them and shown in their most frequent spelling
     */
    public function test_text(): void {
        $question = ['id' => 'q', 'type' => 'text'];
        $answers = ['Fun', 'fun', ' fun  ', 'Hard work', 'hard   work', 'Hard work', 'Été', 'été'];
        $this->assertSame(['answered' => 8, 'answers' => [
            ['value' => 'fun', 'count' => 3],
            ['value' => 'Hard work', 'count' => 3],
            ['value' => 'Été', 'count' => 2],
        ]], self::count_answers($question, $answers));

        // Case-sensitive answers are counted apart.
        $question['grading'] = ['correct' => ['Fun'], 'casesensitive' => true];
        $this->assertSame(['answered' => 3, 'answers' => [
            ['value' => 'fun', 'count' => 2],
            ['value' => 'Fun', 'count' => 1],
        ]], self::count_answers($question, ['Fun', 'fun', ' fun  ']));
    }

    /**
     * Html answers are counted by their plain text, which the statistics show, without a placeholder that the tags spell
     */
    public function test_html(): void {
        $question = ['id' => 'q', 'type' => 'html'];
        $answers = ['<i>fun</i>', 'fun', '<p>Fun</p>', '<b>hard</b> work', 'Tom &amp; Jerry', 'k=@@PLUGIN<b>F</b>ILE@@'];
        $this->assertSame(['answered' => 6, 'answers' => [
            ['value' => 'fun', 'count' => 3],
            ['value' => 'hard work', 'count' => 1],
            ['value' => 'k=', 'count' => 1],
            ['value' => 'Tom & Jerry', 'count' => 1],
        ]], self::count_answers($question, $answers));
    }

    /**
     * Raw text answers are never in the statistics
     */
    public function test_rawtext(): void {
        $questions = [['id' => 'raw', 'type' => 'rawtext'], ['id' => 'q', 'type' => 'text']];
        $config = config::parse(json_encode(['questions' => $questions]));
        $counts = (array)stats::count($config, [['raw' => 'x', 'q' => 'y']]);
        $this->assertSame(['q'], array_keys($counts));
    }

    /**
     * File answers are never counted
     */
    public function test_file(): void {
        $questions = [['id' => 'photo', 'type' => 'file', 'accept' => ['web_image']], ['id' => 'q', 'type' => 'text']];
        $config = config::parse(json_encode(['questions' => $questions]));
        $counts = (array)stats::count($config, [['photo' => [['filename' => 'a.jpg']], 'q' => 'y']]);
        $this->assertSame(['q'], array_keys($counts));
    }

    /**
     * Numbers are counted by their exact value, whether given as an integer or not
     */
    public function test_number(): void {
        $question = ['id' => 'q', 'type' => 'number'];
        $this->assertSame(['answered' => 5, 'answers' => [
            ['value' => 5, 'count' => 3],
            ['value' => 4, 'count' => 1],
            ['value' => 4.5, 'count' => 1],
        ]], self::count_answers($question, [5, 4, 5.0, 4.5, 5]));

        // Values that differ only in the 16th digit stay apart, and -0 is 0.
        $this->assertSame(['answered' => 4, 'answers' => [
            ['value' => 0, 'count' => 2],
            ['value' => 1.000000000000001, 'count' => 1],
            ['value' => 1.000000000000002, 'count' => 1],
        ]], self::count_answers($question, [0, -0.0, 1.000000000000001, 1.000000000000002]));
    }

    /**
     * With a step, numbers are counted by the number of steps from the minimum, so rounding errors do not split them
     */
    public function test_number_step(): void {
        $question = ['id' => 'q', 'type' => 'number', 'min' => 0.1, 'step' => 0.1];
        $this->assertSame(['answered' => 3, 'answers' => [
            ['value' => 0.3, 'count' => 2],
            ['value' => 0.1, 'count' => 1],
        ]], self::count_answers($question, [0.3, 0.30000000000000004, 0.1]));
    }

    /**
     * Respondents without an answer are not counted, and questions without statistics are left out
     */
    public function test_unanswered_and_excluded(): void {
        $question = ['id' => 'q', 'type' => 'text', 'optional' => true];
        $expected = ['answered' => 1, 'answers' => [['value' => 'yes', 'count' => 1]]];
        $this->assertSame($expected, self::count_answers($question, ['yes', null, null]));
        $this->assertSame(['answered' => 0, 'answers' => []], self::count_answers($question, []));

        $config = config::parse(json_encode(['questions' => [$question, ['id' => 'hidden', 'stats' => false] + $question]]));
        $this->assertSame(['q'], array_keys((array)stats::count($config, [['q' => 'yes', 'hidden' => 'secret']])));

        $config = config::parse(json_encode(['questions' => [['id' => 'hidden', 'stats' => false] + $question]]));
        $this->assertSame('{}', json_encode(stats::count($config, [['hidden' => 'secret']])));
        $this->assertSame('{}', json_encode(stats::count(config::parse(''), [])));
    }
}
