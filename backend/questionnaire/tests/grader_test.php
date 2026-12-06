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

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_questionnaire\grader::class)]
/**
 * Tests for the grading rules of the questionnaire
 *
 * @covers     \miniappbackend_questionnaire\grader
 * @package    miniappbackend_questionnaire
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class grader_test extends \advanced_testcase {
    /**
     * A question decoded as the configuration decodes it
     *
     * @param array $question
     * @return \stdClass
     */
    private static function question(array $question): \stdClass {
        return json_decode(json_encode($question));
    }

    /**
     * Each type has its rule, and several answers can be correct
     */
    public function test_is_correct(): void {
        $options = [['id' => 'a'], ['id' => 'b'], ['id' => 'c']];
        $single = self::question(['id' => 'q', 'type' => 'choice', 'options' => $options, 'grading' => ['correct' => ['a', 'b']]]);
        $this->assertTrue(grader::is_correct($single, 'a'));
        $this->assertTrue(grader::is_correct($single, 'b'));
        $this->assertFalse(grader::is_correct($single, 'c'));

        $multiple = self::question(['id' => 'q', 'type' => 'choice', 'multiple' => true, 'options' => $options,
            'grading' => ['correct' => ['a', 'b']]]);
        $this->assertTrue(grader::is_correct($multiple, ['b', 'a']));
        $this->assertFalse(grader::is_correct($multiple, ['a']));
        $this->assertFalse(grader::is_correct($multiple, ['a', 'b', 'c']));

        $text = self::question(['id' => 'q', 'type' => 'text', 'grading' => ['correct' => ['apple', 'an apple', 'The Apple']]]);
        $this->assertTrue(grader::is_correct($text, '  An   Apple '));
        $this->assertTrue(grader::is_correct($text, 'the apple'));
        $this->assertFalse(grader::is_correct($text, 'apples'));
        $text->grading->casesensitive = true;
        $this->assertTrue(grader::is_correct($text, 'The  Apple'));
        $this->assertFalse(grader::is_correct($text, 'the apple'));

        $number = self::question(['id' => 'q', 'type' => 'number',
            'grading' => ['correct' => [42, ['value' => 3.14, 'tolerance' => 0.01]]]]);
        $this->assertTrue(grader::is_correct($number, 42));
        $this->assertTrue(grader::is_correct($number, 3.149));
        $this->assertFalse(grader::is_correct($number, 3.16));
        $this->assertFalse(grader::is_correct($number, 42.5));
    }

    /**
     * Marks follow the weights of the questions, ungraded questions have none, and a skipped question gets 0
     */
    public function test_marks(): void {
        $config = config::parse(json_encode(['questions' => [
            ['id' => 'q1', 'type' => 'text', 'grading' => ['correct' => ['yes'], 'maxgrade' => 3]],
            ['id' => 'q2', 'type' => 'text', 'grading' => ['correct' => ['yes']]],
            ['id' => 'q3', 'type' => 'text', 'optional' => true, 'grading' => ['correct' => ['yes']]],
            ['id' => 'q4', 'type' => 'text', 'grading' => ['correct' => ['yes'], 'maxgrade' => 0]],
            ['id' => 'q5', 'type' => 'text'],
        ]]));
        $marks = grader::get_marks($config, ['q1' => 'Yes', 'q2' => 'no', 'q4' => 'yes', 'q5' => 'anything']);
        $this->assertSame([
            'q1' => ['mark' => 3.0, 'maxmark' => 3.0, 'correct' => true],
            'q2' => ['mark' => 0.0, 'maxmark' => 1.0, 'correct' => false],
            'q3' => ['mark' => 0.0, 'maxmark' => 1.0, 'correct' => false],
        ], $marks);
        $this->assertEqualsWithDelta(0.6, grader::get_rawgrade($marks), 0.00001);
        $this->assertNull(grader::get_rawgrade(grader::get_marks(config::parse('{"questions": []}'), [])));
    }
}
