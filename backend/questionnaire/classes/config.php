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

use mod_miniapp\api_exception;
use mod_miniapp\constants;
use mod_miniapp\field_types;

/**
 * Configuration of a questionnaire: the questions and the settings
 *
 * The configuration is decoded with objects as \stdClass, so that a JSON object and a list stay apart and
 * the display fields reach the app as they were written.
 *
 * @package    miniappbackend_questionnaire
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config {
    /** @var string Question type: one or several of the options */
    public const TYPE_CHOICE = 'choice';

    /** @var string Question type: plain text, without HTML tags */
    public const TYPE_TEXT = field_types::TYPE_TEXT;

    /** @var string Question type: HTML, cleaned before it is stored */
    public const TYPE_HTML = field_types::TYPE_HTML;

    /** @var string Question type: any text, stored as it is sent, never to be shown as HTML */
    public const TYPE_RAWTEXT = field_types::TYPE_RAWTEXT;

    /** @var string[] Question types whose answers are strings */
    public const TEXT_TYPES = field_types::TEXT_TYPES;

    /** @var string Question type: a number */
    public const TYPE_NUMBER = 'number';

    /** @var string Question type: files that the user uploads, kept with the attempt */
    public const TYPE_FILE = field_types::TYPE_FILE;

    /** @var string[] Question types that are only graded by hand and never in the answer statistics */
    public const MANUAL_ONLY_TYPES = [self::TYPE_RAWTEXT, self::TYPE_FILE];

    /** @var string Review after an attempt: nothing */
    public const REVIEW_NONE = 'none';

    /** @var string Review after an attempt: the total score */
    public const REVIEW_GRADE = 'grade';

    /** @var string Review after an attempt: the total and the marks per question */
    public const REVIEW_MARKS = 'marks';

    /** @var string Review after an attempt: the marks, the correct answers and the feedback */
    public const REVIEW_ANSWERS = 'answers';

    /** @var string Answer statistics for students: never */
    public const STATS_NEVER = 'never';

    /** @var string Answer statistics for students: after they finish an attempt */
    public const STATS_AFTERSUBMISSION = 'aftersubmission';

    /** @var string Answer statistics for students: always */
    public const STATS_ALWAYS = 'always';

    /** @var string[] Keys of a question that are never sent to the app or kept back from students */
    public const HIDDEN_KEYS = ['grading', 'feedback', 'teacheronly'];

    /** @var string[] Keys of a question that must be objects; the app shows what is in "display" */
    public const OBJECT_KEYS = ['display', 'grading', 'feedback', 'teacheronly'];

    /** @var string[] Allowed keys in every question; each type allows a few more, see TYPE_KEYS */
    public const QUESTION_KEYS = ['id', 'type', 'optional', 'stats', 'display', 'grading', 'feedback', 'teacheronly'];

    /** @var array[] Allowed keys of each type in addition to QUESTION_KEYS */
    public const TYPE_KEYS = [
        self::TYPE_CHOICE => ['multiple', 'options'],
        self::TYPE_TEXT => ['limit'],
        self::TYPE_HTML => ['limit'],
        self::TYPE_RAWTEXT => ['limit'],
        self::TYPE_NUMBER => ['min', 'max', 'step'],
        self::TYPE_FILE => ['accept', 'maxfiles', 'maxbytes'],
    ];

    /** @var string[] Allowed keys in an option of a choice question */
    public const OPTION_KEYS = ['id', 'display'];

    /** @var string[] Allowed keys in the grading data of a question */
    public const GRADING_KEYS = ['correct', 'maxgrade', 'casesensitive', 'manual'];

    /** @var int Maximum length of a comment of the teacher, in characters */
    public const COMMENT_LIMIT = 5000;

    /** @var \stdClass[] questions as in the configuration, in their order */
    public array $questions = [];

    /** @var int maximum number of attempts, 0 for unlimited */
    public int $maxattempts = 1;

    /** @var bool whether a new attempt starts with the answers of the last attempt */
    public bool $buildonlast = false;

    /** @var string attempts in the teacher view, constants::ATTEMPTS_LAST, ATTEMPTS_BEST or ATTEMPTS_ALL */
    public string $teacherattempts = constants::ATTEMPTS_LAST;

    /** @var string grade method, constants::GRADE_HIGHEST, GRADE_LAST, GRADE_FIRST or GRADE_AVERAGE */
    public string $grademethod = constants::GRADE_HIGHEST;

    /** @var string what students get after an attempt, one of the REVIEW_* constants */
    public string $review = self::REVIEW_MARKS;

    /** @var string when students get the answer statistics, one of the STATS_* constants */
    public string $stats = self::STATS_NEVER;

    /**
     * Parses and validates the configuration
     *
     * @param string $json configuration as entered in the form, empty for a questionnaire without questions
     * @return config
     * @throws api_exception with the message of the first problem found
     */
    public static function parse(string $json): config {
        $config = new self();
        if (trim($json) === '') {
            return $config;
        }
        $data = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new api_exception('The configuration is not valid JSON: ' . json_last_error_msg());
        }
        if (!$data instanceof \stdClass) {
            throw new api_exception('The configuration must be a JSON object.');
        }

        $allowed = ['questions', 'maxattempts', 'buildonlast', 'teacherattempts', 'grademethod', 'review', 'stats'];
        foreach (array_keys((array)$data) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new api_exception('Unknown key "' . $key . '" in the configuration. The allowed keys are: ' .
                    implode(', ', $allowed) . '.');
            }
        }
        if (property_exists($data, 'maxattempts')) {
            if (!is_int($data->maxattempts) || $data->maxattempts < 0) {
                throw new api_exception('"maxattempts" must be a whole number, 0 for unlimited attempts.');
            }
            $config->maxattempts = $data->maxattempts;
        }
        if (property_exists($data, 'buildonlast')) {
            if (!is_bool($data->buildonlast)) {
                throw new api_exception('"buildonlast" must be true or false.');
            }
            $config->buildonlast = $data->buildonlast;
        }
        if (property_exists($data, 'teacherattempts')) {
            $values = [constants::ATTEMPTS_LAST, constants::ATTEMPTS_BEST, constants::ATTEMPTS_ALL];
            if (!in_array($data->teacherattempts, $values, true)) {
                throw new api_exception('"teacherattempts" must be "last", "best" or "all".');
            }
            $config->teacherattempts = $data->teacherattempts;
        }
        if (property_exists($data, 'grademethod')) {
            $values = [constants::GRADE_HIGHEST, constants::GRADE_LAST, constants::GRADE_FIRST, constants::GRADE_AVERAGE];
            if (!in_array($data->grademethod, $values, true)) {
                throw new api_exception('"grademethod" must be "highest", "last", "first" or "average".');
            }
            $config->grademethod = $data->grademethod;
        }
        if (property_exists($data, 'review')) {
            $values = [self::REVIEW_NONE, self::REVIEW_GRADE, self::REVIEW_MARKS, self::REVIEW_ANSWERS];
            if (!in_array($data->review, $values, true)) {
                throw new api_exception('"review" must be "none", "grade", "marks" or "answers".');
            }
            $config->review = $data->review;
        }
        if (property_exists($data, 'stats')) {
            $values = [self::STATS_NEVER, self::STATS_AFTERSUBMISSION, self::STATS_ALWAYS];
            if (!in_array($data->stats, $values, true)) {
                throw new api_exception('"stats" must be "never", "aftersubmission" or "always".');
            }
            $config->stats = $data->stats;
        }

        $questions = $data->questions ?? [];
        if (!is_array($questions)) {
            throw new api_exception('"questions" must be a list of questions.');
        }
        $ids = [];
        foreach ($questions as $index => $question) {
            $hasid = isset($question->id) && is_string($question->id) && $question->id !== '';
            $name = $hasid ? '"' . $question->id . '"' : '#' . ($index + 1);
            $error = self::validate_question($question, $ids);
            if ($error !== null) {
                throw new api_exception('Question ' . $name . ': ' . $error);
            }
            $ids[$question->id] = true;
            $config->questions[] = $question;
        }
        return $config;
    }

    /**
     * Validates a question
     *
     * @param mixed $question
     * @param array $ids ids of the previous questions as keys
     * @return string|null the problem, or null if the question is valid
     */
    protected static function validate_question(mixed $question, array $ids): ?string {
        if (!$question instanceof \stdClass) {
            return 'a question must be a JSON object.';
        }
        if (!isset($question->id) || !is_string($question->id) || $question->id === '') {
            return 'every question needs an "id" that is a non-empty string.';
        }
        if (isset($ids[$question->id])) {
            return 'another question has the same id.';
        }
        if (!is_string($question->type ?? null) || !array_key_exists($question->type, self::TYPE_KEYS)) {
            return '"type" must be "choice", "text", "html", "rawtext", "number" or "file".';
        }
        $allowed = array_merge(self::QUESTION_KEYS, self::TYPE_KEYS[$question->type]);
        foreach (array_keys((array)$question) as $key) {
            if (!in_array($key, $allowed, true)) {
                return 'unknown key "' . $key . '". The allowed keys for this type are: ' . implode(', ', $allowed) .
                    '. Put what the app shows in "display".';
            }
        }
        if (isset($question->optional) && !is_bool($question->optional)) {
            return '"optional" must be true or false.';
        }
        if (isset($question->stats) && !is_bool($question->stats)) {
            return '"stats" must be true or false.';
        }
        if (in_array($question->type, self::MANUAL_ONLY_TYPES, true) && !empty($question->stats)) {
            return 'a ' . $question->type . ' question is never in the answer statistics: remove "stats".';
        }
        foreach (self::OBJECT_KEYS as $key) {
            if (isset($question->$key) && !$question->$key instanceof \stdClass) {
                return '"' . $key . '" must be a JSON object.';
            }
        }

        if ($question->type === self::TYPE_CHOICE) {
            if (isset($question->multiple) && !is_bool($question->multiple)) {
                return '"multiple" must be true or false.';
            }
            $options = $question->options ?? null;
            if (!is_array($options) || !$options) {
                return 'a choice question needs "options", a list of objects, each with an "id" that is a non-empty string and ' .
                    'unique in the question.';
            }
            $optionids = [];
            foreach ($options as $option) {
                $id = $option instanceof \stdClass ? ($option->id ?? null) : null;
                if (!is_string($id) || $id === '' || isset($optionids[$id])) {
                    return 'a choice question needs "options", a list of objects, each with an "id" that is a non-empty ' .
                        'string and unique in the question.';
                }
                $optionids[$id] = true;
                foreach (array_keys((array)$option) as $key) {
                    if (!in_array($key, self::OPTION_KEYS, true)) {
                        return 'unknown key "' . $key . '" in an option. The allowed keys are: ' .
                            implode(', ', self::OPTION_KEYS) . '. Put what the app shows in "display".';
                    }
                }
                if (isset($option->display) && !$option->display instanceof \stdClass) {
                    return '"options.display" must be a JSON object.';
                }
            }
        } else if ($question->type === self::TYPE_NUMBER) {
            foreach (['min', 'max', 'step'] as $key) {
                if (isset($question->$key) && !self::is_number($question->$key)) {
                    return '"' . $key . '" must be a number.';
                }
            }
            if (isset($question->min) && isset($question->max) && $question->min > $question->max) {
                return '"min" must not be greater than "max".';
            }
            if (isset($question->step) && $question->step <= 0) {
                return '"step" must be greater than 0.';
            }
        } else if (in_array($question->type, self::TEXT_TYPES, true) && property_exists($question, 'limit')) {
            if (!is_int($question->limit) || $question->limit < 1 || $question->limit > field_types::TEXT_LIMIT_MAX) {
                return '"limit" must be a whole number from 1 to ' . field_types::TEXT_LIMIT_MAX . '.';
            }
        } else if ($question->type === self::TYPE_FILE && ($error = field_types::check_file_definition($question))) {
            return $error;
        }

        return isset($question->grading) ? self::validate_grading($question) : null;
    }

    /**
     * Validates the grading data of a question
     *
     * @param \stdClass $question question with the valid keys of its type
     * @return string|null the problem, or null if the grading data is valid
     */
    protected static function validate_grading(\stdClass $question): ?string {
        $grading = $question->grading;
        foreach (array_keys((array)$grading) as $key) {
            if (!in_array($key, self::GRADING_KEYS, true)) {
                return 'unknown key "' . $key . '" in "grading". The allowed keys are: ' .
                    implode(', ', self::GRADING_KEYS) . '.';
            }
        }
        if (isset($grading->maxgrade) && (!self::is_number($grading->maxgrade) || $grading->maxgrade < 0)) {
            return '"grading.maxgrade" must be a number that is not negative.';
        }
        if (isset($grading->manual) && !is_bool($grading->manual)) {
            return '"grading.manual" must be true or false.';
        }
        if (
            in_array($question->type, self::MANUAL_ONLY_TYPES, true)
            && (isset($grading->correct) || isset($grading->casesensitive))
        ) {
            return 'A ' . $question->type . ' question is not graded automatically: it cannot have "correct" or ' .
                '"casesensitive". Grade it by hand with "manual": true.';
        }
        if (!empty($grading->manual)) {
            if (isset($grading->correct) || isset($grading->casesensitive)) {
                return 'A question with "grading.manual" cannot have "correct" or "casesensitive".';
            }
            if (isset($grading->maxgrade) && $grading->maxgrade <= 0) {
                return '"grading.maxgrade" of a manual question must be greater than 0.';
            }
            return null;
        }
        $istext = in_array($question->type, [self::TYPE_TEXT, self::TYPE_HTML], true);
        if (isset($grading->casesensitive) && (!$istext || !is_bool($grading->casesensitive))) {
            return '"grading.casesensitive" must be true or false, and only text and html questions have it.';
        }
        if (!isset($grading->correct)) {
            if (isset($grading->maxgrade) && $grading->maxgrade > 0) {
                return '"grading.maxgrade" is above 0, but "grading.correct" is missing.';
            }
            return null;
        }

        $correct = $grading->correct;
        if ($question->type === self::TYPE_CHOICE) {
            $optionids = array_column($question->options, 'id');
            $valid = is_array($correct) && $correct && count(array_unique($correct, SORT_REGULAR)) === count($correct);
            foreach ($valid ? $correct : [] as $id) {
                $valid = $valid && is_string($id) && in_array($id, $optionids, true);
            }
            return $valid ? null : '"grading.correct" must be a list of ids of the options of this question, each once.';
        } else if ($istext) {
            $valid = is_array($correct) && $correct;
            foreach ($valid ? $correct : [] as $answer) {
                $valid = $valid && is_string($answer) && trim($answer) !== '' && !field_types::has_tag($answer);
            }
            return $valid ? null : '"grading.correct" must be a list of accepted answers, each a non-empty string without ' .
                'HTML tags.';
        }
        $valid = is_array($correct) && $correct;
        foreach ($valid ? $correct : [] as $answer) {
            $valid = $valid && (self::is_number($answer) || ($answer instanceof \stdClass && self::is_number($answer->value ?? null)
                && (!isset($answer->tolerance) || (self::is_number($answer->tolerance) && $answer->tolerance >= 0))));
        }
        return $valid ? null : '"grading.correct" must be a list of numbers, or of objects such as ' .
            '{"value": 3.14, "tolerance": 0.01}.';
    }

    /**
     * Whether a value is a number in JSON
     *
     * @param mixed $value
     * @return bool
     */
    public static function is_number(mixed $value): bool {
        return is_int($value) || is_float($value);
    }

    /**
     * The question with this id
     *
     * @param string $id
     * @return \stdClass|null
     */
    public function get_question(string $id): ?\stdClass {
        foreach ($this->questions as $question) {
            if ($question->id === $id) {
                return $question;
            }
        }
        return null;
    }

    /**
     * Whether the teacher grades a question by hand
     *
     * @param \stdClass $question
     * @return bool
     */
    public static function is_manual(\stdClass $question): bool {
        return !empty($question->grading->manual);
    }

    /**
     * Maximum mark of a question, 0 if it is not graded
     *
     * @param \stdClass $question
     * @return float
     */
    public static function get_maxmark(\stdClass $question): float {
        if (!self::is_manual($question) && !isset($question->grading->correct)) {
            return 0.0;
        }
        return (float)($question->grading->maxgrade ?? 1);
    }

    /**
     * Maximum length of the answer to a text question, in characters
     *
     * @param \stdClass $question a text question
     * @return int
     */
    public static function get_text_limit(\stdClass $question): int {
        return $question->limit ?? field_types::TEXT_LIMIT;
    }

    /**
     * Whether any question is graded
     *
     * @return bool
     */
    public function is_graded(): bool {
        foreach ($this->questions as $question) {
            if (self::get_maxmark($question) > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The questions as the app receives them in a view
     *
     * Students get them without the grading data, the feedback and the teacher-only data; teachers get them
     * without the grading data.
     *
     * @param string $view constants::VIEW_STUDENT or constants::VIEW_TEACHER
     * @param int $filelimit the limit of the site and the course for uploaded files, see field_types::get_maxbytes()
     * @return \stdClass[] with the limits of text and file questions, and the accepted extensions of file questions
     */
    public function export_questions(string $view, int $filelimit = 0): array {
        $hidden = $view === constants::VIEW_TEACHER ? ['grading'] : self::HIDDEN_KEYS;
        return array_map(function (\stdClass $question) use ($hidden, $filelimit) {
            $copy = clone $question;
            foreach ($hidden as $key) {
                unset($copy->$key);
            }
            if (in_array($question->type, self::TEXT_TYPES, true)) {
                $copy->limit = self::get_text_limit($question);
            } else if ($question->type === self::TYPE_FILE) {
                $copy->accept = field_types::get_accept($question);
                $copy->maxfiles = field_types::get_maxfiles($question);
                $copy->maxbytes = field_types::get_maxbytes($question, $filelimit);
            }
            return $copy;
        }, $this->questions);
    }
}
