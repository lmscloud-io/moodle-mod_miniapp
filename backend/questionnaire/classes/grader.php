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
 * An automatic answer gets all the marks of its question or none, and an automatic question without an answer gets 0.
 * A teacher's mark replaces the automatic mark; a manual question has no mark until the teacher gives one.
 *
 * @package    miniappbackend_questionnaire
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grader {
    /** @var float Tolerance of the comparisons of marks */
    public const TOLERANCE = 1e-9;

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
        } else if (in_array($question->type, [config::TYPE_TEXT, config::TYPE_HTML], true)) {
            $casesensitive = !empty($question->grading->casesensitive);
            $answer = self::normalise(self::get_answer_text($question, (string)$answer), $casesensitive);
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
     * The text of an answer to a text or an html question, as grading and statistics compare it
     *
     * @param \stdClass $question
     * @param string $answer
     * @return string the plain text of an html answer, the answer itself otherwise
     */
    public static function get_answer_text(\stdClass $question, string $answer): string {
        return $question->type === config::TYPE_HTML ? self::get_plain_text($answer) : $answer;
    }

    /**
     * The plain text of HTML: block elements and line breaks become spaces, the other tags go, entities are decoded
     *
     * @param string $html
     * @return string with the spaces collapsed and trimmed
     */
    public static function get_plain_text(string $html): string {
        $blocks = 'address|article|aside|blockquote|br|dd|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|ol|p|pre|'
            . 'section|table|td|th|tr|ul';
        $text = preg_replace('~<(?:/?(?:' . $blocks . '))\b[^>]*>~i', ' ', $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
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
     * The mark of a question is the teacher's mark if it is from 0 to the maximum, otherwise the automatic mark of an
     * automatic question, and none for a manual question.
     *
     * @param config $config
     * @param array $answers question id => answer
     * @param array[] $grading the teacher's marks and comments, as get_grading() returns them
     * @return array[] question id => ['mark' => ?float, 'maxmark' => float, 'correct' => ?bool (null without a mark,
     *     otherwise whether the mark reaches the maximum), 'manual' => bool, 'teacher' => bool (the teacher set the
     *     mark), 'comment' => ?string], graded questions only
     */
    public static function get_marks(config $config, array $answers, array $grading = []): array {
        $marks = [];
        foreach ($config->questions as $question) {
            $maxmark = config::get_maxmark($question);
            if ($maxmark <= 0) {
                continue;
            }
            $manual = config::is_manual($question);
            $teachermark = $grading[$question->id]['mark'] ?? null;
            $teacher = $teachermark !== null && $teachermark >= 0 && $teachermark <= $maxmark + self::TOLERANCE;
            if ($teacher) {
                $mark = $teachermark;
            } else if ($manual) {
                $mark = null;
            } else {
                $correct = array_key_exists($question->id, $answers) && self::is_correct($question, $answers[$question->id]);
                $mark = $correct ? $maxmark : 0.0;
            }
            $marks[$question->id] = [
                'mark' => $mark,
                'maxmark' => $maxmark,
                'correct' => $mark === null ? null : $mark >= $maxmark - self::TOLERANCE,
                'manual' => $manual,
                'teacher' => $teacher,
                'comment' => $grading[$question->id]['comment'] ?? null,
            ];
        }
        return $marks;
    }

    /**
     * Whether an attempt needs grading: a graded question has no mark
     *
     * @param array[] $marks as get_marks() returns them
     * @return bool
     */
    public static function needs_grading(array $marks): bool {
        return in_array(null, array_column($marks, 'mark'), true);
    }

    /**
     * Score of an attempt as a fraction from 0 to 1
     *
     * @param array[] $marks as get_marks() returns them
     * @return float|null null if no question is graded, or while the attempt needs grading
     */
    public static function get_rawgrade(array $marks): ?float {
        $maxmarks = array_sum(array_column($marks, 'maxmark'));
        if ($maxmarks <= 0 || self::needs_grading($marks)) {
            return null;
        }
        return array_sum(array_column($marks, 'mark')) / $maxmarks;
    }

    /**
     * The teacher's marks and comments in the data of an attempt
     *
     * Anything malformed reads as no mark and no comment, and questions with neither are left out.
     *
     * @param mixed $data the decoded data of the attempt, with grading: question id => {mark, comment}
     * @return array[] question id => ['mark' => ?float, 'comment' => ?string]
     */
    public static function get_grading(mixed $data): array {
        $stored = is_array($data) && is_array($data['grading'] ?? null) ? $data['grading'] : [];
        $grading = [];
        foreach ($stored as $id => $entry) {
            $mark = is_array($entry) && config::is_number($entry['mark'] ?? null) ? (float)$entry['mark'] : null;
            $comment = is_array($entry) && is_string($entry['comment'] ?? null) ? $entry['comment'] : null;
            if ($mark !== null || $comment !== null) {
                $grading[$id] = ['mark' => $mark, 'comment' => $comment];
            }
        }
        return $grading;
    }

    /**
     * The teacher's marks and comments as they are stored in the data of an attempt
     *
     * @param array[] $grading as get_grading() returns them
     * @return array[] question id => mark and comment, each only if set
     */
    public static function export_grading(array $grading): array {
        return array_map(fn($entry) => array_filter($entry, fn($value) => $value !== null), $grading);
    }

    /**
     * The teacher's marks after a change of the configuration
     *
     * A mark above the maximum of its question is dropped, and its comment kept. The marks and comments of questions
     * that were removed or are no longer graded are dropped.
     *
     * @param config $config
     * @param array[] $grading as get_grading() returns them
     * @return array[] the same, without the marks above the maximum and without the entries left empty
     */
    public static function clean_grading(config $config, array $grading): array {
        foreach ($grading as $id => $entry) {
            $question = $config->get_question((string)$id);
            $maxmark = $question ? config::get_maxmark($question) : 0.0;
            if ($maxmark <= 0) {
                unset($grading[$id]);
            } else if ($entry['mark'] !== null && $entry['mark'] > $maxmark + self::TOLERANCE) {
                $grading[$id]['mark'] = null;
                if ($entry['comment'] === null) {
                    unset($grading[$id]);
                }
            }
        }
        return $grading;
    }
}
