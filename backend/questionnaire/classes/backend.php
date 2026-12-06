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

use mod_miniapp\attempts;
use mod_miniapp\constants;

/**
 * Questionnaire backend: polls, feedback forms and quizzes
 *
 * Students answer the questions of the configuration in attempts; the app sends partial answers and finishes the
 * attempt. Teachers get the attempts of their groups. Users who cannot submit get a preview, kept in the session.
 *
 * @package    miniappbackend_questionnaire
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backend extends \mod_miniapp\backend {
    #[\Override]
    public static function get_instructions(): string {
        return <<<'MD'
Stores the answers to polls, feedback forms and quizzes in attempts, grades the answers and completes the activity
when a student finishes an attempt. The app shows the questions as it likes; the backend checks the answers, keeps
them and calculates the score.

**Configuration**, a JSON object:

- `questions`: the list of questions. Each question is an object with:
  - `id`: a string, unique in the questionnaire. Answers are stored by it, so keep it when the question changes.
  - `type`: `choice`, `text` or `number`. A `choice` question has `options`, a list of objects each with a unique
    string `id`, and `multiple`: true if several options can be chosen. A `number` question can have `min`, `max`
    and `step`.
  - `optional`: true if the question can be left unanswered. Questions are required by default.
  - `grading`, an object that is never sent to the app: `correct`, the correct answers, and `maxgrade`, the weight
    of the question (1 by default). A question without `correct` is not graded. For `choice`, `correct` is a list of
    option ids: with one answer any of them is correct, with `multiple` the selection must be exactly this set. For
    `text`, it is a list of accepted answers, compared after trimming and collapsing spaces, ignoring the case
    unless `casesensitive` is true. For `number`, it is a list of numbers or of objects such as
    `{"value": 3.14, "tolerance": 0.01}`. An answer gets all the marks of its question or none.
  - `feedback`, an object with any feedback for the app to show after the attempt, for example
    `{"correct": "...", "incorrect": "...", "options": {"c": "..."}}`. Students get it after finishing, only with
    the review "answers"; the teacher view always gets it.
  - `teacheronly`, an object that only the teacher view gets, such as notes.
  - Any other key, such as `text`, `image` or `hint`, is a display field: the app gets it unchanged. Also in an
    option, only `id` is reserved. `grading`, `feedback` and `teacheronly` must be objects, so give a display field
    another name. To show something from `grading` in the app, such as the points or the correct answer right
    after each question, copy it into a display field.
- `maxattempts`: the number of attempts, 0 for unlimited. Default 1.
- `buildonlast`: true if a new attempt starts with the answers of the last attempt. Default false. With unlimited
  attempts and `teacherattempts` "last", students can change their answers, for example in a vote.
- `teacherattempts`: which attempts the teacher view gets: "last" (each student's last finished attempt, and the
  attempt in progress), "best" or "all". Default "last".
- `grademethod`: which attempt counts in the gradebook: "highest", "last", "first" or "average". Default "highest".
  The gradebook gets the score divided by the maximum score, times the maximum grade of the activity.
- `review`: what students get after finishing an attempt: "none", "grade" (the score), "marks" (also the marks per
  question) or "answers" (also the correct answers and the feedback). Default "marks".

Example:

```json
{"questions": [{"id": "q1", "type": "choice", "text": "Which is a fruit?",
  "options": [{"id": "a", "text": "Apple"}, {"id": "b", "text": "Carrot"}],
  "grading": {"correct": ["a"]}, "feedback": {"correct": "Yes!"}}],
 "maxattempts": 0, "review": "answers"}
```

**An attempt** in the data is an object with `attempt` (its number), `status` ("inprogress" or "finished"),
`answers` (question id => answer), `timecreated`, `timemodified` and `timefinished` (Unix times). A finished attempt
also has, as far as the review allows: `score`, `maxscore`, `marks` (question id => `{"mark", "maxmark",
"correct"}`), `correctanswers` (question id => `grading.correct`) and `feedback` (question id => `feedback`).

**Student view.** `miniapp.ready()` gives `{"questions", "attempt", "attemptsused", "maxattempts", "canstart",
"preview"}`: the questions without `grading`, `feedback` and `teacheronly`, and the student's last attempt or null.
`preview` is true for a teacher who tries the student view: the attempts work, but nothing is stored.

- `miniapp.call("start")` starts an attempt, or returns the attempt in progress. Call it with a button or right
  away. It fails when no attempt is left, which `canstart` tells beforehand.
- `miniapp.call("save", {"answers": {...}, "finish": false})` saves answers into the attempt in progress. The answer
  to a `choice` question is an option id, or a list of option ids with `multiple`; to `text`, a string; to
  `number`, a number. null removes an answer, and questions left out keep their answers. Save the answers as the
  student goes, and send `"finish": true` at the end; the required questions must then be answered.
- Both return the state as `miniapp.ready()` gives it, without the questions. A wrong answer or an unknown question
  id fails the call with a message.

**Teacher view.** `miniapp.ready()` gives `{"questions", "participants", "attempts"}`: the questions without
`grading`, the number of students in the group selected above the frame, and the attempts that `teacherattempts`
selects, each with `userid`, `fullname`, the score and the marks. `miniapp.call("results")` returns
`{"participants", "attempts"}` again, for example for a refresh button. Count and chart the answers in the app.

**Settings to recommend**: for a quiz, the grade type "Point" and the completion "Receive a grade" or "Make a
submission"; for a poll or a feedback form, no grade and "Make a submission"; a group mode if the teacher wants
results per group.
MD;
    }

    #[\Override]
    public function validate_config(string $config): ?string {
        try {
            config::parse($config);
        } catch (\moodle_exception $e) {
            return $e->getMessage();
        }
        return null;
    }

    /**
     * The configuration of the activity
     *
     * @return config
     * @throws \moodle_exception if the configuration is not valid
     */
    protected function get_config(): config {
        return config::parse((string)($this->miniapp->backendconfig ?? ''));
    }

    #[\Override]
    public function get_grade_method(): string {
        try {
            return $this->get_config()->grademethod;
        } catch (\moodle_exception $e) {
            return parent::get_grade_method();
        }
    }

    #[\Override]
    public function get_init_data(\cm_info $cm, string $view): mixed {
        try {
            $config = $this->get_config();
        } catch (\moodle_exception $e) {
            return ['error' => $e->getMessage()];
        }
        $questions = ['questions' => $config->export_questions($view)];
        if ($view === constants::VIEW_TEACHER) {
            return $questions + $this->get_results($cm, $config);
        }
        return $questions + $this->get_student_state($cm, $config);
    }

    #[\Override]
    public function handle_call(\cm_info $cm, string $view, string $action, mixed $data): mixed {
        $student = $view === constants::VIEW_STUDENT;
        if ($student && $action === 'start') {
            return $this->start($cm, $this->get_config());
        } else if ($student && $action === 'save') {
            return $this->save($cm, $this->get_config(), $data);
        } else if (!$student && $action === 'results') {
            return $this->get_results($cm, $this->get_config());
        }
        return parent::handle_call($cm, $view, $action, $data);
    }

    #[\Override]
    public function regrade(): void {
        global $DB;
        try {
            $config = $this->get_config();
        } catch (\moodle_exception $e) {
            return;
        }
        $params = ['miniappid' => $this->miniapp->id, 'status' => constants::ATTEMPT_STATUS_FINISHED];
        $records = $DB->get_recordset('miniapp_attempt', $params, '', 'id, data, rawgrade');
        foreach ($records as $record) {
            $answers = $this->get_answers($config, ['data' => attempts::decode($record->data)]);
            $rawgrade = grader::get_rawgrade(grader::get_marks($config, $answers));
            $old = $record->rawgrade === null ? null : round((float)$record->rawgrade, 5);
            if ($old !== ($rawgrade === null ? null : round($rawgrade, 5))) {
                $DB->set_field('miniapp_attempt', 'rawgrade', $rawgrade, ['id' => $record->id]);
            }
        }
        $records->close();
    }

    /**
     * The state of the current user in the student view
     *
     * @param \cm_info $cm
     * @param config $config
     * @return array with attempt (the last one), attemptsused, maxattempts, canstart and preview
     */
    protected function get_student_state(\cm_info $cm, config $config): array {
        $preview = !attempts::can_submit($cm);
        $last = $this->get_last_attempt($cm, $preview);
        $used = $last ? $last['attempt'] : 0;
        $inprogress = $last && $last['status'] === constants::ATTEMPT_STATUS_INPROGRESS;
        return [
            'attempt' => $last ? $this->export_attempt($config, $last, constants::VIEW_STUDENT) : null,
            'attemptsused' => $used,
            'maxattempts' => $config->maxattempts,
            'canstart' => $inprogress || $preview || !$config->maxattempts || $used < $config->maxattempts,
            'preview' => $preview,
        ];
    }

    /**
     * The attempts for the teacher view
     *
     * @param \cm_info $cm
     * @param config $config
     * @return array with participants (their number in the selected group) and attempts
     */
    protected function get_results(\cm_info $cm, config $config): array {
        $attempts = attempts::get_for_teacher($cm, $config->teacherattempts);
        return [
            'participants' => attempts::count_participants($cm),
            'attempts' => array_map(fn($attempt) => [
                'userid' => $attempt['userid'],
                'fullname' => $attempt['fullname'],
            ] + $this->export_attempt($config, $attempt, constants::VIEW_TEACHER), $attempts),
        ];
    }

    /**
     * Action "start": starts a new attempt, or keeps the attempt in progress
     *
     * @param \cm_info $cm
     * @param config $config
     * @return array the state, as get_student_state() returns it
     */
    protected function start(\cm_info $cm, config $config): array {
        global $USER;
        $preview = !attempts::can_submit($cm);
        $last = $this->get_last_attempt($cm, $preview);
        if (!$last || $last['status'] !== constants::ATTEMPT_STATUS_INPROGRESS) {
            $used = $last ? $last['attempt'] : 0;
            if (!$preview && $config->maxattempts && $used >= $config->maxattempts) {
                throw new \moodle_exception('noattemptsleft', 'miniappbackend_questionnaire');
            }
            $answers = $config->buildonlast && $last ? $this->get_answers($config, $last) : [];
            if ($preview) {
                $now = time();
                $this->set_preview($cm, ['attempt' => $used + 1, 'status' => constants::ATTEMPT_STATUS_INPROGRESS,
                    'data' => ['answers' => $answers], 'rawgrade' => null, 'timecreated' => $now, 'timemodified' => $now,
                    'timefinished' => 0]);
            } else {
                attempts::start($cm, $USER->id, ['answers' => (object)$answers]);
            }
        }
        return $this->get_student_state($cm, $config);
    }

    /**
     * Action "save": merges the answers into the attempt in progress, and finishes it if asked
     *
     * @param \cm_info $cm
     * @param config $config
     * @param mixed $data with answers (question id => answer, null removes the answer) and finish
     * @return array the state, as get_student_state() returns it
     */
    protected function save(\cm_info $cm, config $config, mixed $data): array {
        $newanswers = is_array($data) ? ($data['answers'] ?? []) : null;
        $finish = is_array($data) ? ($data['finish'] ?? false) : null;
        if (!is_array($newanswers) || !is_bool($finish)) {
            throw new \moodle_exception('invaliddata', 'miniappbackend_questionnaire');
        }
        $preview = !attempts::can_submit($cm);
        $attempt = $this->get_last_attempt($cm, $preview);
        if (!$attempt || $attempt['status'] !== constants::ATTEMPT_STATUS_INPROGRESS) {
            throw new \moodle_exception('noattemptinprogress', 'miniappbackend_questionnaire');
        }

        $answers = $this->get_answers($config, $attempt);
        foreach ($newanswers as $id => $value) {
            $question = $config->get_question((string)$id);
            if (!$question) {
                throw new \moodle_exception('unknownquestion', 'miniappbackend_questionnaire', '', (string)$id);
            }
            $value = $this->clean_answer($question, $value);
            if ($value === null) {
                unset($answers[$question->id]);
            } else {
                $answers[$question->id] = $value;
            }
        }

        $rawgrade = null;
        if ($finish) {
            $missing = [];
            foreach ($config->questions as $question) {
                if (empty($question->optional) && !array_key_exists($question->id, $answers)) {
                    $missing[] = $question->id;
                }
            }
            if ($missing) {
                throw new \moodle_exception('answersmissing', 'miniappbackend_questionnaire', '', implode(', ', $missing));
            }
            $rawgrade = grader::get_rawgrade(grader::get_marks($config, $answers));
        }

        if ($preview) {
            $now = time();
            $attempt['data'] = ['answers' => $answers];
            $attempt['timemodified'] = $now;
            if ($finish) {
                $attempt['status'] = constants::ATTEMPT_STATUS_FINISHED;
                $attempt['rawgrade'] = $rawgrade;
                $attempt['timefinished'] = $now;
            }
            $this->set_preview($cm, $attempt);
        } else if ($finish) {
            attempts::finish($cm, $attempt['record'], ['answers' => (object)$answers], $rawgrade);
        } else {
            attempts::save($attempt['record'], ['answers' => (object)$answers]);
        }
        return $this->get_student_state($cm, $config);
    }

    /**
     * The last attempt of the current user
     *
     * @param \cm_info $cm
     * @param bool $preview whether the attempts of the user are previews, kept in the session
     * @return array|null as attempts::export() returns it, with record for a stored attempt
     */
    protected function get_last_attempt(\cm_info $cm, bool $preview): ?array {
        global $SESSION, $USER;
        if ($preview) {
            return $SESSION->miniappbackend_questionnaire_preview[$cm->id] ?? null;
        }
        $record = attempts::get_last($cm, $USER->id);
        return $record ? ['record' => $record] + attempts::export($record) : null;
    }

    /**
     * Keeps the preview attempt in the session
     *
     * @param \cm_info $cm
     * @param array $attempt as attempts::export() returns it
     */
    protected function set_preview(\cm_info $cm, array $attempt): void {
        global $SESSION;
        $SESSION->miniappbackend_questionnaire_preview[$cm->id] = $attempt;
    }

    /**
     * The answers of an attempt that are valid for the current questions
     *
     * @param config $config
     * @param array $attempt with data as attempts::export() returns it
     * @return array question id => answer, in the order of the questions
     */
    protected function get_answers(config $config, array $attempt): array {
        $stored = $attempt['data']['answers'] ?? [];
        $answers = [];
        foreach ($config->questions as $question) {
            if (!is_array($stored) || !array_key_exists($question->id, $stored)) {
                continue;
            }
            try {
                $value = $this->clean_answer($question, $stored[$question->id]);
            } catch (\moodle_exception $e) {
                // The question changed after the answer was given.
                continue;
            }
            if ($value !== null) {
                $answers[$question->id] = $value;
            }
        }
        return $answers;
    }

    /**
     * Validates an answer
     *
     * @param \stdClass $question
     * @param mixed $value answer from the app
     * @return mixed the answer, or null if it is empty
     * @throws \moodle_exception if the answer is not valid for the question
     */
    protected function clean_answer(\stdClass $question, mixed $value): mixed {
        if ($value === null) {
            return null;
        }
        if ($question->type === config::TYPE_CHOICE) {
            $optionids = array_column($question->options, 'id');
            if (empty($question->multiple)) {
                if (!is_string($value) || !in_array($value, $optionids, true)) {
                    throw new \moodle_exception(
                        'invalidanswer',
                        'miniappbackend_questionnaire',
                        '',
                        ['id' => $question->id, 'expected' => get_string('answerchoice', 'miniappbackend_questionnaire')]
                    );
                }
                return $value;
            }
            $valid = is_array($value) && array_is_list($value);
            foreach ($valid ? $value : [] as $id) {
                $valid = $valid && is_string($id) && in_array($id, $optionids, true);
            }
            if (!$valid) {
                throw new \moodle_exception(
                    'invalidanswer',
                    'miniappbackend_questionnaire',
                    '',
                    ['id' => $question->id, 'expected' => get_string('answermultiple', 'miniappbackend_questionnaire')]
                );
            }
            return $value ? array_values(array_unique($value)) : null;
        } else if ($question->type === config::TYPE_TEXT) {
            if (!is_string($value)) {
                throw new \moodle_exception(
                    'invalidanswer',
                    'miniappbackend_questionnaire',
                    '',
                    ['id' => $question->id, 'expected' => get_string('answertext', 'miniappbackend_questionnaire')]
                );
            }
            return trim($value) === '' ? null : $value;
        }
        if (!config::is_number($value)) {
            throw new \moodle_exception(
                'invalidanswer',
                'miniappbackend_questionnaire',
                '',
                ['id' => $question->id, 'expected' => get_string('answernumber', 'miniappbackend_questionnaire')]
            );
        }
        if (isset($question->min) && $value < $question->min) {
            throw new \moodle_exception(
                'invalidanswer',
                'miniappbackend_questionnaire',
                '',
                ['id' => $question->id, 'expected' => get_string('answernumbermin', 'miniappbackend_questionnaire', $question->min)]
            );
        }
        if (isset($question->max) && $value > $question->max) {
            throw new \moodle_exception(
                'invalidanswer',
                'miniappbackend_questionnaire',
                '',
                ['id' => $question->id, 'expected' => get_string('answernumbermax', 'miniappbackend_questionnaire', $question->max)]
            );
        }
        if (isset($question->step)) {
            $steps = ($value - ($question->min ?? 0)) / $question->step;
            if (abs($steps - round($steps)) > 1e-9) {
                $expected = get_string('answernumberstep', 'miniappbackend_questionnaire', $question->step);
                throw new \moodle_exception(
                    'invalidanswer',
                    'miniappbackend_questionnaire',
                    '',
                    ['id' => $question->id, 'expected' => $expected]
                );
            }
        }
        return $value;
    }

    /**
     * An attempt as the app receives it
     *
     * Finished attempts have the score and the marks, for students as far as the review setting allows; students
     * get the correct answers and the feedback with review "answers".
     *
     * @param config $config
     * @param array $attempt as attempts::export() returns it
     * @param string $view constants::VIEW_STUDENT or constants::VIEW_TEACHER
     * @return array with attempt, status, answers, timecreated, timemodified and timefinished, and for a finished
     *     attempt score, maxscore, marks, correctanswers and feedback as the view and the review setting allow
     */
    protected function export_attempt(config $config, array $attempt, string $view): array {
        $answers = $this->get_answers($config, $attempt);
        $result = [
            'attempt' => $attempt['attempt'],
            'status' => $attempt['status'],
            'answers' => (object)$answers,
            'timecreated' => $attempt['timecreated'],
            'timemodified' => $attempt['timemodified'],
            'timefinished' => $attempt['timefinished'],
        ];
        if ($attempt['status'] !== constants::ATTEMPT_STATUS_FINISHED) {
            return $result;
        }

        $review = $view === constants::VIEW_TEACHER ? config::REVIEW_MARKS : $config->review;
        if ($config->is_graded() && $review !== config::REVIEW_NONE) {
            $marks = grader::get_marks($config, $answers);
            $result['score'] = array_sum(array_column($marks, 'mark'));
            $result['maxscore'] = array_sum(array_column($marks, 'maxmark'));
            if ($review !== config::REVIEW_GRADE) {
                $result['marks'] = (object)$marks;
            }
        }
        if ($review === config::REVIEW_ANSWERS) {
            $correct = $feedback = [];
            foreach ($config->questions as $question) {
                if (config::get_maxmark($question) > 0) {
                    $correct[$question->id] = $question->grading->correct;
                }
                if (isset($question->feedback)) {
                    $feedback[$question->id] = $question->feedback;
                }
            }
            $result['correctanswers'] = (object)$correct;
            $result['feedback'] = (object)$feedback;
        }
        return $result;
    }
}
