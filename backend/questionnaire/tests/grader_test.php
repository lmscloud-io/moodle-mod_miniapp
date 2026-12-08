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
     * An html answer is compared by its plain text: tags as spaces between blocks, entities decoded
     */
    public function test_is_correct_html(): void {
        $html = self::question(['id' => 'q', 'type' => 'html', 'grading' => ['correct' => ['Paris', 'New York', 'Tom & Jerry']]]);
        $this->assertTrue(grader::is_correct($html, '<b>Paris</b>'));
        $this->assertTrue(grader::is_correct($html, '<p>New</p><p>York</p>'));
        $this->assertTrue(grader::is_correct($html, 'New<br />York'));
        $this->assertTrue(grader::is_correct($html, 'New&nbsp;York'));
        $this->assertTrue(grader::is_correct($html, '<p>Tom &amp; Jerry</p>'));
        $this->assertFalse(grader::is_correct($html, '<p>Pa</p><p>ris</p>'));

        $this->assertSame('a < b', grader::get_plain_text('<p>a &lt; b</p>'));
        $this->assertSame('Pa ris', grader::get_plain_text('<div>Pa</div><div>ris</div>'));
        $this->assertSame('one two', grader::get_plain_text('<i>one</i> <b>two</b>'));
        $this->assertSame('boldly', grader::get_plain_text('<b>bold</b>ly'));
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
            'q1' => ['mark' => 3.0, 'maxmark' => 3.0, 'correct' => true, 'manual' => false, 'teacher' => false, 'comment' => null],
            'q2' => ['mark' => 0.0, 'maxmark' => 1.0, 'correct' => false, 'manual' => false, 'teacher' => false, 'comment' => null],
            'q3' => ['mark' => 0.0, 'maxmark' => 1.0, 'correct' => false, 'manual' => false, 'teacher' => false, 'comment' => null],
        ], $marks);
        $this->assertFalse(grader::needs_grading($marks));
        $this->assertEqualsWithDelta(0.6, grader::get_rawgrade($marks), 0.00001);
        $this->assertNull(grader::get_rawgrade(grader::get_marks(config::parse('{"questions": []}'), [])));
    }

    /**
     * A questionnaire with an automatic question and two manual ones
     *
     * @return config
     */
    private static function manual_config(): config {
        return config::parse(json_encode(['questions' => [
            ['id' => 'fruit', 'type' => 'text', 'grading' => ['correct' => ['apple'], 'maxgrade' => 2]],
            ['id' => 'essay', 'type' => 'text', 'grading' => ['manual' => true, 'maxgrade' => 2]],
            ['id' => 'small', 'type' => 'text', 'optional' => true, 'grading' => ['manual' => true, 'maxgrade' => 0.3]],
        ]]));
    }

    /**
     * Teacher marks replace the automatic marks, and manual questions without a mark make the attempt need grading
     */
    public function test_teacher_marks(): void {
        $config = self::manual_config();
        $answers = ['fruit' => 'pear', 'essay' => 'Because'];

        $marks = grader::get_marks($config, $answers);
        $this->assertSame(
            ['mark' => null, 'maxmark' => 2.0, 'correct' => null, 'manual' => true, 'teacher' => false, 'comment' => null],
            $marks['essay']
        );
        $this->assertTrue(grader::needs_grading($marks));
        $this->assertNull(grader::get_rawgrade($marks));

        // Partial marks, full marks for a wrong automatic answer, a sum of floats that reaches the maximum, a comment.
        $grading = [
            'fruit' => ['mark' => 2.0, 'comment' => null],
            'essay' => ['mark' => 1.5, 'comment' => 'Short'],
            'small' => ['mark' => 0.1 + 0.2, 'comment' => null],
        ];
        $marks = grader::get_marks($config, $answers, $grading);
        $this->assertSame(
            ['mark' => 2.0, 'maxmark' => 2.0, 'correct' => true, 'manual' => false, 'teacher' => true, 'comment' => null],
            $marks['fruit']
        );
        $this->assertSame(
            ['mark' => 1.5, 'maxmark' => 2.0, 'correct' => false, 'manual' => true, 'teacher' => true, 'comment' => 'Short'],
            $marks['essay']
        );
        $this->assertTrue($marks['small']['correct']);
        $this->assertFalse(grader::needs_grading($marks));
        $this->assertEqualsWithDelta(3.8 / 4.3, grader::get_rawgrade($marks), 0.00001);

        // A mark above the maximum is ignored, and a comment without a mark keeps the automatic mark.
        $grading = ['essay' => ['mark' => 3.0, 'comment' => null], 'fruit' => ['mark' => null, 'comment' => 'Check spelling']];
        $marks = grader::get_marks($config, $answers, $grading);
        $this->assertNull($marks['essay']['mark']);
        $this->assertFalse($marks['essay']['teacher']);
        $this->assertSame(0.0, $marks['fruit']['mark']);
        $this->assertFalse($marks['fruit']['teacher']);
        $this->assertSame('Check spelling', $marks['fruit']['comment']);
    }

    /**
     * The teacher's marks are read from the attempt data, ignoring anything malformed
     */
    public function test_get_grading(): void {
        $this->assertSame([], grader::get_grading(null));
        $this->assertSame([], grader::get_grading(['answers' => []]));
        $this->assertSame([], grader::get_grading(['grading' => 'x']));
        $data = ['grading' => [
            'q1' => ['mark' => 4, 'comment' => 'Good'],
            'q2' => ['mark' => 'x', 'comment' => 5],
            'q3' => 'x',
            'q4' => ['comment' => 'Only a comment'],
        ]];
        $this->assertSame([
            'q1' => ['mark' => 4.0, 'comment' => 'Good'],
            'q4' => ['mark' => null, 'comment' => 'Only a comment'],
        ], grader::get_grading($data));
        $this->assertSame(
            ['q1' => ['mark' => 4.0, 'comment' => 'Good'], 'q4' => ['comment' => 'Only a comment']],
            grader::export_grading(grader::get_grading($data))
        );
    }

    /**
     * After a change of the configuration, a mark above the new maximum is dropped and its comment kept, and the
     * marks and comments of questions that were removed or are no longer graded are dropped
     */
    public function test_clean_grading(): void {
        $grading = [
            'essay' => ['mark' => 3.0, 'comment' => 'Long'],
            'fruit' => ['mark' => 3.0, 'comment' => null],
            'small' => ['mark' => 0.2, 'comment' => null],
            'gone' => ['mark' => 1.0, 'comment' => 'Removed'],
        ];
        $this->assertSame([
            'essay' => ['mark' => null, 'comment' => 'Long'],
            'small' => ['mark' => 0.2, 'comment' => null],
        ], grader::clean_grading(self::manual_config(), $grading));

        $ungraded = config::parse(json_encode(['questions' => [['id' => 'essay', 'type' => 'text']]]));
        $this->assertSame([], grader::clean_grading($ungraded, ['essay' => ['mark' => 1.0, 'comment' => 'Good']]));
    }
}
