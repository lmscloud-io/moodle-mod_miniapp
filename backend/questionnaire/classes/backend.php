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
Stores the answers to polls, feedback forms and quizzes in attempts and grades them. When a student finishes an
attempt, its score goes to the gradebook and the condition "Make a submission" is met. The app shows the questions as
it likes; the backend checks the answers, keeps them and calculates the score.

**Configuration**, a JSON object:

- `questions`: the list of questions. Each question is an object with these keys and no others:
  - `id`: a string, unique in the questionnaire. Answers are stored by it, so keep it when the question changes.
  - `type`: `choice`, `text` or `number`. A `choice` question has `options`, a list of objects each with a unique
    string `id` and an optional `display`, and `multiple`: true if several options can be chosen. A `text` question
    has `limit`, the maximum length of the answer in characters, from 1 to 10000; without it the limit is 255.
    Always set it, to the longest answer the question needs. The app gets the limit of every text question, the
    default included: give the input the same `maxlength`. A `number` question can have `min`, `max` and `step`.
  - `optional`: true if the question can be left unanswered. Questions are required by default.
  - `display`, an object with everything the app shows, such as `text`, `image` or `hint`. The app gets it
    unchanged; the backend never reads it. To show something from `grading` in the app, such as the points or the
    correct answer right after each question, copy it into `display`.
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
  - `stats`: false to leave the question out of the answer statistics, for example a free-text comment in a
    questionnaire with a vote.
- `maxattempts`: the number of attempts, 0 for unlimited. Default 1.
- `buildonlast`: true if a new attempt starts with the answers of the last attempt. Default false. With unlimited
  attempts and `teacherattempts` "last", students can change their answers, for example in a vote.
- `teacherattempts`: which attempts the teacher view gets: "last" (each student's last finished attempt, and the
  attempt in progress), "best" or "all". Default "last".
- `grademethod`: which attempt counts in the gradebook: "highest", "last", "first" or "average". Default "highest".
  The gradebook gets the score divided by the maximum score, times the maximum grade of the activity.
- `review`: what students get after finishing an attempt: "none", "grade" (the score), "marks" (also the marks per
  question) or "answers" (also the correct answers and the feedback). Default "marks". With "answers" and more
  than one attempt, students see the correct answers before they try again: tell the teacher.
- `stats`: when students get the answer statistics: "never", "aftersubmission" (once they have finished an
  attempt) or "always". Default "never". The teacher view always gets them.

Example:

```json
{"questions": [{"id": "q1", "type": "choice", "display": {"text": "Which is a fruit?"},
  "options": [{"id": "a", "display": {"text": "Apple"}}, {"id": "b", "display": {"text": "Carrot"}}],
  "grading": {"correct": ["a"]}, "feedback": {"correct": "Yes!"}}],
 "maxattempts": 0, "review": "answers"}
```

**An attempt** in the data is an object with `attempt` (its number), `status` ("inprogress" or "finished"),
`answers` (question id => answer), `timecreated`, `timemodified` and `timefinished` (Unix times). A finished attempt
also has, as far as the review allows: `score`, `maxscore`, `marks` (question id => `{"mark", "maxmark",
"correct"}`), `correctanswers` (question id => `grading.correct`) and `feedback` (question id => `feedback`).

**Answer statistics** count how many participants gave each answer: `{"participants", "respondents", "questions"}`.
`participants` is the number of students in the selected group, and `respondents` those of them with a finished
attempt; each counts once, with their last finished attempt. `questions` maps the id of each question, except
those with `"stats": false`, to `{"answered", "answers"}`: `answered` is the number of respondents who answered it,
and `answers` a list of `{"value", "count"}`. For `choice`, every option in its order, with its id as the `value`
and 0 if nobody picked it; with `multiple`, a respondent counts once for each option picked. For `text`, answers
that match as in grading are counted together and shown in their most frequent spelling; for `number`, each value,
rounded to the `step` of the question if it has one. Text and number answers come with the highest count first.
Use them for the results of a vote, a tag cloud or a distribution of ratings. The counts follow the group selected
above the frame; with a group mode, students who get statistics get the group selector too.

- Text answers are released word for word, with no filtering. Tell the teacher that everyone who can open the
  activity will read them, guests included if the course lets them in, and suggest `"stats": false` on free-text
  questions that are not meant to be shared.
- Answers in the statistics, and in the attempts of the teacher view, are what students typed. Show them as text
  (`textContent`), never as HTML: a script in an answer would run in the frame of everyone who sees it.
- With "always" on a graded questionnaire, students see the most common answers before they attempt it.
- In a small group, the counts can show who answered what.
- Refresh the statistics on a user action, or at most every 30 seconds.

