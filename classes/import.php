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
 * The import of the work and the grades of students, see the web service mod_miniapp_import_submissions
 *
 * The entries are the work, which the backend checks and stores; the grades are the overall grades, which grades::save()
 * stores as the call "setgrades" does. Everything is checked before anything is stored, and stored in one transaction.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import {
    /**
     * Checks and stores the entries and the overall grades of an import, all or none
     *
     * @param \cm_info $cm
     * @param \stdClass $miniapp record from the miniapp table
     * @param array[] $entries each with userid, groupid (0 for none), time (0 for now) and data (JSON text)
     * @param array[] $grades each with userid and any of grade (in points, or null), comment (plain text, or null),
     *     graderdata and studentdata (JSON text of an object, or null) and released (bool)
     * @return array with entries and grades, how many were stored
     * @throws api_exception with the number and the problem of the first entry or grade that is
     *     refused, or an error while storing, which stores nothing
     */
    public static function run(\cm_info $cm, \stdClass $miniapp, array $entries, array $grades): array {
        global $DB;
        require_capability('mod/miniapp:importsubmissions', $cm->context);
        if ($grades) {
            require_capability('mod/miniapp:grade', $cm->context);
        }
        $backend = backend::create($miniapp);
        if ($entries) {
            backend::check_enabled($miniapp);
        }

        $prepared = [];
        $userids = [];
        foreach ($entries as $i => $entry) {
            try {
                $entry = self::check_entry($cm, $entry);
                $prepared[] = $backend->prepare_import_entry($cm, $entry, $prepared);
                $userids[$entry['userid']] = $entry['userid'];
            } catch (\coding_exception $e) {
                throw $e;
            } catch (\moodle_exception $e) {
                throw new api_exception('Entry ' . ($i + 1) . ': ' . $e->getMessage());
            }
        }
        $parsed = [];
        foreach ($grades as $i => $grade) {
            try {
                $grade = self::check_grade($cm, $miniapp, $grade);
                if (in_array($grade['userid'], array_column($parsed, 'userid'), true)) {
                    throw new api_exception('The user with id ' . $grade['userid'] . ' has another grade in this import.');
                }
                $parsed[] = $grade;
            } catch (\coding_exception $e) {
                throw $e;
            } catch (\moodle_exception $e) {
                throw new api_exception('Grade ' . ($i + 1) . ': ' . $e->getMessage());
            }
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $aftercommit = $prepared ? $backend->store_import($cm, $prepared) : null;
            if ($parsed) {
                grades::save($cm, $parsed);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        if ($aftercommit) {
            $aftercommit();
        }
        foreach ($userids as $userid) {
            submissions::update_user_state($cm, $userid, COMPLETION_COMPLETE);
        }
        return ['entries' => count($prepared), 'grades' => count($parsed)];
    }

    /**
     * Checks the user, the group and the time of an entry, and decodes its data
     *
     * @param \cm_info $cm
     * @param array $entry with userid, and optionally groupid, time and data
     * @return array with userid, groupid, time (now when it was 0) and data (decoded, with arrays for objects, and
     *     without placeholders as call_backend takes them out, see files::remove_placeholders())
     * @throws api_exception if the user, the group, the time or the data is not valid
     */
    protected static function check_entry(\cm_info $cm, array $entry): array {
        $userid = (int)$entry['userid'];
        if (!submissions::can_see_participant($cm, $userid)) {
            throw new api_exception('The user with id ' . $userid . ' is not a participant whom you can see.');
        }
        $groupid = (int)($entry['groupid'] ?? 0);
        if (
            $groupid && (!groups_is_member($groupid, $userid)
                || !array_key_exists($groupid, groups_get_activity_allowed_groups($cm)))
        ) {
            throw new api_exception('The group with id ' . $groupid . ' is not a group of the user that you can see in ' .
                'this activity.');
        }
        $now = time();
        $time = (int)($entry['time'] ?? 0) ?: $now;
        if ($time < 0 || $time > $now) {
            throw new api_exception('The time must be in the past, or 0 for now.');
        }
        $data = files::remove_placeholders(self::decode($entry['data'] ?? ''));
        return ['userid' => $userid, 'groupid' => $groupid, 'time' => $time, 'data' => $data];
    }

    /**
     * Checks the user of an overall grade, decodes its data and converts it for grades::save()
     *
     * @param \cm_info $cm
     * @param \stdClass $miniapp
     * @param array $grade with userid and any of grade, comment, graderdata, studentdata (JSON text) and released
     * @return array the grade as grades::save() takes it
     * @throws \moodle_exception if the user or the data is not valid, and the errors of grades::parse_entry()
     */
    protected static function check_grade(\cm_info $cm, \stdClass $miniapp, array $grade): array {
        $userid = (int)$grade['userid'];
        if (!submissions::can_see_participant($cm, $userid)) {
            throw new api_exception('The user with id ' . $userid . ' is not a participant whom you can grade.');
        }
        foreach (['graderdata', 'studentdata'] as $field) {
            if (isset($grade[$field])) {
                $grade[$field] = files::remove_placeholders(self::decode($grade[$field]));
            }
        }
        if (isset($grade['comment'])) {
            $grade['comment'] = files::remove_placeholders($grade['comment']);
        }
        return grades::parse_entry($miniapp, ['userid' => $userid] + $grade);
    }

    /**
     * Decodes JSON text
     *
     * @param string $json
     * @return mixed with arrays for objects
     * @throws api_exception if the text is not JSON
     */
    protected static function decode(string $json): mixed {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new api_exception('The data must be JSON text.');
        }
    }
}
