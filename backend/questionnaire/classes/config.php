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

use mod_miniapp\constants;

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
    public const TYPE_TEXT = 'text';

    /** @var string Question type: HTML, cleaned before it is stored */
    public const TYPE_HTML = 'html';

    /** @var string Question type: any text, stored as it is sent, never to be shown as HTML */
    public const TYPE_RAWTEXT = 'rawtext';

    /** @var string[] Question types whose answers are strings */
    public const TEXT_TYPES = [self::TYPE_TEXT, self::TYPE_HTML, self::TYPE_RAWTEXT];

    /** @var string Question type: a number */
    public const TYPE_NUMBER = 'number';

    /** @var string Question type: files that the user uploads, kept with the attempt */
    public const TYPE_FILE = 'file';

    /** @var string[] Question types that are only graded by hand and never in the answer statistics */
    public const MANUAL_ONLY_TYPES = [self::TYPE_RAWTEXT, self::TYPE_FILE];

    /** @var int Maximum number of files in the answer to a file question */
    public const MAXFILES_MAX = 20;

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

    /** @var int Maximum length of a text answer, in characters, for a text question without a limit */
    public const TEXT_LIMIT = 255;

    /** @var int Highest limit that a text question can set */
    public const TEXT_LIMIT_MAX = 10000;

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
     * @throws \moodle_exception with the message of the first problem found
     */
    public static function parse(string $json): config {
        $config = new self();
        if (trim($json) === '') {
            return $config;
        }
        $data = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \moodle_exception('invalidbackendconfig', 'mod_miniapp', '', json_last_error_msg());
        }
        if (!$data instanceof \stdClass) {
            throw new \moodle_exception('confignotobject', 'miniappbackend_questionnaire');
        }

        $allowed = ['questions', 'maxattempts', 'buildonlast', 'teacherattempts', 'grademethod', 'review', 'stats'];
        foreach (array_keys((array)$data) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new \moodle_exception(
                    'configunknownkey',
                    'miniappbackend_questionnaire',
                    '',
                    ['key' => $key, 'allowed' => implode(', ', $allowed)]
                );
            }
        }
        if (property_exists($data, 'maxattempts')) {
            if (!is_int($data->maxattempts) || $data->maxattempts < 0) {
                throw new \moodle_exception('configsetting_maxattempts', 'miniappbackend_questionnaire');
            }
            $config->maxattempts = $data->maxattempts;
        }
        if (property_exists($data, 'buildonlast')) {
            if (!is_bool($data->buildonlast)) {
                throw new \moodle_exception('configsetting_buildonlast', 'miniappbackend_questionnaire');
            }
            $config->buildonlast = $data->buildonlast;
        }
        if (property_exists($data, 'teacherattempts')) {
            $values = [constants::ATTEMPTS_LAST, constants::ATTEMPTS_BEST, constants::ATTEMPTS_ALL];
            if (!in_array($data->teacherattempts, $values, true)) {
                throw new \moodle_exception('configsetting_teacherattempts', 'miniappbackend_questionnaire');
            }
            $config->teacherattempts = $data->teacherattempts;
        }
        if (property_exists($data, 'grademethod')) {
            $values = [constants::GRADE_HIGHEST, constants::GRADE_LAST, constants::GRADE_FIRST, constants::GRADE_AVERAGE];
            if (!in_array($data->grademethod, $values, true)) {
                throw new \moodle_exception('configsetting_grademethod', 'miniappbackend_questionnaire');
            }
            $config->grademethod = $data->grademethod;
        }
        if (property_exists($data, 'review')) {
            $values = [self::REVIEW_NONE, self::REVIEW_GRADE, self::REVIEW_MARKS, self::REVIEW_ANSWERS];
            if (!in_array($data->review, $values, true)) {
                throw new \moodle_exception('configsetting_review', 'miniappbackend_questionnaire');
            }
            $config->review = $data->review;
        }
        if (property_exists($data, 'stats')) {
            $values = [self::STATS_NEVER, self::STATS_AFTERSUBMISSION, self::STATS_ALWAYS];
            if (!in_array($data->stats, $values, true)) {
                throw new \moodle_exception('configsetting_stats', 'miniappbackend_questionnaire');
            }
            $config->stats = $data->stats;
        }

        $questions = $data->questions ?? [];
        if (!is_array($questions)) {
            throw new \moodle_exception('configquestions', 'miniappbackend_questionnaire');
        }
        $ids = [];
        foreach ($questions as $index => $question) {
            $hasid = isset($question->id) && is_string($question->id) && $question->id !== '';
            $name = $hasid ? '"' . $question->id . '"' : '#' . ($index + 1);
            $error = self::validate_question($question, $ids);
            if ($error !== null) {
                throw new \moodle_exception(
                    'configquestion',
                    'miniappbackend_questionnaire',
                    '',
                    ['question' => $name, 'error' => $error]
                );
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
            return get_string('questionnotobject', 'miniappbackend_questionnaire');
        }
        if (!isset($question->id) || !is_string($question->id) || $question->id === '') {
            return get_string('questionid', 'miniappbackend_questionnaire');
        }
        if (isset($ids[$question->id])) {
            return get_string('questionduplicateid', 'miniappbackend_questionnaire');
        }
        if (!is_string($question->type ?? null) || !array_key_exists($question->type, self::TYPE_KEYS)) {
            return get_string('questiontype', 'miniappbackend_questionnaire');
        }
        $allowed = array_merge(self::QUESTION_KEYS, self::TYPE_KEYS[$question->type]);
        foreach (array_keys((array)$question) as $key) {
            if (!in_array($key, $allowed, true)) {
                $a = ['key' => $key, 'allowed' => implode(', ', $allowed)];
                return get_string('questionunknownkey', 'miniappbackend_questionnaire', $a);
            }
        }
        if (isset($question->optional) && !is_bool($question->optional)) {
            return get_string('mustbeboolean', 'miniappbackend_questionnaire', 'optional');
        }
        if (isset($question->stats) && !is_bool($question->stats)) {
            return get_string('mustbeboolean', 'miniappbackend_questionnaire', 'stats');
        }
        if (in_array($question->type, self::MANUAL_ONLY_TYPES, true) && !empty($question->stats)) {
            return get_string('questionnostats', 'miniappbackend_questionnaire', $question->type);
        }
        foreach (self::OBJECT_KEYS as $key) {
            if (isset($question->$key) && !$question->$key instanceof \stdClass) {
                return get_string('mustbeobject', 'miniappbackend_questionnaire', $key);
            }
        }

        if ($question->type === self::TYPE_CHOICE) {
            if (isset($question->multiple) && !is_bool($question->multiple)) {
                return get_string('mustbeboolean', 'miniappbackend_questionnaire', 'multiple');
            }
            $options = $question->options ?? null;
            if (!is_array($options) || !$options) {
                return get_string('questionoptions', 'miniappbackend_questionnaire');
            }
            $optionids = [];
            foreach ($options as $option) {
                $id = $option instanceof \stdClass ? ($option->id ?? null) : null;
                if (!is_string($id) || $id === '' || isset($optionids[$id])) {
                    return get_string('questionoptions', 'miniappbackend_questionnaire');
                }
                $optionids[$id] = true;
                foreach (array_keys((array)$option) as $key) {
                    if (!in_array($key, self::OPTION_KEYS, true)) {
                        $a = ['key' => $key, 'allowed' => implode(', ', self::OPTION_KEYS)];
                        return get_string('optionunknownkey', 'miniappbackend_questionnaire', $a);
                    }
                }
                if (isset($option->display) && !$option->display instanceof \stdClass) {
                    return get_string('mustbeobject', 'miniappbackend_questionnaire', 'options.display');
                }
            }
        } else if ($question->type === self::TYPE_NUMBER) {
            foreach (['min', 'max', 'step'] as $key) {
                if (isset($question->$key) && !self::is_number($question->$key)) {
                    return get_string('mustbenumber', 'miniappbackend_questionnaire', $key);
                }
            }
            if (isset($question->min) && isset($question->max) && $question->min > $question->max) {
                return get_string('questionminmax', 'miniappbackend_questionnaire');
            }
            if (isset($question->step) && $question->step <= 0) {
                return get_string('questionstep', 'miniappbackend_questionnaire');
            }
        } else if (in_array($question->type, self::TEXT_TYPES, true) && property_exists($question, 'limit')) {
            if (!is_int($question->limit) || $question->limit < 1 || $question->limit > self::TEXT_LIMIT_MAX) {
                return get_string('questionlimit', 'miniappbackend_questionnaire', self::TEXT_LIMIT_MAX);
            }
        } else if ($question->type === self::TYPE_FILE) {
            $accept = $question->accept ?? null;
            $valid = is_array($accept) && $accept;
            foreach ($valid ? $accept : [] as $type) {
                $valid = $valid && is_string($type) && trim($type) !== '';
            }
            if (!$valid) {
                return get_string('questionfileaccept', 'miniappbackend_questionnaire');
            }
            if ($unknown = (new \core_form\filetypes_util())->get_unknown_file_types($accept)) {
                return get_string('questionfileunknowntypes', 'miniappbackend_questionnaire', implode(', ', $unknown));
            }
            $maxfiles = $question->maxfiles ?? 1;
            if (!is_int($maxfiles) || $maxfiles < 1 || $maxfiles > self::MAXFILES_MAX) {
                return get_string('questionfilemaxfiles', 'miniappbackend_questionnaire', self::MAXFILES_MAX);
            }
            if (property_exists($question, 'maxbytes') && (!is_int($question->maxbytes) || $question->maxbytes < 1)) {
                return get_string('questionfilemaxbytes', 'miniappbackend_questionnaire');
            }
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
                $a = ['key' => $key, 'allowed' => implode(', ', self::GRADING_KEYS)];
                return get_string('gradingunknownkey', 'miniappbackend_questionnaire', $a);
            }
        }
        if (isset($grading->maxgrade) && (!self::is_number($grading->maxgrade) || $grading->maxgrade < 0)) {
            return get_string('gradingmaxgrade', 'miniappbackend_questionnaire');
        }
        if (isset($grading->manual) && !is_bool($grading->manual)) {
            return get_string('mustbeboolean', 'miniappbackend_questionnaire', 'grading.manual');
        }
        if (
            in_array($question->type, self::MANUAL_ONLY_TYPES, true)
            && (isset($grading->correct) || isset($grading->casesensitive))
        ) {
            return get_string('gradingmanualonly', 'miniappbackend_questionnaire', $question->type);
        }
        if (!empty($grading->manual)) {
            if (isset($grading->correct) || isset($grading->casesensitive)) {
                return get_string('gradingmanual', 'miniappbackend_questionnaire');
            }
            if (isset($grading->maxgrade) && $grading->maxgrade <= 0) {
                return get_string('gradingmanualmaxgrade', 'miniappbackend_questionnaire');
            }
            return null;
        }
        $istext = in_array($question->type, [self::TYPE_TEXT, self::TYPE_HTML], true);
        if (isset($grading->casesensitive) && (!$istext || !is_bool($grading->casesensitive))) {
            return get_string('gradingcasesensitive', 'miniappbackend_questionnaire');
        }
        if (!isset($grading->correct)) {
            if (isset($grading->maxgrade) && $grading->maxgrade > 0) {
                return get_string('gradingnocorrect', 'miniappbackend_questionnaire');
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
            return $valid ? null : get_string('gradingcorrectchoice', 'miniappbackend_questionnaire');
        } else if ($istext) {
            $valid = is_array($correct) && $correct;
            foreach ($valid ? $correct : [] as $answer) {
                $valid = $valid && is_string($answer) && trim($answer) !== '' && !self::has_tag($answer);
            }
            return $valid ? null : get_string('gradingcorrecttext', 'miniappbackend_questionnaire');
        }
        $valid = is_array($correct) && $correct;
        foreach ($valid ? $correct : [] as $answer) {
            $valid = $valid && (self::is_number($answer) || ($answer instanceof \stdClass && self::is_number($answer->value ?? null)
                && (!isset($answer->tolerance) || (self::is_number($answer->tolerance) && $answer->tolerance >= 0))));
        }
        return $valid ? null : get_string('gradingcorrectnumber', 'miniappbackend_questionnaire');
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
        return $question->limit ?? self::TEXT_LIMIT;
    }

    /**
     * The extensions that a file question accepts, for the accept attribute of a file input
     *
     * @param \stdClass $question a file question
     * @return string the extensions joined with commas, such as ".jpg,.png"; empty if any file is accepted
     */
    public static function get_accept(\stdClass $question): string {
        $util = new \core_form\filetypes_util();
        if (in_array('*', $util->normalize_file_types($question->accept), true)) {
            return '';
        }
        return implode(',', $util->expand($question->accept));
    }

    /**
     * Maximum number of files in the answer to a file question
     *
     * @param \stdClass $question a file question
     * @return int
     */
    public static function get_maxfiles(\stdClass $question): int {
        return $question->maxfiles ?? 1;
    }

    /**
     * Maximum size of a file in the answer to a file question
     *
     * @param \stdClass $question a file question
     * @param int $limit the limit of the site and the course, see get_max_upload_file_size()
     * @return int the smaller of the limit of the question, if it has one, and the given limit, in bytes
     */
    public static function get_maxbytes(\stdClass $question, int $limit): int {
        return isset($question->maxbytes) && ($limit <= 0 || $question->maxbytes < $limit) ? $question->maxbytes : $limit;
    }

    /**
     * Whether a text has an HTML tag: "<" followed by a letter, "/", "!" or "?", where the HTML parser starts an
     * element, an end tag, a comment or a declaration
     *
     * @param string $text
     * @return bool
     */
    public static function has_tag(string $text): bool {
        return (bool)preg_match('~<[a-z/!?]~i', $text);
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
     * @param int $filelimit the limit of the site and the course for uploaded files, see get_maxbytes()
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
                $copy->accept = self::get_accept($question);
                $copy->maxfiles = self::get_maxfiles($question);
                $copy->maxbytes = self::get_maxbytes($question, $filelimit);
            }
            return $copy;
        }, $this->questions);
    }
}