**Student view.** `miniapp.ready()` gives `{"questions", "attempt", "attemptsused", "maxattempts", "canstart",
"preview", "stats"}`: the questions without `grading`, `feedback` and `teacheronly`, the student's last attempt or
null, and the answer statistics or null while `stats` does not release them. `preview` is true for a user who
cannot submit, such as a teacher who tries the student view or a guest: the attempts work, but nothing is stored,
and the preview does not count in the statistics. When the attempts are limited, as they are by default, the
previews of users who cannot view the submissions, such as guests, get no score, marks or correct answers: show such
a finished attempt without them.

- `miniapp.call("start")` starts an attempt, or returns the attempt in progress. Call it with a button or right
  away. It fails when no attempt is left, which `canstart` tells beforehand. `save` starts one too when none is in
  progress, so an app can skip it.
- `miniapp.call("save", {"answers": {...}, "finish": false})` saves answers into the attempt in progress. The answer
  to a `choice` question is an option id, or a list of option ids with `multiple`; to `text`, a string; to
  `number`, a number. null removes an answer, and questions left out keep their answers. Save the answers as the
  student goes, and send `"finish": true` at the end; the required questions must then be answered. `"finish":
  true` closes the attempt; the next `save` starts a new one if an attempt is left, from the last answers with
  `buildonlast`.
- Both return the state as `miniapp.ready()` gives it, without the questions and the statistics; the `save` that
  finishes the attempt adds `stats`, so the app can show the results right away. A wrong answer or an unknown
  question id fails the call with a message.
- `miniapp.call("stats")` returns the answer statistics, or null.

**Teacher view.** `miniapp.ready()` gives `{"questions", "participants", "attempts", "stats"}`: the questions
without `grading`, the number of students in the group selected above the frame, the attempts that
`teacherattempts` selects, each with `userid`, `fullname`, the score and the marks, and the answer statistics,
whatever the setting. `miniapp.call("results")` returns `{"participants", "attempts", "stats"}` again, for example
for a refresh button, and `miniapp.call("stats")` the statistics only.

