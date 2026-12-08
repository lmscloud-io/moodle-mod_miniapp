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
 * Answer statistics: how many respondents gave each answer to each question
 *
 * @package    miniappbackend_questionnaire
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stats {
    /**
     * Counts the answers to each question
     *
     * Choice questions list every option in its order, those nobody picked included. Text answers are matched as
     * the grader matches them and shown in their most frequent spelling; html answers are counted and shown as plain
     * text. Numbers are counted by value, rounded to the step of the question if it has one, and shown as first
     * given. Text and number answers are sorted by count, highest first. Questions with "stats": false, rawtext and file
     * questions are left out.
     *
     * @param config $config
     * @param array[] $answersets cleaned answers of each respondent, question id => answer
     * @return \stdClass question id => ['answered' => int, 'answers' => [['value' => mixed, 'count' => int], ...]]
     */
    public static function count(config $config, array $answersets): \stdClass {
        $result = new \stdClass();
        foreach ($config->questions as $question) {
            if ((isset($question->stats) && !$question->stats) || in_array($question->type, config::MANUAL_ONLY_TYPES, true)) {
                continue;
            }
            $answers = [];
            foreach ($answersets as $answerset) {
                if (array_key_exists($question->id, $answerset)) {
                    $answers[] = $answerset[$question->id];
                }
            }
            $result->{$question->id} = [
                'answered' => count($answers),
                'answers' => $question->type === config::TYPE_CHOICE
                    ? self::count_choice($question, $answers)
                    : self::count_values($question, $answers),
            ];
        }
        return $result;
    }

    /**
     * Counts the answers to a choice question
     *
     * @param \stdClass $question
     * @param array $answers an option id, or a list of them for a question with several options
     * @return array[] each option with its count, in the order of the options
     */
    protected static function count_choice(\stdClass $question, array $answers): array {
        $counts = array_fill_keys(array_column($question->options, 'id'), 0);
        foreach ($answers as $answer) {
            foreach ((array)$answer as $id) {
                $counts[$id]++;
            }
        }
        $result = [];
        foreach ($counts as $id => $count) {
            $result[] = ['value' => (string)$id, 'count' => $count];
        }
        return $result;
    }

    /**
     * The key that numbers counted together share
     *
     * With a step, the number of steps from the minimum (or 0), rounded as the answer check allows; otherwise the
     * exact value, with -0 as 0.
     *
     * @param \stdClass $question
     * @param int|float $value
     * @return string
     */
    protected static function get_number_key(\stdClass $question, int|float $value): string {
        if (isset($question->step)) {
            return sprintf('%.0f', round(($value - ($question->min ?? 0)) / $question->step) + 0.0);
        }
        return is_int($value) ? (string)$value : sprintf('%.17g', $value + 0.0);
    }

    /**
     * Counts the answers to a text or a number question
     *
     * @param \stdClass $question
     * @param array $answers
     * @return array[] each distinct answer with its count, the highest count first, then by the matching key
     */
    protected static function count_values(\stdClass $question, array $answers): array {
        $text = in_array($question->type, [config::TYPE_TEXT, config::TYPE_HTML], true);
        $casesensitive = !empty($question->grading->casesensitive);
        $groups = [];
        foreach ($answers as $answer) {
            if ($text) {
                $answer = grader::get_answer_text($question, $answer);
                $key = grader::normalise($answer, $casesensitive);
                $spelling = grader::normalise($answer, true);
            } else {
                $key = self::get_number_key($question, $answer);
            }
            $groups[$key] ??= ['count' => 0, 'value' => $answer, 'spellings' => []];
            $groups[$key]['count']++;
            if ($text) {
                $groups[$key]['spellings'][$spelling] = ($groups[$key]['spellings'][$spelling] ?? 0) + 1;
            }
        }

        $result = [];
        foreach ($groups as $key => $group) {
            if ($text) {
                // The most frequent spelling; arsort() keeps the first one seen on a tie.
                arsort($group['spellings']);
                $group['value'] = (string)array_key_first($group['spellings']);
            }
            $result[] = ['key' => (string)$key, 'value' => $group['value'], 'count' => $group['count']];
        }
        usort($result, function (array $a, array $b) use ($text): int {
            if ($a['count'] !== $b['count']) {
                return $b['count'] <=> $a['count'];
            }
            return $text ? strcmp($a['key'], $b['key']) : (float)$a['value'] <=> (float)$b['value'];
        });
        return array_map(fn(array $entry) => ['value' => $entry['value'], 'count' => $entry['count']], $result);
    }
}
