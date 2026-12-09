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
 * Grades that teachers give to users, with or without submissions
 *
 * A user has one record in an activity, with a grade, the comment of the teacher, and two JSON objects of the app: the
 * data that only graders get and the data that the student gets too. The grade is a fraction of the maximum grade, so
 * a change of the maximum grade applies to it. A new grade is a draft; once it is released, it replaces in the
 * gradebook the grade that the submissions of the user give, with the comment as the feedback. A record without a
 * grade, a comment or data is deleted.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grades {
    /** @var int Decimals of the stored grade */
    protected const DECIMALS = 7;

    /** @var int Seconds to wait for the lock of the grades of an activity */
    protected const LOCK_TIMEOUT = 5;

    /** @var int Largest size of each data field, in bytes of JSON */
    public const DATA_MAX_BYTES = 16384;

    /** @var string[] Fields with the JSON objects of the app */
    protected const DATA_FIELDS = ['graderdata', 'studentdata'];

    /** @var int Largest number of characters of a comment */
    public const COMMENT_LIMIT = 5000;

    /**
     * The grades that teachers gave in an activity
     *
     * @param int $miniappid
     * @param int[]|null $userids only the grades of these users, null for all
     * @return \stdClass[] userid => record from the miniapp_grade table
     */
    public static function get(int $miniappid, ?array $userids = null): array {
        global $DB;
        if ($userids === []) {
            return [];
        }
        $where = 'miniappid = :miniappid';
        $params = ['miniappid' => $miniappid];
        if ($userids !== null) {
            [$usersql, $userparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            $where .= " AND userid $usersql";
            $params += $userparams;
        }
        $grades = [];
        foreach ($DB->get_records_select('miniapp_grade', $where, $params, 'userid') as $record) {
            $grades[(int)$record->userid] = $record;
        }
        return $grades;
    }

    /**
     * Changes the grades of participants, all or none
     *
     * Each entry is a patch of the record of one user: a key that is left out keeps its value, and null clears it. The
     * data merge at the top level: each key replaces that key of the stored object, and a key with null removes it.
     *
     * The current user needs the capability to grade, and each user must be an active participant that the current
     * user can see, see submissions::can_see_participant(). The records are read and written with the lock of the
     * activity held. Each record that changes triggers an event; the gradebook is updated when a released grade
     * changes, and the student gets a notification from an ad hoc task when a grade becomes visible or a visible grade
     * or its comment changes.
     *
     * @param \cm_info $cm
     * @param array[] $entries each with userid, and any of grade (a fraction from 0 to 1, or null), feedback (the
     *     comment of the teacher, plain text or null), graderdata and studentdata (array or null) and released (bool)
     * @return array userid => record from the miniapp_grade table, or null if the user has no record
     * @throws \moodle_exception gradeunknownuser if a user is not a participant that the current user can see,
     *     gradereleasenograde if an entry releases a grade that the user does not have, gradedatatoolarge if a data
     *     field is larger than DATA_MAX_BYTES, gradelocked if another save holds the lock for too long
     */
    public static function save(\cm_info $cm, array $entries): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/miniapp/lib.php');
        require_capability('mod/miniapp:grade', $cm->context);
        $userids = array_map(fn($entry) => (int)$entry['userid'], $entries);
        if (count(array_unique($userids)) !== count($userids)) {
            throw new \coding_exception('Each user can have one grade only');
        }
        foreach ($entries as $entry) {
            $grade = $entry['grade'] ?? null;
            if ($grade !== null && (!is_numeric($grade) || $grade < 0 || $grade > 1)) {
                throw new \coding_exception('A grade is a fraction from 0 to 1, or null');
            }
            foreach (self::DATA_FIELDS as $field) {
                if (isset($entry[$field]) && !is_array($entry[$field])) {
                    throw new \coding_exception('The data of the app are an array or null');
                }
            }
            if (!submissions::can_see_participant($cm, (int)$entry['userid'])) {
                throw new \moodle_exception('gradeunknownuser', 'mod_miniapp', '', (int)$entry['userid']);
            }
        }

        $lock = \core\lock\lock_config::get_lock_factory('mod_miniapp')->get_lock('grades' . $cm->instance, static::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('gradelocked', 'mod_miniapp');
        }
        try {
            $changes = self::write($cm->instance, $entries);
        } finally {
            $lock->release();
        }

        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST);
        $miniapp->cmidnumber = $cm->idnumber;
        $notify = [];
        foreach ($changes as $userid => [$before, $after]) {
            event\grade_updated::create_from_grade($after ?? $before, $cm, $after === null)->trigger();
            $wasvisible = !empty($before->released);
            $visible = !empty($after->released);
            $graded = self::graded($before) !== self::graded($after);
            if ($wasvisible !== $visible || ($visible && $graded)) {
                miniapp_update_grades($miniapp, $userid);
            }
            if ($visible && (!$wasvisible || $graded)) {
                $notify[] = $userid;
            }
        }
        if ($notify) {
            task\send_grade_messages::queue($cm, $notify);
        }
        $saved = self::get($cm->instance, $userids);
        return array_map(fn($userid) => $saved[$userid] ?? null, array_combine($userids, $userids));
    }

    /**
     * Applies the entries to the records in one transaction, with the lock of the activity held
     *
     * @param int $miniappid
     * @param array[] $entries see save()
     * @return array userid => [record before or null, record after or null], for the records that change
     */
    protected static function write(int $miniappid, array $entries): array {
        global $DB, $USER;
        $old = self::get($miniappid, array_map(fn($entry) => (int)$entry['userid'], $entries));
        $changes = [];
        foreach ($entries as $entry) {
            $userid = (int)$entry['userid'];
            $before = $old[$userid] ?? null;
            $after = self::patch($miniappid, $before, $entry);
            if ($after === null && $before === null) {
                continue;
            }
            if ($after !== null && $before !== null) {
                $after->id = $before->id;
                $samegrade = self::graded($before) === self::graded($after);
                if ($samegrade) {
                    $after->graderid = $before->graderid;
                    $after->timegraded = $before->timegraded;
                }
                $samedata = $after->graderdata === $before->graderdata && $after->studentdata === $before->studentdata;
                if ($samegrade && $samedata && $after->released == $before->released) {
                    continue;
                }
            }
            if ($after !== null && $after->graderid === null) {
                $graded = $after->grade !== null || $after->feedback !== null;
                $after->graderid = $graded ? $USER->id : 0;
                $after->timegraded = $graded ? time() : 0;
            }
            $changes[$userid] = [$before, $after];
        }

        $transaction = $DB->start_delegated_transaction();
        foreach ($changes as [$before, $after]) {
            if ($after === null) {
                $DB->delete_records('miniapp_grade', ['id' => $before->id]);
            } else if ($before !== null) {
                $DB->update_record('miniapp_grade', $after);
            } else {
                $after->id = $DB->insert_record('miniapp_grade', $after);
            }
        }
        $transaction->allow_commit();
        return $changes;
    }

    /**
     * The record of a user after an entry
     *
     * @param int $miniappid
     * @param \stdClass|null $record the stored record
     * @param array $entry see save()
     * @return \stdClass|null the record without id, and with graderid and timegraded null, or null if nothing is left
     * @throws \moodle_exception gradereleasenograde, gradedatatoolarge
     */
    protected static function patch(int $miniappid, ?\stdClass $record, array $entry): ?\stdClass {
        $userid = (int)$entry['userid'];
        $grade = array_key_exists('grade', $entry) ? $entry['grade'] : ($record->grade ?? null);
        $new = (object)[
            'miniappid' => $miniappid,
            'userid' => $userid,
            'grade' => $grade === null ? null : round((float)$grade, self::DECIMALS),
            'feedback' => array_key_exists('feedback', $entry) ? $entry['feedback'] : ($record->feedback ?? null),
            'released' => 0,
            'graderdata' => null,
            'studentdata' => null,
            'graderid' => null,
            'timegraded' => null,
            'timemodified' => time(),
        ];
        foreach (self::DATA_FIELDS as $field) {
            $new->$field = self::merge($record->$field ?? null, $entry, $field);
        }
        $released = array_key_exists('released', $entry) ? (bool)$entry['released'] : !empty($record->released);
        if ($released && $new->grade === null) {
            if (!empty($entry['released'])) {
                throw new \moodle_exception('gradereleasenograde', 'mod_miniapp', '', $userid);
            }
            $released = false;
        }
        $new->released = (int)$released;
        if ($new->grade === null && $new->feedback === null && $new->graderdata === null && $new->studentdata === null) {
            return null;
        }
        return $new;
    }

    /**
     * Merges the data of an entry into a stored JSON object
     *
     * @param string|null $json the stored object
     * @param array $entry see save()
     * @param string $field graderdata or studentdata
     * @return string|null the JSON object, or null when it has no keys
     * @throws \moodle_exception gradedatatoolarge
     */
    protected static function merge(?string $json, array $entry, string $field): ?string {
        if (!array_key_exists($field, $entry)) {
            return $json;
        }
        if ($entry[$field] === null) {
            return null;
        }
        $data = $json === null ? [] : json_decode($json, true);
        foreach ($entry[$field] as $key => $value) {
            if ($value === null) {
                unset($data[$key]);
            } else {
                $data[$key] = $value;
            }
        }
        if (!$data) {
            return null;
        }
        $json = json_encode((object)$data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \coding_exception('JSON cannot encode the data of the app');
        }
        if (strlen($json) > self::DATA_MAX_BYTES) {
            throw new \moodle_exception('gradedatatoolarge', 'mod_miniapp', '', self::DATA_MAX_BYTES);
        }
        return $json;
    }

    /**
     * The grade and the comment of a record, to compare records
     *
     * @param \stdClass|null $record
     * @return array [grade rounded, or null; comment, or null]
     */
    protected static function graded(?\stdClass $record): array {
        if ($record === null || $record->grade === null) {
            return [null, $record->feedback ?? null];
        }
        return [round((float)$record->grade, self::DECIMALS), $record->feedback];
    }

    /**
     * The call "setgrades" of the app: changes the grades that teachers give, as save() does
     *
     * Each backend calls it from its teacher view and returns its own list of students.
     *
     * @param \cm_info $cm
     * @param \stdClass $miniapp record from the miniapp table
     * @param mixed $data the data of the call, {"grades": [...]}: each entry has userid and any of grade (in points, or
     *     null), comment (plain text, or null), graderdata and studentdata (an object, or null) and released (bool)
     * @throws \moodle_exception invalidgradesdata, gradeoutofrange, gradenotpoints, gradecomment, gradedatainvalid,
     *     and the errors of save()
     */
    public static function handle_call(\cm_info $cm, \stdClass $miniapp, mixed $data): void {
        require_capability('mod/miniapp:grade', $cm->context);
        $keys = ['userid', 'grade', 'comment', 'graderdata', 'studentdata', 'released'];
        $entries = is_array($data) && array_keys($data) === ['grades'] ? $data['grades'] : null;
        $valid = is_array($entries) && $entries && array_is_list($entries);
        foreach ($valid ? $entries : [] as $entry) {
            $valid = $valid && is_array($entry) && is_int($entry['userid'] ?? null) && count($entry) > 1
                && !array_diff(array_keys($entry), $keys)
                && (!array_key_exists('released', $entry) || is_bool($entry['released']));
        }
        if (!$valid || count(array_unique(array_column($entries, 'userid'))) !== count($entries)) {
            throw new \moodle_exception('invalidgradesdata', 'mod_miniapp');
        }

        $grades = [];
        foreach ($entries as $entry) {
            $grade = array_intersect_key($entry, array_flip(['userid', 'released']));
            if (array_key_exists('grade', $entry)) {
                $grade['grade'] = $entry['grade'] === null ? null : self::from_points($miniapp, $entry['grade']);
            }
            if (array_key_exists('comment', $entry)) {
                $grade['feedback'] = self::clean_comment($entry['comment']);
            }
            foreach (self::DATA_FIELDS as $field) {
                if (!array_key_exists($field, $entry)) {
                    continue;
                }
                $value = $entry[$field];
                if ($value !== null && (!is_array($value) || ($value && array_is_list($value)))) {
                    throw new \moodle_exception('gradedatainvalid', 'mod_miniapp');
                }
                $grade[$field] = $value;
            }
            $grades[] = $grade;
        }
        self::save($cm, $grades);
    }

    /**
     * The instructions for the app on the call "setgrades", which each backend that has it includes
     *
     * Without the return value of the call and the keys of the views, which each backend describes.
     *
     * @return string Markdown
     */
    public static function get_instructions(): string {
        return <<<'MD'
- `miniapp.call("setgrades", {"grades": [{"userid": 7, "grade": 8.5, "comment": "Well done", "graderdata":
  {"marker12": {"criteria": [3, 2]}}, "studentdata": {"rubric": [3, 2]}, "released": true}]})` changes the grades that
  teachers give. Each entry changes the record of one student: it has `userid` and any of the other keys. A key left
  out keeps its value, and null clears it. `grade` is in points from 0 to `maxgrade`; `comment` is plain text of at
  most 5000 characters. Students left out keep their records. The entries are saved all or none: one wrong entry fails
  the call with a message.
- A new grade is a draft: the student does not see it, and it does not go to the gradebook. `"released": true`
  releases it: the grade goes to the gradebook, with the comment as the feedback, and the student gets a notification.
  `"released": false` takes the release back. A change of a released grade or of its comment goes to the gradebook,
  and the student gets a notification again. Clearing the grade takes its release back. The comment reaches the
  student only with a released grade.
- Send `"released": true` only for students with a grade: one entry without a grade fails the whole call. To release
  the grades of a group, send `{"userid": 7, "released": true}` for each of its students who have a grade; that
  changes nothing else.
- The gradebook has the last word. When a teacher overrides or locks a student's grade in the gradebook, the grades
  of the activity no longer change the grade that counts: a grade that the app saves or releases is stored, and counts
  once the override is removed, but the student gets no notification. When the grade is hidden in the gradebook, the
  student sees neither the grade nor the comment in the app, and gets no notification.
- `graderdata` and `studentdata` are JSON objects for the app's own grading, such as rubrics, the marks of several
  markers or blind marking among them. Only graders get `graderdata`. The student gets `studentdata` at once, released
  or not: keep the marks that wait for the release in `graderdata`, and write them to `studentdata` in the entry that
  releases. Each key of an object sent replaces that key of the stored object, a key with null removes it, and the
  other keys stay; null for the whole field clears it. Keep each marker's marks under a key of their own, so that two
  markers never overwrite each other. Each field is at most 16 KB of JSON. Inside the data, an empty object comes back
  as an empty list `[]`, and an object with the keys "0", "1", … as a list: copy an object that you read into a new
  one, for example `Object.assign({}, data.marks)`, before you add keys to it.
- Every grader who can see a student can read and change both fields of that student through the JavaScript of the
  page, whatever the app shows or allows, and the student can read `studentdata`. The stored grader is only the last
  one who changed the grade or the comment. Use the fields among trusted teachers: they do not give the separation of
  blind marking and marking allocation in the assignment activity.
- Show the data, like the answers, as text (`textContent`), never as HTML: a grader wrote it.
- A backup and restore into another course or site does not change the user ids inside the data: store names with
  them if the app needs them after a restore.
MD;
    }

    /**
     * A comment of the app: trimmed, and null when empty
     *
     * @param mixed $comment
     * @return string|null
     * @throws \moodle_exception gradecomment if the comment is not text of at most COMMENT_LIMIT characters, or null
     */
    protected static function clean_comment(mixed $comment): ?string {
        if ($comment !== null && (!is_string($comment) || \core_text::strlen($comment) > self::COMMENT_LIMIT)) {
            throw new \moodle_exception('gradecomment', 'mod_miniapp', '', self::COMMENT_LIMIT);
        }
        $comment = $comment === null ? '' : trim($comment);
        return $comment === '' ? null : $comment;
    }

    /**
     * The part of the record of a user that the user sees
     *
     * The data for the student always, and the grade, the comment and the time of the grade once the grade is
     * released. The student view of each backend and the privacy export use it.
     *
     * @param \stdClass $record from the miniapp_grade table
     * @param bool $withgrade false to leave out the grade and the comment even when they are released
     * @return array|null with grade (a fraction), feedback, timegraded and studentdata (an object), each null when the
     *     user does not see it; null when the user sees nothing
     */
    public static function get_student_part(\stdClass $record, bool $withgrade = true): ?array {
        $released = $withgrade && !empty($record->released) && $record->grade !== null;
        $part = [
            'grade' => $released ? (float)$record->grade : null,
            'feedback' => $released ? $record->feedback : null,
            'timegraded' => $released ? (int)$record->timegraded : null,
            'studentdata' => self::decode_data($record->studentdata),
        ];
        return array_filter($part, fn($value) => $value !== null) ? $part : null;
    }

    /**
     * What the student view of a backend shows of the grade of a user
     *
     * The gradebook has the last word: when the grade of the user is overridden or locked there, the grade and the
     * comment come from the gradebook, and when it is hidden there, the view gets neither.
     *
     * @param \stdClass $miniapp record from the miniapp table
     * @param int $userid
     * @param bool $withgrade false to leave out the grade and the comment, as when the review shows nothing
     * @return array|null with grade (in points, or null), maxgrade (0 when the activity is not graded in points),
     *     comment, studentdata (an object or null), see get_student_part(), and overridden (true when the grade and the
     *     comment come from the gradebook); null when the user sees nothing
     */
    public static function export_for_student(\stdClass $miniapp, int $userid, bool $withgrade = true): ?array {
        $record = self::get($miniapp->id, [$userid])[$userid] ?? null;
        $gradebook = self::get_gradebook($miniapp, [$userid])[$userid] ?? null;
        $withgrade = $withgrade && empty($gradebook['hidden']);
        $overridden = $withgrade && !empty($gradebook['overridden']);
        $part = $record ? self::get_student_part($record, $withgrade && !$overridden) : null;
        $export = [
            'grade' => $overridden ? $gradebook['grade'] : self::to_points($miniapp, $part['grade'] ?? null),
            'maxgrade' => max(0, (int)$miniapp->grade),
            'comment' => $overridden ? $gradebook['feedback'] : ($part['feedback'] ?? null),
            'studentdata' => $part['studentdata'] ?? null,
            'overridden' => $overridden,
        ];
        if ($export['grade'] === null && $export['comment'] === null && $export['studentdata'] === null) {
            return null;
        }
        return $export;
    }

    /**
     * The grades of users in the gradebook
     *
     * @param \stdClass $miniapp record from the miniapp table
     * @param int[] $userids
     * @return array[] userid => grade (in points, or null), feedback (as text, or null), overridden (true when the
     *     grade is overridden or locked in the gradebook, so that the grades of the activity do not change it) and
     *     hidden (true when the grade or the grade item is hidden); empty when the activity is not graded in points
     */
    public static function get_gradebook(\stdClass $miniapp, array $userids): array {
        global $CFG;
        if ((int)$miniapp->grade <= 0 || !$userids) {
            return [];
        }
        require_once($CFG->libdir . '/gradelib.php');
        $item = grade_get_grades($miniapp->course, 'mod', 'miniapp', $miniapp->id, $userids)->items[0] ?? null;
        $gradebook = [];
        foreach ($item->grades ?? [] as $userid => $grade) {
            $feedback = $grade->feedback === null ? '' : content_to_text($grade->feedback, $grade->feedbackformat);
            $gradebook[(int)$userid] = [
                'grade' => is_numeric($grade->grade) ? round((float)$grade->grade, 5) : null,
                'feedback' => $feedback === '' ? null : $feedback,
                'overridden' => !empty($grade->overridden) || !empty($grade->locked),
                'hidden' => !empty($grade->hidden),
            ];
        }
        return $gradebook;
    }

    /**
     * Decodes a data field of a record, keeping the JSON objects as objects
     *
     * @param string|null $json graderdata or studentdata from the miniapp_grade table
     * @return \stdClass|null
     */
    public static function decode_data(?string $json): ?\stdClass {
        return $json === null || $json === '' ? null : json_decode($json);
    }

    /**
     * A grade in points of the activity
     *
     * @param \stdClass $miniapp record from the miniapp table
     * @param float|null $grade a fraction from 0 to 1
     * @return float|null the points, null without a grade or when the activity is not graded in points
     */
    public static function to_points(\stdClass $miniapp, ?float $grade): ?float {
        if ($grade === null || (int)$miniapp->grade <= 0) {
            return null;
        }
        return round($grade * (int)$miniapp->grade, 5);
    }

    /**
     * A grade in points of the activity, as a fraction of the maximum grade
     *
     * @param \stdClass $miniapp record from the miniapp table
     * @param mixed $points
     * @return float from 0 to 1
     * @throws \moodle_exception gradenotpoints if the activity is not graded in points, gradeoutofrange if the points
     *     are not a number from 0 to the maximum grade
     */
    public static function from_points(\stdClass $miniapp, mixed $points): float {
        $max = (int)$miniapp->grade;
        if ($max <= 0) {
            throw new \moodle_exception('gradenotpoints', 'mod_miniapp');
        }
        if ((!is_int($points) && !is_float($points)) || $points < 0 || $points > $max) {
            throw new \moodle_exception('gradeoutofrange', 'mod_miniapp', '', $max);
        }
        return $points / $max;
    }
}