**Settings to recommend**: for a quiz, the grade type "Point" and the completion "Receive a grade" or "Make a
submission"; for a poll or a feedback form, no grade and "Make a submission"; for a vote whose results the students
see, `"stats": "aftersubmission"`, and `"maxattempts": 0` with `"buildonlast": true` if they may change their vote,
with the app saving the vote with `"finish": true` on each submit; a group mode if the teacher wants results per
group.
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
    public function allows_submissions(): bool {
        return true;
    }

    #[\Override]
    public function show_group_selector(\cm_info $cm): bool {
        if (has_capability('mod/miniapp:viewsubmissions', $cm->context)) {
            return true;
        }
        try {
            $stats = $this->get_config()->stats;
        } catch (\moodle_exception $e) {
            return false;
        }
        return $stats === config::STATS_ALWAYS || ($stats === config::STATS_AFTERSUBMISSION && attempts::can_submit($cm));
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
        $state = $this->get_student_state($cm, $config);
        return $questions + $state + ['stats' => $this->get_released_stats($cm, $config, $view, $state)];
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
        } else if ($action === 'stats') {
            return $this->get_released_stats($cm, $this->get_config(), $view);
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
        $review = $this->get_student_review($cm, $config, $preview);
        return [
            'attempt' => $last ? $this->export_attempt($config, $last, $review) : null,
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
     * @return array with participants (their number in the selected group), attempts and stats
     */
    protected function get_results(\cm_info $cm, config $config): array {
        $attempts = attempts::get_for_teacher($cm, $config->teacherattempts);
        $stats = $this->get_stats($cm, $config);
        return [
            'participants' => $stats['participants'],
            'attempts' => array_map(fn($attempt) => [
                'userid' => $attempt['userid'],
                'fullname' => $attempt['fullname'],
            ] + $this->export_attempt($config, $attempt, config::REVIEW_MARKS), $attempts),
            'stats' => $stats,
        ];
    }

    /**
     * The answer statistics if the current user gets them in a view
     *
     * The teacher view always gets them. In the student view the setting decides; "aftersubmission" needs a
     * finished attempt, which every attempt after the first one implies.
     *
     * @param \cm_info $cm
     * @param config $config
     * @param string $view
     * @param array|null $state the student state from get_student_state(), if the caller has it
     * @return array|null as get_stats() returns them, null if they are not released
     */
    protected function get_released_stats(\cm_info $cm, config $config, string $view, ?array $state = null): ?array {
        if ($view === constants::VIEW_STUDENT && $config->stats !== config::STATS_ALWAYS) {
            if ($config->stats !== config::STATS_AFTERSUBMISSION) {
                return null;
            }
            $last = $state ? $state['attempt'] : $this->get_last_attempt($cm, !attempts::can_submit($cm));
            if (!$last || ($last['status'] !== constants::ATTEMPT_STATUS_FINISHED && $last['attempt'] <= 1)) {
                return null;
            }
        }
        return $this->get_stats($cm, $config);
    }

    /**
     * The answer statistics of the participants in the selected group
     *
     * Each participant counts once, with the last finished attempt; answers that the configuration no longer
     * accepts do not count. Preview attempts never count.
     *
     * @param \cm_info $cm
     * @param config $config
     * @return array with participants, respondents (participants with a finished attempt) and questions
     *     (question id => answered and answers, see stats::count())
     */
    protected function get_stats(\cm_info $cm, config $config): array {
        $answersets = [];
        foreach (attempts::get_last_finished($cm) as $attempt) {
            $answersets[] = $this->get_answers($config, $attempt);
        }
        return [
            'participants' => attempts::count_participants($cm),
            'respondents' => count($answersets),
            'questions' => stats::count($config, $answersets),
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
        $this->get_attempt_in_progress($cm, $config, !attempts::can_submit($cm));
        return $this->get_student_state($cm, $config);
    }

    /**
     * The attempt in progress of the current user, started now if there is none
     *
     * @param \cm_info $cm
     * @param config $config
     * @param bool $preview whether the attempts are a preview in the session
     * @return array the attempt, as get_last_attempt() returns it
     */
    protected function get_attempt_in_progress(\cm_info $cm, config $config, bool $preview): array {
        global $USER;
        $last = $this->get_last_attempt($cm, $preview);
        if ($last && $last['status'] === constants::ATTEMPT_STATUS_INPROGRESS) {
            return $last;
        }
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
        return $this->get_last_attempt($cm, $preview);
    }

    /**
     * Action "save": merges the answers into the attempt in progress, started now if there is none, and finishes it if asked
     *
     * @param \cm_info $cm
     * @param config $config
     * @param mixed $data with answers (question id => answer, null removes the answer) and finish
     * @return array the state, as get_student_state() returns it, and stats when the attempt is finished
     */
    protected function save(\cm_info $cm, config $config, mixed $data): array {
        $newanswers = is_array($data) ? ($data['answers'] ?? []) : null;
        $finish = is_array($data) ? ($data['finish'] ?? false) : null;
        if (!is_array($newanswers) || !is_bool($finish)) {
            throw new \moodle_exception('invaliddata', 'miniappbackend_questionnaire');
        }
        $preview = !attempts::can_submit($cm);
        $attempt = $this->get_attempt_in_progress($cm, $config, $preview);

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
        $state = $this->get_student_state($cm, $config);
        if ($finish) {
            $state['stats'] = $this->get_released_stats($cm, $config, constants::VIEW_STUDENT, $state);
        }
        return $state;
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
            $limit = config::get_text_limit($question);
            if (\core_text::strlen($value) > $limit) {
                throw new \moodle_exception(
                    'invalidanswer',
                    'miniappbackend_questionnaire',
                    '',
                    ['id' => $question->id, 'expected' => get_string('answertextlimit', 'miniappbackend_questionnaire', $limit)]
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
     * What the current user gets after finishing an attempt in the student view
     *
     * The review setting decides, except that previews of users who cannot view the submissions, such as guests, get
     * no review when the attempts are limited.
     *
     * @param \cm_info $cm
     * @param config $config
     * @param bool $preview whether the attempts of the user are previews
     * @return string one of the config::REVIEW_* constants
     */
    protected function get_student_review(\cm_info $cm, config $config, bool $preview): string {
        if ($preview && $config->maxattempts && !has_capability('mod/miniapp:viewsubmissions', $cm->context)) {
            return config::REVIEW_NONE;
        }
        return $config->review;
    }

    /**
     * An attempt as the app receives it
     *
     * Finished attempts have the score and the marks as the review level allows, and with review "answers" the correct
     * answers and the feedback.
     *
     * @param config $config
     * @param array $attempt as attempts::export() returns it
     * @param string $review one of the config::REVIEW_* constants: config::REVIEW_MARKS for the teacher view
     * @return array with attempt, status, answers, timecreated, timemodified and timefinished, and for a finished
     *     attempt score, maxscore, marks, correctanswers and feedback as the review level allows
     */
    protected function export_attempt(config $config, array $attempt, string $review): array {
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
