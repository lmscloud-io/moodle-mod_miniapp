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

namespace mod_miniapp;

/**
 * Submissions of the users in a mini app, for the backends that keep them
 *
 * A submission is an attempt with its number, and a backend can keep one for each user. It holds the backend's data
 * as JSON and, once finished, its score as a fraction from 0 to 1. Finishing an attempt triggers the event, updates
 * the gradebook and the completion. The methods do not check capabilities: the backend decides who can make
 * attempts, usually with can_submit().
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submissions {
    /** @var int seconds to wait for the lock of an attempt */
    protected const LOCK_TIMEOUT = 5;

    /**
     * Whether the current user can make attempts that are stored; without it the app shows a preview
     *
     * The user must be an active participant, as in the teacher view: actively enrolled and with the capability
     * from a role. Administrators get a preview unless they are enrolled as students.
     *
     * @param \cm_info $cm
     * @return bool
     */
    public static function can_submit(\cm_info $cm): bool {
        return is_enrolled($cm->context, null, '', true)
            && has_capability('mod/miniapp:submit', $cm->context, null, false);
    }

    /**
     * Attempts of a user, by attempt number
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return \stdClass[] records from the miniapp_submission table
     */
    public static function get_user_attempts(\cm_info $cm, int $userid): array {
        global $DB;
        return array_values($DB->get_records('miniapp_submission', ['miniappid' => $cm->instance, 'userid' => $userid], 'attempt'));
    }

    /**
     * The last attempt of a user, finished or not
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return \stdClass|null record from the miniapp_submission table
     */
    public static function get_last(\cm_info $cm, int $userid): ?\stdClass {
        global $DB;
        $params = ['miniappid' => $cm->instance, 'userid' => $userid];
        $records = $DB->get_records('miniapp_submission', $params, 'attempt DESC', '*', 0, 1);
        return $records ? reset($records) : null;
    }

    /**
     * The attempt of a user that is in progress; a user has at most one
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return \stdClass|null record from the miniapp_submission table
     */
    public static function get_current(\cm_info $cm, int $userid): ?\stdClass {
        $attempt = self::get_last($cm, $userid);
        return ($attempt && $attempt->status === constants::SUBMISSION_STATUS_INPROGRESS) ? $attempt : null;
    }

    /**
     * Starts a new attempt
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param mixed $data data of the backend that JSON can encode
     * @return \stdClass record from the miniapp_submission table
     */
    public static function start(\cm_info $cm, int $userid, mixed $data = null): \stdClass {
        global $DB;
        $last = self::get_last($cm, $userid);
        if ($last && $last->status === constants::SUBMISSION_STATUS_INPROGRESS) {
            throw new \coding_exception('The user already has an attempt in progress');
        }
        $now = time();
        $attempt = (object)[
            'miniappid' => $cm->instance,
            'userid' => $userid,
            'attempt' => $last ? $last->attempt + 1 : 1,
            'status' => constants::SUBMISSION_STATUS_INPROGRESS,
            'data' => self::encode($data),
            'rawgrade' => null,
            'timecreated' => $now,
            'timemodified' => $now,
            'timefinished' => 0,
            'needsgrading' => 0,
            'feedback' => null,
            'graderid' => 0,
            'timegraded' => 0,
        ];
        $attempt->id = $DB->insert_record('miniapp_submission', $attempt);
        event\submission_started::create_from_submission($attempt, $cm)->trigger();
        return $attempt;
    }

    /**
     * Adds a finished attempt that the current user imported, after the attempts of the user
     *
     * Called inside the transaction of the import, see import::run(), which updates the gradebook and the completion
     * after the commit. The student gets no message.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param int $time when the student made the attempt
     * @param callable $fill receives the new record, with its id, and returns an array with data (of the backend, that
     *     JSON can encode), rawgrade (score from 0 to 1, or null), needsgrading (bool), feedback (the comment of the
     *     teacher, or null) and graded (bool, whether the current user graded the attempt)
     * @return \stdClass the record from the miniapp_submission table
     * @throws api_exception if the user has an attempt in progress
     */
    public static function add_imported(\cm_info $cm, int $userid, int $time, callable $fill): \stdClass {
        global $DB, $USER;
        $last = self::get_last($cm, $userid);
        if ($last && $last->status === constants::SUBMISSION_STATUS_INPROGRESS) {
            throw new api_exception('The user with id ' . $userid . ' has an attempt in progress.');
        }
        $now = time();
        $attempt = (object)[
            'miniappid' => $cm->instance,
            'userid' => $userid,
            'attempt' => $last ? $last->attempt + 1 : 1,
            'status' => constants::SUBMISSION_STATUS_FINISHED,
            'data' => null,
            'rawgrade' => null,
            'timecreated' => $time,
            'timemodified' => $now,
            'timefinished' => $time,
            'needsgrading' => 0,
            'feedback' => null,
            'graderid' => 0,
            'timegraded' => 0,
        ];
        $attempt->id = $DB->insert_record('miniapp_submission', $attempt);
        $fields = $fill(clone $attempt);
        $rawgrade = $fields['rawgrade'];
        $attempt->data = self::encode($fields['data']);
        $attempt->rawgrade = $fields['needsgrading'] || $rawgrade === null ? null : max(0.0, min(1.0, $rawgrade));
        $attempt->needsgrading = (int)$fields['needsgrading'];
        $attempt->feedback = $fields['feedback'];
        if ($fields['graded']) {
            $attempt->graderid = $USER->id;
            $attempt->timegraded = $now;
        }
        $DB->update_record('miniapp_submission', $attempt);
        event\submission_imported::create_from_submission($attempt, $cm)->trigger();
        return $attempt;
    }

    /**
     * Saves the data of an attempt in progress
     *
     * @param \stdClass $attempt record from the miniapp_submission table
     * @param mixed $data data of the backend that JSON can encode
     * @return \stdClass the updated record
     */
    public static function save(\stdClass $attempt, mixed $data): \stdClass {
        return self::with_lock((int)$attempt->id, function (\stdClass $attempt) use ($data): \stdClass {
            global $DB;
            if ($attempt->status !== constants::SUBMISSION_STATUS_INPROGRESS) {
                throw new \moodle_exception('attemptfinished', 'mod_miniapp');
            }
            $attempt->data = self::encode($data);
            $attempt->timemodified = time();
            $DB->update_record('miniapp_submission', $attempt);
            return $attempt;
        });
    }

    /**
     * Finishes an attempt, and updates the gradebook and the completion
     *
     * @param \cm_info $cm
     * @param \stdClass $attempt record from the miniapp_submission table
     * @param mixed $data data of the backend that JSON can encode
     * @param float|null $rawgrade score from 0 to 1, null if the attempt has no score
     * @param bool $needsgrading whether the attempt waits for a teacher to grade it; it then has no score
     * @return \stdClass the updated record
     */
    public static function finish(
        \cm_info $cm,
        \stdClass $attempt,
        mixed $data,
        ?float $rawgrade,
        bool $needsgrading = false
    ): \stdClass {
        $attempt = self::with_lock(
            (int)$attempt->id,
            function (\stdClass $attempt) use ($data, $rawgrade, $needsgrading): \stdClass {
                global $DB;
                if ($attempt->status !== constants::SUBMISSION_STATUS_INPROGRESS) {
                    throw new \moodle_exception('attemptfinished', 'mod_miniapp');
                }
                $now = time();
                $attempt->data = self::encode($data);
                $attempt->status = constants::SUBMISSION_STATUS_FINISHED;
                $attempt->rawgrade = $needsgrading || $rawgrade === null ? null : max(0.0, min(1.0, $rawgrade));
                $attempt->needsgrading = (int)$needsgrading;
                $attempt->timemodified = $now;
                $attempt->timefinished = $now;
                $DB->update_record('miniapp_submission', $attempt);
                return $attempt;
            }
        );
        event\submission_finished::create_from_submission($attempt, $cm)->trigger();
        self::update_user_state($cm, (int)$attempt->userid, COMPLETION_COMPLETE);
        return $attempt;
    }

    /**
     * Reopens an attempt that needs grading, so that the student can change it, until a teacher starts grading it
     *
     * The attempt keeps its number and its data, and the student finishes it again. An attempt in progress is returned
     * as it is.
     *
     * @param \cm_info $cm
     * @param \stdClass $attempt record from the miniapp_submission table
     * @return \stdClass the updated record
     * @throws \moodle_exception gradingstarted if a teacher has graded the attempt, attemptfinished if it does not
     *     need grading or waits locked (constants::NEEDSGRADING_LOCKED)
     */
    public static function reopen(\cm_info $cm, \stdClass $attempt): \stdClass {
        $reopened = false;
        $attempt = self::with_lock((int)$attempt->id, function (\stdClass $attempt) use (&$reopened): \stdClass {
            global $DB;
            if ($attempt->status === constants::SUBMISSION_STATUS_INPROGRESS) {
                return $attempt;
            }
            if ((int)$attempt->graderid) {
                throw new \moodle_exception('gradingstarted', 'mod_miniapp');
            }
            if (!(int)$attempt->needsgrading || (int)$attempt->needsgrading === constants::NEEDSGRADING_LOCKED) {
                throw new \moodle_exception('attemptfinished', 'mod_miniapp');
            }
            $attempt->status = constants::SUBMISSION_STATUS_INPROGRESS;
            $attempt->needsgrading = 0;
            $attempt->timefinished = 0;
            $attempt->timemodified = time();
            $DB->update_record('miniapp_submission', $attempt);
            $reopened = true;
            return $attempt;
        });
        if ($reopened) {
            event\submission_reopened::create_from_submission($attempt, $cm)->trigger();
            self::update_user_state($cm, (int)$attempt->userid, COMPLETION_INCOMPLETE);
        }
        return $attempt;
    }

    /**
     * Grades a finished attempt as the current user, and updates the gradebook
     *
     * The backend's change is made with the lock of the attempt held, on the attempt as it is stored, so that two
     * teachers grading at the same time do not undo each other's work. When the attempt stops needing grading, the
     * student gets a message.
     *
     * @param \cm_info $cm
     * @param \stdClass $attempt record from the miniapp_submission table
     * @param int $timemodified the timemodified of the attempt as the teacher saw it
     * @param callable $update receives the stored record and returns an array with data (of the backend, that JSON
     *     can encode), rawgrade (score from 0 to 1, or null), needsgrading (bool) and feedback (the comment of the
     *     teacher, or null)
     * @return \stdClass the updated record
     * @throws \moodle_exception attemptchanged if the student changed the attempt since
     * @throws api_exception if the attempt is in progress
     */
    public static function grade(\cm_info $cm, \stdClass $attempt, int $timemodified, callable $update): \stdClass {
        $wasneedsgrading = false;
        $attempt = self::with_lock(
            (int)$attempt->id,
            function (\stdClass $attempt) use ($timemodified, $update, &$wasneedsgrading): \stdClass {
                global $DB, $USER;
                if ((int)$attempt->timemodified !== $timemodified) {
                    throw new \moodle_exception('attemptchanged', 'mod_miniapp');
                }
                if ($attempt->status !== constants::SUBMISSION_STATUS_FINISHED) {
                    throw new api_exception('Only finished attempts can be graded.');
                }
                $wasneedsgrading = (bool)(int)$attempt->needsgrading;
                $change = $update(clone $attempt);
                $attempt->data = self::encode($change['data']);
                $rawgrade = $change['rawgrade'];
                $attempt->rawgrade = $change['needsgrading'] || $rawgrade === null ? null : max(0.0, min(1.0, $rawgrade));
                $attempt->needsgrading = (int)$change['needsgrading'];
                $attempt->feedback = $change['feedback'];
                $attempt->graderid = $USER->id;
                $attempt->timegraded = time();
                $DB->update_record('miniapp_submission', $attempt);
                return $attempt;
            }
        );
        event\submission_graded::create_from_submission($attempt, $cm)->trigger();
        self::update_user_state($cm, (int)$attempt->userid, null);
        if ($wasneedsgrading && !(int)$attempt->needsgrading) {
            self::send_graded_message($cm, (int)$attempt->userid, false);
        }
        return $attempt;
    }

    /**
     * Tells a student that a teacher graded them
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param bool $overall true when the overall grade of the student was released or changed, false when a teacher
     *     graded one attempt
     */
    public static function send_graded_message(\cm_info $cm, int $userid, bool $overall): void {
        $url = new \moodle_url('/mod/miniapp/view.php', ['id' => $cm->id]);
        $a = (object)['name' => $cm->get_formatted_name(), 'url' => $url->out(false)];
        $message = new \core\message\message();
        $message->component = 'mod_miniapp';
        $message->name = 'attemptgraded';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $userid;
        if ($overall) {
            $message->subject = get_string('messagegradeupdatedsubject', 'mod_miniapp', $a->name);
            $html = get_string('messagegradeupdatedhtml', 'mod_miniapp', $a);
        } else {
            $message->subject = get_string('messageattemptgradedsubject', 'mod_miniapp', $a->name);
            $html = get_string('messageattemptgradedhtml', 'mod_miniapp', $a);
        }
        $message->fullmessage = html_to_text($html);
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = \html_writer::tag('p', $html);
        $message->smallmessage = $message->subject;
        $message->notification = 1;
        $message->contexturl = $a->url;
        $message->contexturlname = $a->name;
        $message->courseid = $cm->course;
        message_send($message);
    }

    /**
     * Makes sure that a user has the one submission of a shared board, outside any transaction
     *
     * On a shared board each user has one submission, number 1, which holds the counts of their participation. It
     * is created before the transaction of the first change, so that a unique index never fails inside it.
     *
     * @param \cm_info $cm
     * @param int $userid
     */
    public static function prepare_shared(\cm_info $cm, int $userid): void {
        global $DB;
        if (!$DB->record_exists('miniapp_submission', ['miniappid' => $cm->instance, 'userid' => $userid])) {
            self::create_shared($cm, $userid);
        }
    }

    /**
     * Creates the one submission of a user on a shared board, in progress, unless another request has just created it
     *
     * @param \cm_info $cm
     * @param int $userid
     */
    public static function create_shared(\cm_info $cm, int $userid): void {
        global $DB;
        $now = time();
        try {
            $DB->insert_record('miniapp_submission', [
                'miniappid' => $cm->instance,
                'userid' => $userid,
                'attempt' => 1,
                'status' => constants::SUBMISSION_STATUS_INPROGRESS,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        } catch (\dml_write_exception $e) {
            // The unique index refused it: another request created the submission.
            return;
        }
    }

    /**
     * Locks the one submission of a user on a shared board until the commit of the caller's transaction
     *
     * Called inside the transaction of boards::change(), after the board's row, always in this order.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return \stdClass|null the record from the miniapp_submission table, null if the user has none
     */
    public static function lock_shared(\cm_info $cm, int $userid): ?\stdClass {
        global $DB;
        $params = ['miniappid' => $cm->instance, 'userid' => $userid, 'attempt' => 1];
        $DB->execute(
            'UPDATE {miniapp_submission} SET timemodified = :now
              WHERE miniappid = :miniappid AND userid = :userid AND attempt = :attempt',
            $params + ['now' => time()]
        );
        return $DB->get_record('miniapp_submission', $params) ?: null;
    }

    /**
     * Saves the data of the one submission of a user on a shared board, inside the transaction that locked it
     *
     * @param \stdClass $submission as lock_shared() returned it
     * @param mixed $data data of the backend that JSON can encode
     * @param bool $finish finishes a submission in progress, for the first write of a participant; then call
     *     finished_shared() after the commit
     * @param bool $needsgrading for a submission that $finish finishes
     * @return \stdClass the updated record
     */
    public static function save_shared(\stdClass $submission, mixed $data, bool $finish, bool $needsgrading): \stdClass {
        global $DB;
        $submission = clone $submission;
        $submission->data = self::encode($data);
        $submission->timemodified = time();
        if ($finish && $submission->status === constants::SUBMISSION_STATUS_INPROGRESS) {
            $submission->status = constants::SUBMISSION_STATUS_FINISHED;
            $submission->timefinished = $submission->timemodified;
            $submission->needsgrading = (int)$needsgrading;
        }
        $DB->update_record('miniapp_submission', $submission);
        return $submission;
    }

    /**
     * After the commit of the write that finished a shared submission: the event, the gradebook and the completion
     *
     * @param \cm_info $cm
     * @param \stdClass $submission as save_shared() returned it
     */
    public static function finished_shared(\cm_info $cm, \stdClass $submission): void {
        event\submission_finished::create_from_submission($submission, $cm)->trigger();
        self::update_user_state($cm, (int)$submission->userid, COMPLETION_COMPLETE);
    }

    /**
     * Runs a change of an attempt with its lock held, on the attempt as it is stored
     *
     * @param int $attemptid
     * @param callable $callback receives the record from the miniapp_submission table and returns it updated
     * @return \stdClass what the callback returns
     * @throws \moodle_exception attemptlocked if the lock is not released in time
     */
    protected static function with_lock(int $attemptid, callable $callback): \stdClass {
        global $DB;
        $lock = \core\lock\lock_config::get_lock_factory('mod_miniapp')->get_lock('attempt' . $attemptid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('attemptlocked', 'mod_miniapp');
        }
        try {
            return $callback($DB->get_record('miniapp_submission', ['id' => $attemptid], '*', MUST_EXIST));
        } finally {
            $lock->release();
        }
    }

    /**
     * Updates the gradebook and the completion of a user after a change of an attempt, or after an import
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param int|null $completionresult the possible completion state, null to leave the completion
     */
    public static function update_user_state(\cm_info $cm, int $userid, ?int $completionresult): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/miniapp/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST);
        $miniapp->cmidnumber = $cm->idnumber;
        miniapp_update_grades($miniapp, $userid);
        if ($completionresult === null || empty($miniapp->completionsubmit)) {
            return;
        }
        $completion = new \completion_info($cm->get_course());
        if ($completion->is_enabled($cm) == COMPLETION_TRACKING_AUTOMATIC) {
            $completion->update_state($cm, $completionresult, $userid);
        }
    }

    /**
     * The attempt as the app receives it
     *
     * @param \stdClass $attempt record from the miniapp_submission table
     * @return array with id, attempt, status, data (decoded), rawgrade, timecreated, timemodified, timefinished,
     *     needsgrading (bool) and timegraded
     */
    public static function export(\stdClass $attempt): array {
        return [
            'id' => (int)$attempt->id,
            'attempt' => (int)$attempt->attempt,
            'status' => $attempt->status,
            'data' => self::decode($attempt->data),
            'rawgrade' => $attempt->rawgrade === null ? null : (float)$attempt->rawgrade,
            'timecreated' => (int)$attempt->timecreated,
            'timemodified' => (int)$attempt->timemodified,
            'timefinished' => (int)$attempt->timefinished,
            'needsgrading' => !empty($attempt->needsgrading),
            'timegraded' => (int)$attempt->timegraded,
        ];
    }

    /**
     * Decoded data of an attempt
     *
     * @param string|null $data the data field of the record
     * @return mixed with arrays for objects
     */
    public static function decode(?string $data): mixed {
        return $data === null || $data === '' ? null : json_decode($data, true);
    }

    /**
     * Encodes the data of an attempt
     *
     * @param mixed $data
     * @return string|null
     */
    protected static function encode(mixed $data): ?string {
        if ($data === null) {
            return null;
        }
        $json = json_encode($data);
        if ($json === false) {
            throw new \coding_exception('JSON cannot encode the data of the attempt');
        }
        return $json;
    }

    /**
     * SQL of the active participants that the current user can see, following the group mode
     *
     * @param \cm_info $cm
     * @param int|null $groupid the group of the page, 0 for every group that the user can see in the activity; null
     *     for the group selected in the session
     * @return array|null [$sql, $params] that selects the user ids, null if the user can see nobody
     */
    protected static function get_participants_sql(\cm_info $cm, ?int $groupid = null): ?array {
        $separate = groups_get_activity_groupmode($cm) == SEPARATEGROUPS;
        $allgroups = !$separate || has_capability('moodle/site:accessallgroups', $cm->context);
        if ($groupid === null) {
            $groupid = (int)groups_get_activity_group($cm, true);
            if (!$groupid && !$allgroups) {
                return null;
            }
        } else if (!$groupid && !$allgroups) {
            $groupid = array_keys(groups_get_activity_allowed_groups($cm));
            if (!$groupid) {
                return null;
            }
        }
        return get_enrolled_sql($cm->context, 'mod/miniapp:submit', $groupid, true);
    }

    /**
     * Number of the active participants that the current user can see, following the group mode
     *
     * @param \cm_info $cm
     * @return int
     */
    public static function count_participants(\cm_info $cm): int {
        global $DB;
        if (!$users = self::get_participants_sql($cm)) {
            return 0;
        }
        [$sql, $params] = $users;
        return $DB->count_records_sql("SELECT COUNT(1) FROM ($sql) eu", $params);
    }

    /**
     * Number of the attempts that need grading, of the active participants that the current user can see
     *
     * The attempts of a user whom a teacher gave a grade, released or not, do not count: that grade replaces theirs.
     *
     * @param \cm_info $cm
     * @return int
     */
    public static function count_needs_grading(\cm_info $cm): int {
        global $DB;
        if (!$users = self::get_participants_sql($cm)) {
            return 0;
        }
        [$sql, $params] = $users;
        return $DB->count_records_sql(
            "SELECT COUNT(1) FROM {miniapp_submission} a JOIN ($sql) eu ON eu.id = a.userid
              WHERE a.miniappid = :miniappid AND a.needsgrading > 0
                    AND NOT EXISTS (SELECT 1 FROM {miniapp_grade} g
                                     WHERE g.miniappid = a.miniappid AND g.userid = a.userid AND g.grade IS NOT NULL)",
            $params + ['miniappid' => $cm->instance]
        );
    }

    /**
     * The active participants that the current user can see, following the group mode, with their grades
     *
     * @param \cm_info $cm
     * @return array[] each with userid and fullname, and from the record of the grade that a teacher gave: grade (in
     *     points, also a draft), feedback, released, graderdata (null for a user who cannot grade), studentdata (each an
     *     object or null), grader (full name) and timegraded (null without a grade or comment), and timemodified; the
     *     values are null or false without a record; then finalgrade (the grade in the gradebook in points, or null) and
     *     overridden (true when the grade is overridden or locked in the gradebook); sorted by name
     * @param int|null $groupid the group of the page, 0 for every group that the user can see in the activity; null
     *     for the group selected in the session
     */
    public static function get_participants(\cm_info $cm, ?int $groupid = null): array {
        global $DB;
        if (!$users = self::get_participants_sql($cm, $groupid)) {
            return [];
        }
        [$sql, $params] = $users;
        [$sort, $sortparams] = users_order_by_sql('u');
        $namefields = implode(', ', array_map(fn($field) => "u.$field", \core_user\fields::get_name_fields()));
        $records = $DB->get_records_sql(
            "SELECT u.id, $namefields FROM {user} u JOIN ($sql) eu ON eu.id = u.id ORDER BY $sort",
            $params + $sortparams
        );
        $grades = grades::get($cm->instance);
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance], 'id, course, grade', MUST_EXIST);
        $gradebook = grades::get_gradebook($miniapp, array_keys($records));
        $graderids = array_diff(array_unique(array_column($grades, 'graderid')), array_keys($records), [0]);
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        $graders = $records + ($graderids ? $DB->get_records_list('user', 'id', $graderids, '', $fields) : []);
        $viewfullnames = has_capability('moodle/site:viewfullnames', $cm->context);
        $cangrade = has_capability('mod/miniapp:grade', $cm->context);
        $participants = [];
        foreach ($records as $id => $user) {
            $grade = $grades[$id] ?? null;
            $participants[] = [
                'userid' => (int)$id,
                'fullname' => fullname($user, $viewfullnames),
                'grade' => isset($grade->grade) ? grades::to_points($miniapp, (float)$grade->grade) : null,
                'feedback' => $grade->feedback ?? null,
                'released' => !empty($grade->released),
                'graderdata' => $cangrade ? grades::decode_data($grade->graderdata ?? null) : null,
                'studentdata' => grades::decode_data($grade->studentdata ?? null),
                'grader' => isset($graders[$grade->graderid ?? 0]) ? fullname($graders[$grade->graderid], $viewfullnames) : null,
                'timegraded' => empty($grade->timegraded) ? null : (int)$grade->timegraded,
                'timemodified' => $grade ? (int)$grade->timemodified : null,
                'finalgrade' => $gradebook[$id]['grade'] ?? null,
                'overridden' => $gradebook[$id]['overridden'] ?? false,
            ];
        }
        return $participants;
    }

    /**
     * Whether a user is an active participant that the current user can see in some group, for grading
     *
     * Unlike the teacher view, this does not follow the group selected above the frame: with separate groups, the
     * user must be in one of the groups of the current user, unless the current user can access all groups.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return bool
     */
    public static function can_see_participant(\cm_info $cm, int $userid): bool {
        global $DB;
        [$sql, $params] = get_enrolled_sql($cm->context, 'mod/miniapp:submit', 0, true);
        $params['participantid'] = $userid;
        if (!$DB->record_exists_sql("SELECT 1 FROM ($sql) eu WHERE eu.id = :participantid", $params)) {
            return false;
        }
        if (groups_get_activity_groupmode($cm) != SEPARATEGROUPS || has_capability('moodle/site:accessallgroups', $cm->context)) {
            return true;
        }
        $allowed = array_keys(groups_get_activity_allowed_groups($cm));
        $member = array_keys(groups_get_all_groups($cm->course, $userid, $cm->groupingid));
        return (bool)array_intersect($allowed, $member);
    }

    /**
     * An attempt of a user by its number
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param int $attempt the attempt number
     * @return \stdClass|null record from the miniapp_submission table
     */
    public static function get_attempt(\cm_info $cm, int $userid, int $attempt): ?\stdClass {
        global $DB;
        $params = ['miniappid' => $cm->instance, 'userid' => $userid, 'attempt' => $attempt];
        return $DB->get_record('miniapp_submission', $params) ?: null;
    }

    /**
     * Attempts of the active participants that the current user can see, following the group mode
     *
     * Every attempt that needs grading is included, whatever $which selects.
     *
     * @param \cm_info $cm
     * @param string $which constants::ATTEMPTS_LAST (the last finished attempt of each user and the attempt in
     *     progress), constants::ATTEMPTS_BEST (the finished attempt with the highest score, the later one of equal
     *     scores, of those that do not need grading) or constants::ATTEMPTS_ALL
     * @return array[] each as export_for_teacher() returns it, by user and attempt number
     */
    public static function get_for_teacher(\cm_info $cm, string $which): array {
        global $DB;
        if (!$users = self::get_participants_sql($cm)) {
            return [];
        }
        [$sql, $params] = $users;
        $records = $DB->get_records_sql(
            "SELECT a.* FROM {miniapp_submission} a JOIN ($sql) eu ON eu.id = a.userid
              WHERE a.miniappid = :miniappid ORDER BY a.userid, a.attempt",
            $params + ['miniappid' => $cm->instance]
        );
        $byuser = [];
        foreach ($records as $record) {
            $byuser[$record->userid][] = $record;
        }

        $selected = [];
        foreach ($byuser as $attempts) {
            $finished = array_values(array_filter($attempts, fn($a) => $a->status === constants::SUBMISSION_STATUS_FINISHED));
            $ids = [];
            if ($which === constants::ATTEMPTS_ALL) {
                $ids = array_column($attempts, 'id');
            } else if ($which === constants::ATTEMPTS_BEST) {
                $best = null;
                foreach ($finished as $attempt) {
                    if (!(int)$attempt->needsgrading && (!$best || (float)$attempt->rawgrade >= (float)$best->rawgrade)) {
                        $best = $attempt;
                    }
                }
                $ids = $best ? [$best->id] : [];
            } else {
                $last = end($attempts);
                $ids = $finished ? [end($finished)->id] : [];
                $ids = array_merge($ids, $last->status === constants::SUBMISSION_STATUS_INPROGRESS ? [$last->id] : []);
            }
            foreach ($attempts as $attempt) {
                if (in_array($attempt->id, $ids) || (int)$attempt->needsgrading) {
                    $selected[] = $attempt;
                }
            }
        }
        return self::export_for_teacher($cm, $selected);
    }

    /**
     * Attempts as the teacher view receives them
     *
     * @param \cm_info $cm
     * @param \stdClass[] $records records from the miniapp_submission table
     * @return array[] each as export() returns it, with userid, fullname, feedback (the comment of the teacher, or
     *     null) and grader (the full name of the last user who graded it, or null)
     */
    public static function export_for_teacher(\cm_info $cm, array $records): array {
        global $DB;
        $userids = array_unique(array_merge(
            array_column($records, 'userid'),
            array_filter(array_column($records, 'graderid'))
        ));
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        $names = $userids ? $DB->get_records_list('user', 'id', $userids, '', $fields) : [];
        $viewfullnames = has_capability('moodle/site:viewfullnames', $cm->context);
        return array_values(array_map(fn($attempt) => [
            'userid' => (int)$attempt->userid,
            'fullname' => fullname($names[$attempt->userid], $viewfullnames),
            'feedback' => $attempt->feedback,
            'grader' => isset($names[$attempt->graderid]) ? fullname($names[$attempt->graderid], $viewfullnames) : null,
        ] + self::export($attempt), $records));
    }

    /**
     * The last finished attempt of each active participant that the current user can see, following the group mode
     *
     * @param \cm_info $cm
     * @return array[] userid => the attempt as export() returns it
     */
    public static function get_last_finished(\cm_info $cm): array {
        global $DB;
        if (!$users = self::get_participants_sql($cm)) {
            return [];
        }
        [$sql, $params] = $users;
        $records = $DB->get_records_sql(
            "SELECT a.* FROM {miniapp_submission} a
               JOIN ($sql) eu ON eu.id = a.userid
               JOIN (SELECT userid, MAX(attempt) AS attempt FROM {miniapp_submission}
                      WHERE miniappid = :lastminiappid AND status = :finished GROUP BY userid) l
                    ON l.userid = a.userid AND l.attempt = a.attempt
              WHERE a.miniappid = :miniappid",
            $params + [
                'miniappid' => $cm->instance,
                'lastminiappid' => $cm->instance,
                'finished' => constants::SUBMISSION_STATUS_FINISHED,
            ]
        );
        $last = [];
        foreach ($records as $record) {
            $last[(int)$record->userid] = self::export($record);
        }
        return $last;
    }

    /**
     * Gradebook grades of the users: the grades that teachers gave, or else from the scores of the finished attempts
     *
     * @param \stdClass $miniapp record from the miniapp table
     * @param int $userid only this user, 0 for all users
     * @return \stdClass[] userid => grade with userid, rawgrade, feedback and feedbackformat, datesubmitted for users with
     *     finished attempts, and usermodified and dategraded when a teacher graded; for the users with a grade from a
     *     teacher or with finished attempts; empty unless graded in points
     */
    public static function get_user_grades(\stdClass $miniapp, int $userid = 0): array {
        if ((int)($miniapp->grade ?? 0) <= 0) {
            return [];
        }
        $grades = self::get_attempt_grades($miniapp, $userid);
        foreach (grades::get($miniapp->id, $userid ? [$userid] : null) as $id => $record) {
            if (empty($record->released) || $record->grade === null) {
                continue;
            }
            $submitted = isset($grades[$id]->datesubmitted) ? ['datesubmitted' => $grades[$id]->datesubmitted] : [];
            $grades[$id] = (object)([
                'userid' => $id,
                'rawgrade' => grades::to_points($miniapp, (float)$record->grade),
                'feedback' => $record->feedback,
                'usermodified' => (int)$record->graderid,
                'dategraded' => (int)$record->timegraded,
            ] + $submitted);
        }
        foreach ($grades as $grade) {
            $grade->feedback = $grade->feedback ?? null;
            $grade->feedbackformat = FORMAT_PLAIN;
        }
        return $grades;
    }

    /**
     * Gradebook grades of the users from the scores of their finished attempts
     *
     * @param \stdClass $miniapp record from the miniapp table, graded in points
     * @param int $userid only this user, 0 for all users
     * @return \stdClass[] userid => grade with userid, rawgrade (null if no finished attempt has a score) and
     *     datesubmitted, and usermodified and dategraded from the scored attempt that a teacher graded last, for the
     *     users with finished attempts
     */
    public static function get_attempt_grades(\stdClass $miniapp, int $userid = 0): array {
        global $DB;
        $params = ['miniappid' => $miniapp->id, 'status' => constants::SUBMISSION_STATUS_FINISHED];
        $where = 'miniappid = :miniappid AND status = :status';
        if ($userid) {
            $where .= ' AND userid = :userid';
            $params['userid'] = $userid;
        }
        $fields = 'id, userid, attempt, rawgrade, timefinished, graderid, timegraded';
        $records = $DB->get_records_select('miniapp_submission', $where, $params, 'userid, attempt', $fields);
        $byuser = [];
        foreach ($records as $record) {
            $byuser[$record->userid][] = $record;
        }

        $method = backend::create($miniapp)->get_grade_method();
        $grades = [];
        foreach ($byuser as $id => $attempts) {
            $scored = array_values(array_filter($attempts, fn($a) => $a->rawgrade !== null));
            $score = $scored ? self::aggregate_scores(array_map(fn($a) => (float)$a->rawgrade, $scored), $method) : null;
            $grades[$id] = (object)[
                'userid' => $id,
                'rawgrade' => $score === null ? null : $score * $miniapp->grade,
                'datesubmitted' => (int)end($attempts)->timefinished,
            ];
            $graded = array_filter($scored, fn($a) => (int)$a->timegraded > 0);
            if ($graded) {
                usort($graded, fn($a, $b) => (int)$a->timegraded <=> (int)$b->timegraded);
                $grades[$id]->usermodified = (int)end($graded)->graderid;
                $grades[$id]->dategraded = (int)end($graded)->timegraded;
            }
        }
        return $grades;
    }

    /**
     * The score that counts from the scores of a user's finished attempts
     *
     * @param float[] $scores scores from 0 to 1, by attempt number, at least one
     * @param string $method constants::GRADE_HIGHEST, GRADE_LAST, GRADE_FIRST or GRADE_AVERAGE
     * @return float
     */
    public static function aggregate_scores(array $scores, string $method): float {
        return match ($method) {
            constants::GRADE_FIRST => reset($scores),
            constants::GRADE_LAST => end($scores),
            constants::GRADE_AVERAGE => array_sum($scores) / count($scores),
            default => max($scores),
        };
    }
}
