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
 * A grade replaces in the gradebook the grade that the submissions of the user give. It is a fraction of the maximum
 * grade, so a change of the maximum grade applies to it, and has the comment of the teacher, which goes to the
 * gradebook as the feedback. A user has a grade or none: clearing it deletes it with its comment.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grades {
    /** @var int Decimals of the stored grade */
    protected const DECIMALS = 7;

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
     * Sets or clears the grades of participants, all or none
     *
     * The current user needs the capability to grade, and each user must be an active participant that the current
     * user can see, see submissions::can_see_participant(). The gradebook is updated for the grades that change; each
     * of them triggers an event, and the users whose grade is set or changed get a notification.
     *
     * @param \cm_info $cm
     * @param array[] $grades each with userid, grade (a fraction from 0 to 1, or null to clear the grade and its comment)
     *     and optionally feedback (the comment of the teacher, plain text or null; left out, the grade keeps its comment)
     * @return array userid => record from the miniapp_grade table, or null if the user has no grade
     * @throws \moodle_exception gradeunknownuser if a user is not a participant that the current user can see
     */
    public static function save(\cm_info $cm, array $grades): array {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/mod/miniapp/lib.php');
        require_capability('mod/miniapp:grade', $cm->context);
        $userids = array_map(fn($entry) => (int)$entry['userid'], $grades);
        if (count(array_unique($userids)) !== count($userids)) {
            throw new \coding_exception('Each user can have one grade only');
        }
        foreach ($grades as $entry) {
            $grade = $entry['grade'];
            if ($grade !== null && (!is_numeric($grade) || $grade < 0 || $grade > 1)) {
                throw new \coding_exception('A grade is a fraction from 0 to 1, or null');
            }
            if (!submissions::can_see_participant($cm, (int)$entry['userid'])) {
                throw new \moodle_exception('gradeunknownuser', 'mod_miniapp', '', (int)$entry['userid']);
            }
        }

        $old = self::get($cm->instance, $userids);
        $changed = [];
        $transaction = $DB->start_delegated_transaction();
        foreach ($grades as $entry) {
            $userid = (int)$entry['userid'];
            $record = $old[$userid] ?? null;
            if ($entry['grade'] === null) {
                if ($record) {
                    $DB->delete_records('miniapp_grade', ['id' => $record->id]);
                    $changed[$userid] = $record;
                }
                continue;
            }
            $grade = round((float)$entry['grade'], self::DECIMALS);
            $feedback = array_key_exists('feedback', $entry) ? $entry['feedback'] : ($record->feedback ?? null);
            if ($record && round((float)$record->grade, self::DECIMALS) === $grade && $record->feedback === $feedback) {
                continue;
            }
            $new = (object)[
                'miniappid' => $cm->instance,
                'userid' => $userid,
                'grade' => $grade,
                'feedback' => $feedback,
                'graderid' => $USER->id,
                'timegraded' => time(),
            ];
            if ($record) {
                $new->id = $record->id;
                $DB->update_record('miniapp_grade', $new);
            } else {
                $new->id = $DB->insert_record('miniapp_grade', $new);
            }
            $changed[$userid] = $new;
        }
        $transaction->allow_commit();

        $saved = self::get($cm->instance, $userids);
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST);
        $miniapp->cmidnumber = $cm->idnumber;
        foreach ($changed as $userid => $record) {
            event\grade_updated::create_from_grade($record, $cm, isset($saved[$userid]))->trigger();
            miniapp_update_grades($miniapp, $userid);
            if (isset($saved[$userid])) {
                submissions::send_graded_message($cm, $userid, 'messagegradeupdated');
            }
        }
        return array_map(fn($userid) => $saved[$userid] ?? null, array_combine($userids, $userids));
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
