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

use mod_miniapp\app_files;
use mod_miniapp\grades;
use mod_miniapp\submissions;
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
  - `type`: `choice`, `text`, `html`, `rawtext`, `number` or `file`. A `choice` question has `options`, a list of objects
    each with a unique string `id` and an optional `display`, and `multiple`: true if several options can be chosen.
    A `number` question can have `min`, `max` and `step`. There are three types of text answers:
    - `text` is plain text. An answer with an HTML tag is rejected: a `<` followed by a letter, `/`, `!` or `?`.
      Use it for words, sentences and short explanations.
    - `html` is formatted text, like a forum post. The backend cleans it as Moodle cleans the text that users write,
      before storing it, so the app can show it as HTML.
    - `rawtext` is stored exactly as the app sends it, and must never be shown as HTML. It is not recommended: use it
      only for data that the app produces, such as code or a saved state. It has no automatic grading and is never
      in the statistics.

    All three have `limit`, the maximum length of the answer in characters, from 1 to 10000; without it the limit is
    255. Always set it, to the longest answer the question needs. The app gets the limit of every text question, the
    default included: give the input the same `maxlength`. For `html`, the limit counts the HTML that the app sends.

    A `file` question gets files that the student uploads or records in the app, such as a photo of handwritten work,
    a document or a recording. `accept` is required: a list of Moodle file types, such as `["web_image"]` for photos,
    `["web_audio"]` for audio recordings, `["web_video"]` for video, `["document"]`, or `["*"]` for any file.
    `maxfiles` is the number of files, from 1 to 20, 1 by default; `maxbytes` the size of each file in bytes, the
    course limit by default. The app gets `accept` as the extensions for the `accept` attribute of the file input (""
    for any file), `maxfiles`, and `maxbytes` within the course limit. A file question is graded by hand only and is
    never in the statistics.
  - `optional`: true if the question can be left unanswered. Questions are required by default.
  - `display`, an object with everything the app shows, such as `text`, `image` or `hint`. The app gets it
    unchanged; the backend never reads it. To show something from `grading` in the app, such as the points or the
    correct answer right after each question, copy it into `display`.
  - `grading`, an object that is never sent to the app: `correct`, the correct answers, and `maxgrade`, the weight
    of the question (1 by default). A question without `correct` is not graded. For `choice`, `correct` is a list of
    option ids: with one answer any of them is correct, with `multiple` the selection must be exactly this set. For
    `text` and `html`, it is a list of accepted answers without HTML tags, compared after trimming and collapsing
    spaces, ignoring the case unless `casesensitive` is true; an `html` answer is compared by its text, without the
    tags. For `number`, it is a list of numbers or of objects such as
    `{"value": 3.14, "tolerance": 0.01}`. An answer gets all the marks of its question or none. With
    `"manual": true` instead of `correct`, the teacher grades the question by hand, with a mark from 0 to `maxgrade`
    (1 by default, above 0). Any type can be manual, such as an explanation in a text answer, a drawing that the app
    saves as `rawtext`, or a photo of the work in a `file` answer.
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
- `review`: what students get after finishing an attempt: "none", "grade" (the score and the teacher's comment),
  "marks" (also the marks per question and their comments) or "answers" (also the correct answers and the
  feedback). Default "marks". With "answers" and more than one attempt, students see the correct answers before
  they try again: tell the teacher.
- `stats`: when students get the answer statistics: "never", "aftersubmission" (once they have finished an
  attempt) or "always". Default "never". The teacher view always gets them.

Example:

```json
{"questions": [{"id": "q1", "type": "choice", "display": {"text": "Which is a fruit?"},
  "options": [{"id": "a", "display": {"text": "Apple"}}, {"id": "b", "display": {"text": "Carrot"}}],
  "grading": {"correct": ["a"]}, "feedback": {"correct": "Yes!"}}],
 "maxattempts": 0, "review": "answers"}
```

**Teacher grading.** An attempt in which a manual question has no mark "needs grading": it has no score and no grade
in the gradebook until the teacher marks every manual question, and the student gets a notification then. Teachers
can also change the mark of any graded question, and leave a comment on the attempt and on each graded question.

- A pseudo-question is an optional manual question that the app does not show, with `"stats": false`, for a mark on
  the whole work, such as effort. A rubric is one pseudo-question per criterion: the teacher view shows the levels of
  each criterion and sends the mark of the chosen level.
- Adding a manual question to an activity with finished attempts makes them all need grading and takes their grades
  out of the gradebook until the teacher marks them. Students cannot change these attempts, and start another one
  if one is left. Tell the teacher before.
- With manual questions, the teacher view must list the attempts that need grading and send `grade`: the page has
  no other way to grade them, and they would wait forever.
- Graders need the capability "Grade attempts in Mini app", which teachers have.

**An attempt** in the data is an object with `attempt` (its number), `status` ("inprogress" or "finished"),
`answers` (question id => answer), `timecreated`, `timemodified` and `timefinished` (Unix times). A finished attempt
also has `needsgrading` and, as far as the review allows: `comment` (the teacher's comment, or null), `score` (null
while the attempt needs grading), `maxscore`, `marks` (question id => `{"mark", "maxmark", "correct", "manual",
"teacher", "comment"}`), `correctanswers` (question id => `grading.correct`, automatic questions only) and `feedback`
(question id => `feedback`). In `marks`, `mark` and `correct` are null while a manual question has no mark, `correct`
is true for full marks (pick `feedback.correct` or `feedback.incorrect` by it), `teacher` is true when the teacher
set the mark, and `comment` is the teacher's comment on the question, or null.

**Answer statistics** count how many participants gave each answer: `{"participants", "respondents", "questions"}`.
`participants` is the number of students in the selected group, and `respondents` those of them with a finished
attempt; each counts once, with their last finished attempt. `questions` maps the id of each question, except
those with `"stats": false`, to `{"answered", "answers"}`: `answered` is the number of respondents who answered it,
and `answers` a list of `{"value", "count"}`. For `choice`, every option in its order, with its id as the `value`
and 0 if nobody picked it; with `multiple`, a respondent counts once for each option picked. For `text` and `html`,
answers that match as in grading are counted together and shown in their most frequent spelling, as plain text; for
`number`, each value, rounded to the `step` of the question if it has one. `rawtext` and `file` questions are left
out. Text and
number answers come with the highest count first. Use them for the results of a vote, a tag cloud or a distribution
of ratings. The counts follow the group selected above the frame; with a group mode, students who get statistics
get the group selector too.

- Text answers are released word for word, with no filtering. Tell the teacher that everyone who can open the
  activity will read them, guests included if the course lets them in, and suggest `"stats": false` on free-text
  questions that are not meant to be shared.
- Answers in the statistics, and in the attempts of the teacher view, are what students typed. Show the answers to
  `text` and `rawtext` questions, and every value in the statistics, as text (`textContent`, or the `value` of a
  form field), never as HTML, and never inside attributes or code: a script in an answer would run in the frame of
  everyone who sees it. Only the answers to `html` questions are cleaned: show them with `innerHTML`.
- With "always" on a graded questionnaire, students see the most common answers before they attempt it.
- In a small group, the counts can show who answered what.
- Refresh the statistics on a user action, or at most every 30 seconds.

**Student view.** `miniapp.ready()` gives `{"questions", "attempt", "attemptsused", "maxattempts", "canstart",
"preview", "stats", "overallgrade"}`: the questions without `grading`, `feedback` and `teacheronly`, the student's last
attempt or null, the answer statistics or null while `stats` does not release them, and the grade that a teacher gave
with `setgrades`, `{"grade", "maxgrade", "comment"}`, or null. That grade replaces the grade of the attempts: show it
with its comment above the attempt. It is null with the review "none". `preview` is true for a user who cannot submit,
such as a teacher who tries the student view or a guest: the attempts work, but nothing is stored, and the preview
does not count in the statistics. When the attempts are limited, as they are by default, the previews of users who
cannot view the submissions, such as guests, get no score, marks or correct answers: show such a finished attempt
without them.

- `miniapp.call("start")` starts an attempt, or returns the attempt in progress. Call it with a button or right
  away. It fails when no attempt is left, which `canstart` tells beforehand. `save` starts one too when none is in
  progress, so an app can skip it.
- While the last attempt needs grading, it has no score, marks or comments: show "Waiting for grading". Until a
  teacher starts grading it, it is `editable`, unless it waits because the teacher added a manual question: offer
  "Edit your answers", which calls `start`. That reopens the same attempt, with its answers, without using an
  attempt; finished again, it waits for grading again. `save` reopens it too. Once a teacher has started,
  `editable` and `canstart` are false.
- `miniapp.call("save", {"answers": {...}, "finish": false})` saves answers into the attempt in progress. The answer
  to a `choice` question is an option id, or a list of option ids with `multiple`; to `text`, `html` or `rawtext`, a
  string; to `number`, a number; to `file`, a list of files, see below. null removes an answer, and questions left out
  keep their answers. Save the answers as the student goes, and send `"finish": true` at the end; the required
  questions must then be answered. `"finish": true` closes the attempt; the next `save` reopens it while it is
  `editable`, or else starts a new one if an attempt is left, from the last answers with `buildonlast`.
- For an `html` question, give the student a simple editor: a `contenteditable` element with buttons for bold,
  italic, lists and links, whose `innerHTML` is the answer. Show the answer that `save` returns: it is cleaned.
- For a `file` question, upload each file with `miniapp.upload(file, {filename, onprogress})`, which returns
  `{"draftid", "filename", "filesize", "mimetype", "url"}`, and save the list of files that the answer has: the
  uploads as `upload()` returned them, and the files that it keeps as the attempt gave them, each as
  `{"filename", "filesize", "mimetype", "url"}` (with `draftid` in a preview). A file left out of the list is
  deleted; an empty list removes the answer. A type that `accept` does not list, a file larger than `maxbytes` or
  more files than `maxfiles` fail the save with a message. Uploads fail with a message for guests and for files
  that are too large: show it. Show the progress of large uploads with `onprogress(loaded, total)`.
- Show an image with `<img>`, audio with `<audio controls>` and video with `<video controls>`, with the `url` as
  `src`, and any other file as a link to its `url`, which downloads it. Show filenames as text.
- Resize a photo before uploading it: draw it on a canvas with its longest side at most 1600 px, cropped if the
  student wants, and upload the result of `canvas.toBlob(callback, "image/jpeg", 0.85)` with a name ending in `.jpg`.
- To record, call `miniapp.record({video, maxseconds, maxbytes: question.maxbytes, onprogress})` from a button: the
  page opens a dialog in which the student records, plays the recording back, and records again or keeps it. It
  returns the upload as `upload()` does, or null when the student closes the dialog without a recording. The
  dialog asks the browser for the microphone and the camera, and explains what to do when the student blocked them.
  The frame cannot use them itself. Audio is recorded as `.m4a` or `.ogg`, video as `.webm` or `.mp4`.
- Both return the state as `miniapp.ready()` gives it, without the questions and the statistics; the `save` that
  finishes the attempt adds `stats`, so the app can show the results right away. A wrong answer or an unknown
  question id fails the call with a message.
- `miniapp.call("stats")` returns the answer statistics, or null.

**Teacher view.** `miniapp.ready()` gives `{"questions", "participants", "students", "attempts", "stats", "cangrade",
"maxgrade"}`: the questions without `grading`, the number of students in the group selected above the frame, these
students, the attempts that `teacherattempts` selects and every attempt that needs grading, the answer statistics,
whatever the setting, whether the user can grade, and the maximum grade of the activity in points (0 when it is not
graded in points). Each student, with or without attempts, has `userid`, `fullname`, `attemptsgrade` (the grade in
points from the scores of the attempts, or null) and the grade that a teacher gave with `setgrades`: `grade`,
`comment`, `grader` and `timegraded`, null without one. A teacher's `grade` replaces `attemptsgrade` in the
gradebook: show both, and which one counts. Each attempt has `userid`, `fullname` and the full review (score, marks,
correct answers and feedback), and a finished one `needsgrading`, `comment`, `grader` (the full name of the last
teacher who graded it, or null) and `timegraded`. File answers come as in the student view: show them the same way.
An attempt that needs grading and has a `grader` is being graded: the student can no longer change it.
`miniapp.call("results")` returns `{"participants", "students", "attempts", "stats", "cangrade", "maxgrade"}` again,
for example for a refresh button, but not the questions: merge it into the data that `ready()` gave, with
`Object.assign()`, rather than replacing that data. `miniapp.call("stats")` returns the statistics only.

- `miniapp.call("grade", {"userid": 7, "attempt": 2, "timemodified": 1765432100, "marks": {"q3": {"mark": 4,
  "comment": "Clear"}, "q5": {"mark": null}}, "comment": "Well done"})` grades a finished attempt, with `userid`,
  `attempt` and `timemodified` as the attempt came. Questions left out keep their marks and comments, and so does
  the attempt without `comment`; a key left out of a question keeps its value, and null removes it (an automatic
  question then gets its automatic mark again, a manual one needs grading again). A mark is a number from 0 to
  `maxmark`; a comment is plain text of at most 5000 characters. It returns the attempt as `attempts` has it:
  replace it in the list. When the student changed the attempt since, the call fails with a message: show it, and
  load the new answers with `results`. Offer grading only with `cangrade`.
- `miniapp.call("setgrades", {"grades": [{"userid": 7, "grade": 8.5, "comment": "Well done"}]})` gives students a
  grade in points from 0 to `maxgrade`, with or without attempts, for example for work done on paper. It replaces the
  grade of their attempts in the gradebook, with the comment as the feedback, and the student gets a notification;
  their attempts that need grading no longer count as waiting. Without `comment`, a grade keeps its comment;
  `"grade": null` clears the grade and its comment, and the attempts count again. Students left out keep their
  grades. It returns `{"students"}`: replace the list. Offer it with `cangrade` and a `maxgrade` above 0.
- Show the comments, like the answers, with `textContent`.

**Settings to recommend**: for a quiz, the grade type "Point" and the completion "Receive a grade" or "Make a
submission"; for work graded by hand, manual questions and the review "marks", so that students see the
comments; for a poll or a feedback form, no grade and "Make a submission"; for a vote whose results the students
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
        return $stats === config::STATS_ALWAYS || ($stats === config::STATS_AFTERSUBMISSION && submissions::can_submit($cm));
    }

    #[\Override]
    public function get_upload_limit(\cm_info $cm, string $view): int {
        if ($view !== constants::VIEW_STUDENT) {
            return 0;
        }
        try {
            $config = $this->get_config();
        } catch (\moodle_exception $e) {
            return 0;
        }
        $limit = 0;
        foreach ($config->questions as $question) {
            if ($question->type === config::TYPE_FILE) {
                $limit = max($limit, config::get_maxbytes($question, self::get_file_limit($cm)));
            }
        }
        return $limit;
    }

    /**
     * The limit of the site and the course for the files that users upload
     *
     * @param \cm_info $cm
     * @return int in bytes
     */
    protected static function get_file_limit(\cm_info $cm): int {
        global $CFG;
        return get_max_upload_file_size($CFG->maxbytes, $cm->get_course()->maxbytes);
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
        $questions = ['questions' => $config->export_questions($view, self::get_file_limit($cm))];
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
        } else if (!$student && $action === 'grade') {
            return $this->grade($cm, $this->get_config(), $data);
        } else if (!$student && $action === 'setgrades') {
            return $this->set_grades($cm, $data);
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
        $params = ['miniappid' => $this->miniapp->id, 'status' => constants::SUBMISSION_STATUS_FINISHED];
        $records = $DB->get_recordset('miniapp_submission', $params, '', 'id, data, rawgrade, needsgrading');
        foreach ($records as $record) {
            $data = submissions::decode($record->data);
            $answers = $this->get_answers($config, ['data' => $data]);
            $grading = grader::get_grading($data);
            $cleaned = grader::clean_grading($config, $grading);
            $marks = grader::get_marks($config, $answers, $cleaned);
            $rawgrade = grader::get_rawgrade($marks);
            $needsgrading = grader::needs_grading($marks)
                ? ((int)$record->needsgrading ?: constants::NEEDSGRADING_LOCKED) : 0;

            $update = [];
            if ($cleaned !== $grading) {
                $data['grading'] = (object)grader::export_grading($cleaned);
                $data['answers'] = (object)($data['answers'] ?? []);
                $update['data'] = json_encode($data);
            }
            $old = $record->rawgrade === null ? null : round((float)$record->rawgrade, 5);
            if ($old !== ($rawgrade === null ? null : round($rawgrade, 5))) {
                $update['rawgrade'] = $rawgrade;
            }
            if ((int)$record->needsgrading !== $needsgrading) {
                $update['needsgrading'] = $needsgrading;
            }
            if ($update) {
                $DB->update_record('miniapp_submission', (object)(['id' => $record->id] + $update));
            }
        }
        $records->close();
    }

    /**
     * The state of the current user in the student view
     *
     * @param \cm_info $cm
     * @param config $config
     * @return array with attempt (the last one), attemptsused, maxattempts, canstart (true while the last attempt is in
     *     progress or can be reopened, or another attempt is left, false while a teacher grades the last attempt),
     *     preview and overallgrade (as get_overall_grade() returns it, unless the review is "none")
     */
    protected function get_student_state(\cm_info $cm, config $config): array {
        $preview = !submissions::can_submit($cm);
        $last = $this->get_last_attempt($cm, $preview);
        $used = $last ? $last['attempt'] : 0;
        $inprogress = $last && $last['status'] === constants::SUBMISSION_STATUS_INPROGRESS;
        $waiting = $last && self::is_waiting($last) && !self::is_locked($last);
        $review = $this->get_student_review($cm, $config, $preview);
        $canstart = $inprogress || ($waiting ? self::is_editable($last)
            : ($preview || !$config->maxattempts || $used < $config->maxattempts));
        return [
            'attempt' => $last ? $this->export_attempt($cm, $config, $last, $review) : null,
            'attemptsused' => $used,
            'maxattempts' => $config->maxattempts,
            'canstart' => $canstart,
            'preview' => $preview,
            'overallgrade' => $preview || $review === config::REVIEW_NONE ? null : $this->get_overall_grade($cm),
        ];
    }

    /**
     * The grade that a teacher gave to the current user, which replaces the grade of the attempts
     *
     * @param \cm_info $cm
     * @return array|null with grade (in points), maxgrade and comment, null without a grade in points
     */
    protected function get_overall_grade(\cm_info $cm): ?array {
        global $USER;
        $record = grades::get($cm->instance, [(int)$USER->id])[(int)$USER->id] ?? null;
        $points = $record ? grades::to_points($this->miniapp, (float)$record->grade) : null;
        if ($points === null) {
            return null;
        }
        return ['grade' => $points, 'maxgrade' => (int)$this->miniapp->grade, 'comment' => $record->feedback];
    }

    /**
     * The attempts for the teacher view
     *
     * @param \cm_info $cm
     * @param config $config
     * @return array with participants (their number in the selected group), students (as get_students() returns them),
     *     attempts, stats, cangrade (whether the current user can grade the attempts) and maxgrade (the maximum grade
     *     in points, 0 when the activity is not graded in points)
     */
    protected function get_results(\cm_info $cm, config $config): array {
        $attempts = submissions::get_for_teacher($cm, $config->teacherattempts);
        $stats = $this->get_stats($cm, $config);
        return [
            'participants' => $stats['participants'],
            'students' => $this->get_students($cm),
            'attempts' => array_map(fn($attempt) => $this->export_teacher_attempt($cm, $config, $attempt), $attempts),
            'stats' => $stats,
            'cangrade' => has_capability('mod/miniapp:grade', $cm->context),
            'maxgrade' => max(0, (int)$this->miniapp->grade),
        ];
    }

    /**
     * The students in the selected group, for the teacher view
     *
     * @param \cm_info $cm
     * @return array[] each with userid, fullname, grade (in points), comment, grader (full name) and timegraded of the
     *     grade that a teacher gave, or null, and attemptsgrade, the grade in points from the scores of the finished
     *     attempts, which the grade from the teacher replaces, or null
     */
    protected function get_students(\cm_info $cm): array {
        $attemptgrades = (int)$this->miniapp->grade > 0 ? submissions::get_attempt_grades($this->miniapp) : [];
        return array_map(function (array $participant) use ($attemptgrades): array {
            $attemptsgrade = $attemptgrades[$participant['userid']]->rawgrade ?? null;
            return [
                'userid' => $participant['userid'],
                'fullname' => $participant['fullname'],
                'grade' => $participant['grade'],
                'comment' => $participant['feedback'],
                'grader' => $participant['grader'],
                'timegraded' => $participant['timegraded'],
                'attemptsgrade' => $attemptsgrade === null ? null : round((float)$attemptsgrade, 5),
            ];
        }, submissions::get_participants($cm));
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
            $last = $state ? $state['attempt'] : $this->get_last_attempt($cm, !submissions::can_submit($cm));
            if (!$last || ($last['status'] !== constants::SUBMISSION_STATUS_FINISHED && $last['attempt'] <= 1)) {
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
        foreach (submissions::get_last_finished($cm) as $attempt) {
            $answersets[] = $this->get_answers($config, $attempt);
        }
        return [
            'participants' => submissions::count_participants($cm),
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
        $this->get_attempt_in_progress($cm, $config, !submissions::can_submit($cm));
        return $this->get_student_state($cm, $config);
    }

    /**
     * The attempt in progress of the current user: the last attempt reopened if it waits for grading and is not locked,
     * or started now
     *
     * @param \cm_info $cm
     * @param config $config
     * @param bool $preview whether the attempts are a preview in the session
     * @return array the attempt, as get_last_attempt() returns it
     */
    protected function get_attempt_in_progress(\cm_info $cm, config $config, bool $preview): array {
        global $USER;
        $last = $this->get_last_attempt($cm, $preview);
        if ($last && $last['status'] === constants::SUBMISSION_STATUS_INPROGRESS) {
            return $last;
        }
        if ($last && self::is_waiting($last) && !self::is_locked($last)) {
            if (!self::is_editable($last)) {
                throw new \moodle_exception('gradingstarted', 'mod_miniapp');
            }
            if ($preview) {
                $this->set_preview($cm, ['status' => constants::SUBMISSION_STATUS_INPROGRESS, 'needsgrading' => false,
                    'timefinished' => 0, 'timemodified' => time()] + $last);
            } else {
                submissions::reopen($cm, $last['record']);
            }
            return $this->get_last_attempt($cm, $preview);
        }
        $used = $last ? $last['attempt'] : 0;
        if (!$preview && $config->maxattempts && $used >= $config->maxattempts) {
            throw new \moodle_exception('noattemptsleft', 'miniappbackend_questionnaire');
        }
        $answers = $config->buildonlast && $last ? $this->get_answers($config, $last) : [];
        if ($preview) {
            $now = time();
            $this->set_preview($cm, ['attempt' => $used + 1, 'status' => constants::SUBMISSION_STATUS_INPROGRESS,
                'data' => ['answers' => $answers], 'rawgrade' => null, 'timecreated' => $now, 'timemodified' => $now,
                'timefinished' => 0]);
        } else {
            $record = submissions::start($cm, $USER->id, ['answers' => (object)$answers]);
            if ($answers) {
                app_files::copy($cm, $last['id'], (int)$record->id, self::get_filenames($config, $answers));
            }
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
        $preview = !submissions::can_submit($cm);
        $attempt = $this->get_attempt_in_progress($cm, $config, $preview);

        $answers = $this->get_answers($config, $attempt);
        $changed = [];
        foreach ($newanswers as $id => $value) {
            $question = $config->get_question((string)$id);
            if (!$question) {
                throw new \moodle_exception('unknownquestion', 'miniappbackend_questionnaire', '', (string)$id);
            }
            $value = $this->clean_answer($question, $value);
            $changed[] = $question;
            if ($value === null) {
                unset($answers[$question->id]);
            } else {
                $answers[$question->id] = $value;
            }
        }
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
        }
        $answers = $this->store_files($cm, $config, $answers, $changed, $preview ? null : (int)$attempt['id']);

        $grading = grader::get_grading($attempt['data'] ?? null);
        $rawgrade = null;
        $needsgrading = false;
        if ($finish) {
            $marks = grader::get_marks($config, $answers, $grading);
            $needsgrading = grader::needs_grading($marks);
            $rawgrade = grader::get_rawgrade($marks);
        }

        if ($preview) {
            $now = time();
            $attempt['data'] = ['answers' => $answers];
            $attempt['timemodified'] = $now;
            if ($finish) {
                $attempt['status'] = constants::SUBMISSION_STATUS_FINISHED;
                $attempt['rawgrade'] = $rawgrade;
                $attempt['needsgrading'] = $needsgrading;
                $attempt['timefinished'] = $now;
            }
            $this->set_preview($cm, $attempt);
            return $this->get_state_after_save($cm, $config, $finish);
        }
        $data = ['answers' => (object)$answers] + ($grading ? ['grading' => (object)grader::export_grading($grading)] : []);
        if ($finish) {
            submissions::finish($cm, $attempt['record'], $data, $rawgrade, $needsgrading);
        } else {
            submissions::save($attempt['record'], $data);
        }
        return $this->get_state_after_save($cm, $config, $finish);
    }

    /**
     * Action "grade" of the teacher view: changes the teacher's marks and comments of a finished attempt
     *
     * Questions left out keep their marks and comments, and so does the attempt without "comment"; null removes a mark
     * or a comment. The change is made on the attempt as it is stored, so two teachers grading different questions at
     * the same time keep each other's marks.
     *
     * @param \cm_info $cm
     * @param config $config
     * @param mixed $data with userid, attempt (its number), timemodified (as the teacher view got it), and marks
     *     (question id => mark and comment) or comment, or both
     * @return array the attempt as the teacher view gets it
     */
    protected function grade(\cm_info $cm, config $config, mixed $data): array {
        require_capability('mod/miniapp:grade', $cm->context);
        $changes = self::parse_grade_data($config, $data);
        $record = submissions::can_see_participant($cm, $data['userid'])
            ? submissions::get_attempt($cm, $data['userid'], $data['attempt']) : null;
        if (!$record) {
            throw new \moodle_exception('gradeunknownattempt', 'miniappbackend_questionnaire');
        }
        if ($record->status !== constants::SUBMISSION_STATUS_FINISHED) {
            throw new \moodle_exception('attemptnotfinished', 'mod_miniapp');
        }
        $update = function (\stdClass $fresh) use ($config, $changes): array {
            $stored = submissions::decode($fresh->data);
            $stored = is_array($stored) ? $stored : [];
            $grading = grader::get_grading($stored);
            foreach ($changes['marks'] as $id => $change) {
                $grading[$id] = $change + ($grading[$id] ?? ['mark' => null, 'comment' => null]);
            }
            $grading = array_filter($grading, fn($entry) => $entry['mark'] !== null || $entry['comment'] !== null);
            $grading = grader::clean_grading($config, $grading);
            $marks = grader::get_marks($config, $this->get_answers($config, ['data' => $stored]), $grading);
            $stored['answers'] = (object)($stored['answers'] ?? []);
            $stored['grading'] = (object)grader::export_grading($grading);
            return [
                'data' => $stored,
                'rawgrade' => grader::get_rawgrade($marks),
                'needsgrading' => grader::needs_grading($marks),
                'feedback' => array_key_exists('comment', $changes) ? $changes['comment'] : $fresh->feedback,
            ];
        };
        $record = submissions::grade($cm, $record, $data['timemodified'], $update);
        return $this->export_teacher_attempt($cm, $config, submissions::export_for_teacher($cm, [$record])[0]);
    }

    /**
     * Action "setgrades" of the teacher view: sets, changes or clears the grades that replace the grades of the attempts
     *
     * @param \cm_info $cm
     * @param mixed $data with grades, a list of objects with userid, grade (in points, or null to clear the grade and
     *     its comment) and optionally comment (left out, the grade keeps its comment)
     * @return array with students, as get_students() returns them
     */
    protected function set_grades(\cm_info $cm, mixed $data): array {
        require_capability('mod/miniapp:grade', $cm->context);
        $entries = is_array($data) && array_keys($data) === ['grades'] ? $data['grades'] : null;
        $valid = is_array($entries) && $entries && array_is_list($entries);
        foreach ($valid ? $entries : [] as $entry) {
            $valid = $valid && is_array($entry) && is_int($entry['userid'] ?? null) && array_key_exists('grade', $entry)
                && !array_diff(array_keys($entry), ['userid', 'grade', 'comment']);
        }
        if (!$valid || count(array_unique(array_column($entries, 'userid'))) !== count($entries)) {
            throw new \moodle_exception('invalidgradesdata', 'miniappbackend_questionnaire');
        }

        $grades = [];
        foreach ($entries as $entry) {
            $grade = [
                'userid' => $entry['userid'],
                'grade' => $entry['grade'] === null ? null : grades::from_points($this->miniapp, $entry['grade']),
            ];
            if (array_key_exists('comment', $entry)) {
                $grade['feedback'] = self::clean_comment($entry['comment']);
            }
            $grades[] = $grade;
        }
        grades::save($cm, $grades);
        return ['students' => $this->get_students($cm)];
    }

    /**
     * Validates the data of the action "grade"
     *
     * @param config $config
     * @param mixed $data
     * @return array with marks (question id => the keys mark and comment that the call changes) and comment if the call
     *     changes the attempt comment; comments are trimmed, and null when empty
     * @throws \moodle_exception if the data is not valid
     */
    protected static function parse_grade_data(config $config, mixed $data): array {
        $valid = is_array($data) && $data && !array_is_list($data);
        foreach (['userid', 'attempt', 'timemodified'] as $key) {
            $valid = $valid && is_int($data[$key] ?? null);
        }
        $marks = $valid ? ($data['marks'] ?? []) : null;
        $valid = $valid && is_array($marks) && ($marks || array_key_exists('comment', $data));
        foreach ($valid ? $marks : [] as $change) {
            $valid = $valid && is_array($change) && !array_diff(array_keys($change), ['mark', 'comment']);
        }
        if (!$valid) {
            throw new \moodle_exception('invalidgradedata', 'miniappbackend_questionnaire');
        }

        $changes = ['marks' => []];
        foreach ($marks as $id => $change) {
            $question = $config->get_question((string)$id);
            $maxmark = $question ? config::get_maxmark($question) : 0.0;
            if ($maxmark <= 0) {
                throw new \moodle_exception('gradeunknownquestion', 'miniappbackend_questionnaire', '', (string)$id);
            }
            if (array_key_exists('mark', $change)) {
                $mark = $change['mark'];
                if ($mark !== null && (!config::is_number($mark) || $mark < 0 || $mark > $maxmark + grader::TOLERANCE)) {
                    $a = ['id' => (string)$id, 'max' => (string)$maxmark];
                    throw new \moodle_exception('grademark', 'miniappbackend_questionnaire', '', $a);
                }
                $changes['marks'][$id]['mark'] = $mark === null ? null : (float)$mark;
            }
            if (array_key_exists('comment', $change)) {
                $changes['marks'][$id]['comment'] = self::clean_comment($change['comment']);
            }
        }
        if (array_key_exists('comment', $data)) {
            $changes['comment'] = self::clean_comment($data['comment']);
        }
        return $changes;
    }

    /**
     * Validates a comment of the teacher
     *
     * @param mixed $comment
     * @return string|null the comment trimmed, null if it is empty
     * @throws \moodle_exception if the comment is not a string of at most config::COMMENT_LIMIT characters, or null
     */
    protected static function clean_comment(mixed $comment): ?string {
        if ($comment !== null && (!is_string($comment) || \core_text::strlen($comment) > config::COMMENT_LIMIT)) {
            throw new \moodle_exception('gradecomment', 'miniappbackend_questionnaire', '', config::COMMENT_LIMIT);
        }
        $comment = $comment === null ? '' : trim($comment);
        return $comment === '' ? null : $comment;
    }

    /**
     * The student state after the action "save"
     *
     * @param \cm_info $cm
     * @param config $config
     * @param bool $finish whether the attempt was finished
     * @return array the state, as get_student_state() returns it, and stats when the attempt is finished
     */
    protected function get_state_after_save(\cm_info $cm, config $config, bool $finish): array {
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
     * @return array|null as submissions::export() returns it, with record for a stored attempt
     */
    protected function get_last_attempt(\cm_info $cm, bool $preview): ?array {
        global $SESSION, $USER;
        if ($preview) {
            return $SESSION->miniappbackend_questionnaire_preview[$cm->id] ?? null;
        }
        $record = submissions::get_last($cm, $USER->id);
        return $record ? ['record' => $record] + submissions::export($record) : null;
    }

    /**
     * Keeps the preview attempt in the session
     *
     * @param \cm_info $cm
     * @param array $attempt as submissions::export() returns it
     */
    protected function set_preview(\cm_info $cm, array $attempt): void {
        global $SESSION;
        $SESSION->miniappbackend_questionnaire_preview[$cm->id] = $attempt;
    }

    /**
     * The answers of an attempt that are valid for the current questions
     *
     * @param config $config
     * @param array $attempt with data as submissions::export() returns it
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
                $value = $this->clean_answer($question, $stored[$question->id], true);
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
     * @param mixed $value answer from the app, or as it is stored
     * @param bool $stored whether the answer is stored: an html answer was cleaned before it was stored, which can
     *     make it longer than the limit, so the limit is not checked again
     * @return mixed the answer, or null if it is empty
     * @throws \moodle_exception if the answer is not valid for the question
     */
    protected function clean_answer(\stdClass $question, mixed $value, bool $stored = false): mixed {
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
        } else if (in_array($question->type, config::TEXT_TYPES, true)) {
            return $this->clean_text_answer($question, $value, $stored);
        } else if ($question->type === config::TYPE_FILE) {
            return $this->clean_file_answer($question, $value, $stored);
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
     * Validates the answer to a text, html or rawtext question
     *
     * Plain text cannot have HTML tags, html is cleaned as Moodle cleans the text that users write, and raw text is
     * kept as it is.
     *
     * @param \stdClass $question
     * @param mixed $value
     * @param bool $stored whether the answer is stored, see clean_answer()
     * @return string|null the answer, or null if it is empty
     * @throws \moodle_exception if the answer is not valid for the question
     */
    protected function clean_text_answer(\stdClass $question, mixed $value, bool $stored): ?string {
        $error = function (string $identifier, mixed $a = null) use ($question): \moodle_exception {
            $expected = get_string($identifier, 'miniappbackend_questionnaire', $a);
            return new \moodle_exception(
                'invalidanswer',
                'miniappbackend_questionnaire',
                '',
                ['id' => $question->id, 'expected' => $expected]
            );
        };
        if (!is_string($value)) {
            throw $error('answertext');
        }
        $limit = config::get_text_limit($question);
        $checklimit = !$stored || $question->type !== config::TYPE_HTML;
        if ($checklimit && \core_text::strlen($value) > $limit) {
            throw $error('answertextlimit', $limit);
        }
        if ($question->type === config::TYPE_RAWTEXT) {
            return $value === '' ? null : $value;
        }
        if ($question->type === config::TYPE_TEXT) {
            if (config::has_tag($value)) {
                throw $error('answertextnotags');
            }
            return trim($value) === '' ? null : $value;
        }
        $value = clean_text($value, FORMAT_HTML);
        return grader::get_plain_text($value) === '' && stripos($value, '<img') === false ? null : $value;
    }

    /**
     * Validates the answer to a file question: a list of files, each with its filename, and with its draftid when it
     * was just uploaded
     *
     * @param \stdClass $question
     * @param mixed $value
     * @param bool $stored whether the answer is stored, see clean_answer(); the number of files is not checked again
     * @return array[]|null the files, each with filename and, for an upload or in a preview, draftid; null for none
     * @throws \moodle_exception if the answer is not a list of files, or has too many
     */
    protected function clean_file_answer(\stdClass $question, mixed $value, bool $stored): ?array {
        $error = function (string $identifier, mixed $a = null) use ($question): \moodle_exception {
            $expected = get_string($identifier, 'miniappbackend_questionnaire', $a);
            return new \moodle_exception('invalidanswer', 'miniappbackend_questionnaire', '', ['id' => $question->id,
                'expected' => $expected]);
        };
        if (!is_array($value) || !array_is_list($value)) {
            throw $error('answerfile');
        }
        $files = [];
        $kept = [];
        foreach ($value as $file) {
            $filename = is_array($file) ? ($file['filename'] ?? null) : null;
            $draftid = is_array($file) ? ($file['draftid'] ?? null) : null;
            if (!is_string($filename) || $filename === '' || ($draftid !== null && !is_int($draftid))) {
                throw $error('answerfile');
            }
            if ($draftid === null && isset($kept[$filename])) {
                continue;
            }
            $kept[$filename] = $draftid === null;
            $files[] = ['filename' => $filename] + ($draftid === null ? [] : ['draftid' => $draftid]);
        }
        if (!$stored && count($files) > config::get_maxfiles($question)) {
            throw $error('answerfiletoomany', config::get_maxfiles($question));
        }
        return $files ?: null;
    }

    /**
     * Checks the files of the changed answers and, for an attempt that is stored, moves the uploads into it and
     * deletes the files that no answer lists
     *
     * Everything is checked before a file moves, so a save that fails changes no file. In a preview the uploads stay
     * in the draft area.
     *
     * @param \cm_info $cm
     * @param config $config
     * @param array $answers all answers of the attempt, cleaned
     * @param \stdClass[] $changed the questions whose answers the app sent
     * @param int|null $attemptid the stored attempt, null in a preview
     * @return array the answers, where the uploads became files of the attempt
     * @throws \moodle_exception if a file is not found, or its type or size is not accepted
     */
    protected function store_files(\cm_info $cm, config $config, array $answers, array $changed, ?int $attemptid): array {
        $existing = $attemptid ? app_files::get_files($cm, $attemptid) : [];
        $util = new \core_form\filetypes_util();
        foreach ($changed as $question) {
            if ($question->type !== config::TYPE_FILE || !isset($answers[$question->id])) {
                continue;
            }
            $maxbytes = config::get_maxbytes($question, self::get_file_limit($cm));
            foreach ($answers[$question->id] as $file) {
                $error = function (string $identifier, mixed $a) use ($question): \moodle_exception {
                    $expected = get_string($identifier, 'miniappbackend_questionnaire', $a);
                    return new \moodle_exception('invalidanswer', 'miniappbackend_questionnaire', '', ['id' => $question->id,
                        'expected' => $expected]);
                };
                if (!isset($file['draftid'])) {
                    if (!isset($existing[$file['filename']])) {
                        throw $error('answerfilenotfound', $file['filename']);
                    }
                    continue;
                }
                $draft = app_files::get_draft_file($file['draftid'], $file['filename']);
                if (!$draft) {
                    throw $error('answerfilenotfound', $file['filename']);
                }
                if (!$util->is_allowed_file_type($file['filename'], $question->accept)) {
                    throw $error('answerfiletype', $file['filename']);
                }
                if ($draft->get_filesize() > $maxbytes) {
                    throw $error('answerfiletoolarge', ['filename' => $file['filename'], 'limit' => display_size($maxbytes)]);
                }
            }
        }
        if (!$attemptid) {
            return $answers;
        }
        foreach ($changed as $question) {
            if ($question->type !== config::TYPE_FILE || !isset($answers[$question->id])) {
                continue;
            }
            foreach ($answers[$question->id] as $i => $file) {
                if (isset($file['draftid'])) {
                    $stored = app_files::add_from_draft($cm, $attemptid, $file['draftid'], $file['filename']);
                    $answers[$question->id][$i] = ['filename' => $stored->get_filename()];
                }
            }
        }
        app_files::delete_unlisted($cm, $attemptid, self::get_filenames($config, $answers));
        return $answers;
    }

    /**
     * The names of the files in the answers to the file questions
     *
     * @param config $config
     * @param array $answers cleaned answers
     * @return string[]
     */
    protected static function get_filenames(config $config, array $answers): array {
        $filenames = [];
        foreach ($config->questions as $question) {
            if ($question->type === config::TYPE_FILE && isset($answers[$question->id])) {
                $filenames = array_merge($filenames, array_column($answers[$question->id], 'filename'));
            }
        }
        return $filenames;
    }

    /**
     * The answers to the file questions with the files as the app receives them
     *
     * @param \cm_info $cm
     * @param config $config
     * @param array $answers cleaned answers
     * @param int|null $attemptid the stored attempt, null in a preview, whose files are in the draft areas
     * @return array the answers, where each file is as app_files::export() returns it; a file that is gone is
     *     left out, and an answer without files too
     */
    protected function export_files(\cm_info $cm, config $config, array $answers, ?int $attemptid): array {
        $files = null;
        foreach ($config->questions as $question) {
            if ($question->type !== config::TYPE_FILE || !isset($answers[$question->id])) {
                continue;
            }
            $exported = [];
            foreach ($answers[$question->id] as $entry) {
                if ($attemptid === null) {
                    $file = isset($entry['draftid']) ? app_files::get_draft_file($entry['draftid'], $entry['filename']) : null;
                } else {
                    $files ??= app_files::get_files($cm, $attemptid);
                    $file = $files[$entry['filename']] ?? null;
                }
                if ($file) {
                    $exported[] = app_files::export($cm, $file);
                }
            }
            if ($exported) {
                $answers[$question->id] = $exported;
            } else {
                unset($answers[$question->id]);
            }
        }
        return $answers;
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
     * Whether an attempt is finished and waits for a teacher to grade it
     *
     * @param array $attempt as submissions::export() returns it, or a preview
     * @return bool
     */
    protected static function is_waiting(array $attempt): bool {
        return $attempt['status'] === constants::SUBMISSION_STATUS_FINISHED && !empty($attempt['needsgrading']);
    }

    /**
     * Whether an attempt waits for grading because the configuration changed: the student cannot reopen it
     *
     * @param array $attempt as get_last_attempt() returns it
     * @return bool
     */
    protected static function is_locked(array $attempt): bool {
        return (int)($attempt['record']->needsgrading ?? 0) === constants::NEEDSGRADING_LOCKED;
    }

    /**
     * Whether the student can reopen an attempt that waits for grading: it is not locked, and no teacher has started
     * grading it
     *
     * @param array $attempt as get_last_attempt() returns it
     * @return bool
     */
    protected static function is_editable(array $attempt): bool {
        return self::is_waiting($attempt) && !self::is_locked($attempt) && empty($attempt['record']->graderid);
    }

    /**
     * An attempt as the app receives it in the student view
     *
     * A finished attempt has needsgrading and editable. While it needs grading it has nothing else; once graded, it has
     * the comment of the teacher, the score and the marks as the review level allows, and with review "answers" the
     * correct answers of the automatic questions and the feedback.
     *
     * @param \cm_info $cm
     * @param config $config
     * @param array $attempt as get_last_attempt() returns it
     * @param string $review one of the config::REVIEW_* constants
     * @return array with attempt, status, answers, timecreated, timemodified and timefinished, and for a finished
     *     attempt needsgrading, editable, comment, score, maxscore, marks, correctanswers and feedback as allowed
     */
    protected function export_attempt(\cm_info $cm, config $config, array $attempt, string $review): array {
        $result = $this->export_answers($cm, $config, $attempt);
        if ($attempt['status'] !== constants::SUBMISSION_STATUS_FINISHED) {
            return $result;
        }
        $result['needsgrading'] = self::is_waiting($attempt);
        $result['editable'] = self::is_editable($attempt);
        if ($result['needsgrading'] || $review === config::REVIEW_NONE) {
            return $result;
        }
        $result['comment'] = $attempt['record']->feedback ?? null;
        return $result + $this->export_review($config, $attempt, $review);
    }

    /**
     * An attempt as the app receives it in the teacher view
     *
     * Teachers get the full review, and a finished attempt has needsgrading, the comment, the grader and the time
     * of grading.
     *
     * @param \cm_info $cm
     * @param config $config
     * @param array $attempt as submissions::export_for_teacher() returns it
     * @return array with userid and fullname, and as export_attempt() with the review "answers", plus needsgrading,
     *     comment, grader and timegraded for a finished attempt
     */
    protected function export_teacher_attempt(\cm_info $cm, config $config, array $attempt): array {
        $result = ['userid' => $attempt['userid'], 'fullname' => $attempt['fullname']]
            + $this->export_answers($cm, $config, $attempt);
        if ($attempt['status'] !== constants::SUBMISSION_STATUS_FINISHED) {
            return $result;
        }
        return $result + $this->export_review($config, $attempt, config::REVIEW_ANSWERS) + [
            'needsgrading' => self::is_waiting($attempt),
            'comment' => $attempt['feedback'],
            'grader' => $attempt['grader'],
            'timegraded' => $attempt['timegraded'],
        ];
    }

    /**
     * The answers and the times of an attempt
     *
     * @param \cm_info $cm
     * @param config $config
     * @param array $attempt as submissions::export() returns it
     * @return array with attempt, status, answers, timecreated, timemodified and timefinished
     */
    protected function export_answers(\cm_info $cm, config $config, array $attempt): array {
        $answers = $this->export_files($cm, $config, $this->get_answers($config, $attempt), $attempt['id'] ?? null);
        return [
            'attempt' => $attempt['attempt'],
            'status' => $attempt['status'],
            'answers' => (object)$answers,
            'timecreated' => $attempt['timecreated'],
            'timemodified' => $attempt['timemodified'],
            'timefinished' => $attempt['timefinished'],
        ];
    }

    /**
     * The review of a finished attempt
     *
     * @param config $config
     * @param array $attempt as submissions::export() returns it
     * @param string $review config::REVIEW_GRADE, config::REVIEW_MARKS or config::REVIEW_ANSWERS
     * @return array with score (null while a question has no mark) and maxscore if questions are graded, marks from
     *     the review "marks", and correctanswers and feedback with the review "answers"
     */
    protected function export_review(config $config, array $attempt, string $review): array {
        $result = [];
        if ($config->is_graded()) {
            $answers = $this->get_answers($config, $attempt);
            $marks = grader::get_marks($config, $answers, grader::get_grading($attempt['data'] ?? null));
            $result['score'] = grader::needs_grading($marks) ? null : array_sum(array_column($marks, 'mark'));
            $result['maxscore'] = array_sum(array_column($marks, 'maxmark'));
            if ($review !== config::REVIEW_GRADE) {
                $result['marks'] = (object)$marks;
            }
        }
        if ($review === config::REVIEW_ANSWERS) {
            $correct = $feedback = [];
            foreach ($config->questions as $question) {
                if (config::get_maxmark($question) > 0 && !config::is_manual($question)) {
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
