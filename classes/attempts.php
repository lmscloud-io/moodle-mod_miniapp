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
 * Attempts of the users in a mini app, for the backends that keep them
 *
 * An attempt holds the backend's data as JSON and, once finished, its score as a fraction from 0 to 1.
 * Finishing an attempt triggers the event, updates the gradebook and the completion. The methods do not
 * check capabilities: the backend decides who can make attempts, usually with can_submit().
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attempts {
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
     * @return \stdClass[] records from the miniapp_attempt table
     */
    public static function get_user_attempts(\cm_info $cm, int $userid): array {
        global $DB;
        return array_values($DB->get_records('miniapp_attempt', ['miniappid' => $cm->instance, 'userid' => $userid], 'attempt'));
    }

    /**
     * The last attempt of a user, finished or not
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return \stdClass|null record from the miniapp_attempt table
     */
    public static function get_last(\cm_info $cm, int $userid): ?\stdClass {
        global $DB;
        $params = ['miniappid' => $cm->instance, 'userid' => $userid];
        $records = $DB->get_records('miniapp_attempt', $params, 'attempt DESC', '*', 0, 1);
        return $records ? reset($records) : null;
    }

    /**
     * The attempt of a user that is in progress; a user has at most one
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return \stdClass|null record from the miniapp_attempt table
     */
    public static function get_current(\cm_info $cm, int $userid): ?\stdClass {
        $attempt = self::get_last($cm, $userid);
        return ($attempt && $attempt->status === constants::ATTEMPT_STATUS_INPROGRESS) ? $attempt : null;
    }

    /**
     * Starts a new attempt
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param mixed $data data of the backend that JSON can encode
     * @return \stdClass record from the miniapp_attempt table
     */
    public static function start(\cm_info $cm, int $userid, mixed $data = null): \stdClass {
        global $DB;
        $last = self::get_last($cm, $userid);
        if ($last && $last->status === constants::ATTEMPT_STATUS_INPROGRESS) {
            throw new \coding_exception('The user already has an attempt in progress');
        }
        $now = time();
        $attempt = (object)[
            'miniappid' => $cm->instance,
            'userid' => $userid,
            'attempt' => $last ? $last->attempt + 1 : 1,
            'status' => constants::ATTEMPT_STATUS_INPROGRESS,
            'data' => self::encode($data),
            'rawgrade' => null,
            'timecreated' => $now,
            'timemodified' => $now,
            'timefinished' => 0,
        ];
        $attempt->id = $DB->insert_record('miniapp_attempt', $attempt);
        event\attempt_started::create_from_attempt($attempt, $cm)->trigger();
        return $attempt;
    }

    /**
     * Saves the data of an attempt in progress
     *
     * @param \stdClass $attempt record from the miniapp_attempt table
     * @param mixed $data data of the backend that JSON can encode
     * @return \stdClass the updated record
     */
    public static function save(\stdClass $attempt, mixed $data): \stdClass {
        global $DB;
        if ($attempt->status !== constants::ATTEMPT_STATUS_INPROGRESS) {
            throw new \moodle_exception('attemptfinished', 'mod_miniapp');
        }
        $attempt->data = self::encode($data);
        $attempt->timemodified = time();
        $DB->update_record('miniapp_attempt', $attempt);
        return $attempt;
    }

    /**
     * Finishes an attempt, and updates the gradebook and the completion
     *
     * @param \cm_info $cm
     * @param \stdClass $attempt record from the miniapp_attempt table
     * @param mixed $data data of the backend that JSON can encode
     * @param float|null $rawgrade score from 0 to 1, null if the attempt has no score
     * @return \stdClass the updated record
     */
    public static function finish(\cm_info $cm, \stdClass $attempt, mixed $data, ?float $rawgrade): \stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/miniapp/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        if ($attempt->status !== constants::ATTEMPT_STATUS_INPROGRESS) {
            throw new \moodle_exception('attemptfinished', 'mod_miniapp');
        }
        $now = time();
        $attempt->data = self::encode($data);
        $attempt->status = constants::ATTEMPT_STATUS_FINISHED;
        $attempt->rawgrade = $rawgrade === null ? null : max(0.0, min(1.0, $rawgrade));
        $attempt->timemodified = $now;
        $attempt->timefinished = $now;
        $DB->update_record('miniapp_attempt', $attempt);
        event\attempt_submitted::create_from_attempt($attempt, $cm)->trigger();

        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST);
        $miniapp->cmidnumber = $cm->idnumber;
        miniapp_update_grades($miniapp, (int)$attempt->userid);
        $completion = new \completion_info($cm->get_course());
        if ($completion->is_enabled($cm) == COMPLETION_TRACKING_AUTOMATIC && !empty($miniapp->completionsubmit)) {
            $completion->update_state($cm, COMPLETION_COMPLETE, $attempt->userid);
        }
        return $attempt;
    }

    /**
     * The attempt as the app receives it
     *
     * @param \stdClass $attempt record from the miniapp_attempt table
     * @return array with id, attempt, status, data (decoded), rawgrade, timecreated, timemodified and timefinished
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
     * @return array|null [$sql, $params] that selects the user ids, null if the user can see nobody
     */
    protected static function get_participants_sql(\cm_info $cm): ?array {
        $groupid = (int)groups_get_activity_group($cm, true);
        $separate = groups_get_activity_groupmode($cm) == SEPARATEGROUPS;
        if (!$groupid && $separate && !has_capability('moodle/site:accessallgroups', $cm->context)) {
            return null;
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
     * Attempts of the active participants that the current user can see, following the group mode
     *
     * @param \cm_info $cm
     * @param string $which constants::ATTEMPTS_LAST (the last finished attempt of each user and the attempt in
     *     progress), constants::ATTEMPTS_BEST (the finished attempt with the highest score, the later one of equal
     *     scores) or constants::ATTEMPTS_ALL
     * @return array[] each as export() returns it, with userid and fullname, by user and attempt number
     */
    public static function get_for_teacher(\cm_info $cm, string $which): array {
        global $DB;
        if (!$users = self::get_participants_sql($cm)) {
            return [];
        }
        [$sql, $params] = $users;
        $records = $DB->get_records_sql(
            "SELECT a.* FROM {miniapp_attempt} a JOIN ($sql) eu ON eu.id = a.userid
              WHERE a.miniappid = :miniappid ORDER BY a.userid, a.attempt",
            $params + ['miniappid' => $cm->instance]
        );
        $byuser = [];
        foreach ($records as $record) {
            $byuser[$record->userid][] = $record;
        }

        $selected = [];
        foreach ($byuser as $attempts) {
            $finished = array_values(array_filter($attempts, fn($a) => $a->status === constants::ATTEMPT_STATUS_FINISHED));
            if ($which === constants::ATTEMPTS_ALL) {
                array_push($selected, ...$attempts);
            } else if ($which === constants::ATTEMPTS_BEST) {
                $best = null;
                foreach ($finished as $attempt) {
                    if (!$best || (float)$attempt->rawgrade >= (float)$best->rawgrade) {
                        $best = $attempt;
                    }
                }
                array_push($selected, ...($best ? [$best] : []));
            } else {
                $last = end($attempts);
                array_push($selected, ...($finished ? [end($finished)] : []));
                array_push($selected, ...($last->status === constants::ATTEMPT_STATUS_INPROGRESS ? [$last] : []));
            }
        }

        $userids = array_unique(array_column($selected, 'userid'));
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        $names = $DB->get_records_list('user', 'id', $userids, '', $fields);
        $viewfullnames = has_capability('moodle/site:viewfullnames', $cm->context);
        return array_map(fn($attempt) => [
            'userid' => (int)$attempt->userid,
            'fullname' => fullname($names[$attempt->userid], $viewfullnames),
        ] + self::export($attempt), $selected);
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
            "SELECT a.* FROM {miniapp_attempt} a
               JOIN ($sql) eu ON eu.id = a.userid
               JOIN (SELECT userid, MAX(attempt) AS attempt FROM {miniapp_attempt}
                      WHERE miniappid = :lastminiappid AND status = :finished GROUP BY userid) l
                    ON l.userid = a.userid AND l.attempt = a.attempt
              WHERE a.miniappid = :miniappid",
            $params + [
                'miniappid' => $cm->instance,
                'lastminiappid' => $cm->instance,
                'finished' => constants::ATTEMPT_STATUS_FINISHED,
            ]
        );
        $last = [];
        foreach ($records as $record) {
            $last[(int)$record->userid] = self::export($record);
        }
        return $last;
    }

    /**
     * Gradebook grades of the users from the scores of their finished attempts
     *
     * @param \stdClass $miniapp record from the miniapp table
     * @param int $userid only this user, 0 for all users
     * @return \stdClass[] userid => grade with userid, rawgrade (null if no finished attempt has a score) and
     *     datesubmitted, for the users with finished attempts; empty unless graded in points
     */
    public static function get_user_grades(\stdClass $miniapp, int $userid = 0): array {
        global $DB;
        if ((int)($miniapp->grade ?? 0) <= 0) {
            return [];
        }
        $params = ['miniappid' => $miniapp->id, 'status' => constants::ATTEMPT_STATUS_FINISHED];
        $where = 'miniappid = :miniappid AND status = :status';
        if ($userid) {
            $where .= ' AND userid = :userid';
            $params['userid'] = $userid;
        }
        $fields = 'id, userid, attempt, rawgrade, timefinished';
        $records = $DB->get_records_select('miniapp_attempt', $where, $params, 'userid, attempt', $fields);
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
