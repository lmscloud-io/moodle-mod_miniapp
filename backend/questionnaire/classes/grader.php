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

/**
 * Grading rules of the questionnaire
 *
 * A graded answer gets all the marks of its question or none, and a graded question without an answer gets 0.
 *
 * @package    miniappbackend_questionnaire
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grader {
    /**
     * Whether the answer to a graded question is correct
     *
     * @param \stdClass $question question with grading->correct
     * @param mixed $answer valid answer of the question's type
     * @return bool
     */
    public static function is_correct(\stdClass $question, mixed $answer): bool {
        $correct = $question->grading->correct;
        if ($question->type === config::TYPE_CHOICE) {
            if (empty($question->multiple)) {
                return in_array($answer, $correct, true);
            }
            $selected = array_values(array_unique((array)$answer));
            sort($selected);
            sort($correct);
            return $selected === $correct;
        } else if ($question->type === config::TYPE_TEXT) {
            $casesensitive = !empty($question->grading->casesensitive);
            $answer = self::normalise((string)$answer, $casesensitive);
            foreach ($correct as $accepted) {
                if (self::normalise($accepted, $casesensitive) === $answer) {
                    return true;
                }
            }
            return false;
        }
        foreach ($correct as $accepted) {
            $value = config::is_number($accepted) ? $accepted : $accepted->value;
            $tolerance = config::is_number($accepted) ? 0 : ($accepted->tolerance ?? 0);
            if (abs($answer - $value) <= $tolerance + 1e-9) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normalises a text answer for comparison: trims it, collapses the spaces and ignores the case
     *
     * @param string $text
     * @param bool $casesensitive
     * @return string
     */
    public static function normalise(string $text, bool $casesensitive): string {
        $text = preg_replace('/\s+/u', ' ', trim(preg_replace('/^\s+|\s+$/u', '', $text)));
        return $casesensitive ? $text : \core_text::strtolower($text);
    }

    /**
     * Marks of the graded questions
     *
     * @param config $config
     * @param array $answers question id => answer
     * @return array[] question id => ['mark' => float, 'maxmark' => float, 'correct' => bool], graded questions only
     */
    public static function get_marks(config $config, array $answers): array {
        $marks = [];
        foreach ($config->questions as $question) {
            $maxmark = config::get_maxmark($question);
            if ($maxmark <= 0) {
                continue;
            }
            $correct = array_key_exists($question->id, $answers) && self::is_correct($question, $answers[$question->id]);
            $marks[$question->id] = ['mark' => $correct ? $maxmark : 0.0, 'maxmark' => $maxmark, 'correct' => $correct];
        }
        return $marks;
    }

    /**
     * Score of an attempt as a fraction from 0 to 1
     *
     * @param array[] $marks as get_marks() returns them
     * @return float|null null if no question is graded
     */
    public static function get_rawgrade(array $marks): ?float {
        $maxmarks = array_sum(array_column($marks, 'maxmark'));
        return $maxmarks > 0 ? array_sum(array_column($marks, 'mark')) / $maxmarks : null;
    }
}
