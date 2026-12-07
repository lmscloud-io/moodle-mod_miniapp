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

namespace mod_miniapp\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_miniapp\attempts;

/**
 * Privacy provider for mod_miniapp: the attempts of the users
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describes the data that the plugin stores
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('miniapp_attempt', [
            'userid' => 'privacy:metadata:miniapp_attempt:userid',
            'attempt' => 'privacy:metadata:miniapp_attempt:attempt',
            'status' => 'privacy:metadata:miniapp_attempt:status',
            'data' => 'privacy:metadata:miniapp_attempt:data',
            'rawgrade' => 'privacy:metadata:miniapp_attempt:rawgrade',
            'timecreated' => 'privacy:metadata:miniapp_attempt:timecreated',
            'timemodified' => 'privacy:metadata:miniapp_attempt:timemodified',
            'timefinished' => 'privacy:metadata:miniapp_attempt:timefinished',
        ], 'privacy:metadata:miniapp_attempt');
        return $collection;
    }

    /**
     * The contexts of the activities where the user has attempts
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $sql = "SELECT ctx.id
                  FROM {miniapp_attempt} a
                  JOIN {course_modules} cm ON cm.instance = a.miniappid
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE a.userid = :userid";
        $contextlist = new contextlist();
        $contextlist->add_from_sql($sql, ['modname' => 'miniapp', 'contextlevel' => CONTEXT_MODULE, 'userid' => $userid]);
        return $contextlist;
    }

    /**
     * The users with attempts in the activity
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        if (!$miniappid = self::get_miniapp_id($userlist->get_context())) {
            return;
        }
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {miniapp_attempt} WHERE miniappid = :miniappid",
            ['miniappid' => $miniappid]
        );
    }

    /**
     * Exports the attempts of the user, one per subcontext
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $user = $contextlist->get_user();
        foreach ($contextlist->get_contexts() as $context) {
            if (!$miniappid = self::get_miniapp_id($context)) {
                continue;
            }
            $records = $DB->get_records('miniapp_attempt', ['miniappid' => $miniappid, 'userid' => $user->id], 'attempt');
            if (!$records) {
                continue;
            }
            $writer = writer::with_context($context);
            $writer->export_data([], helper::get_context_data($context, $user));
            helper::export_context_files($context, $user);
            foreach ($records as $record) {
                $writer->export_data([get_string('privacy:attempts', 'mod_miniapp'), $record->attempt], (object)[
                    'attempt' => (int)$record->attempt,
                    'status' => $record->status,
                    'data' => attempts::decode($record->data),
                    'rawgrade' => $record->rawgrade === null ? null : (float)$record->rawgrade,
                    'timecreated' => transform::datetime($record->timecreated),
                    'timemodified' => transform::datetime($record->timemodified),
                    'timefinished' => $record->timefinished ? transform::datetime($record->timefinished) : null,
                ]);
            }
        }
    }

    /**
     * Deletes the attempts of all users in the activity
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($miniappid = self::get_miniapp_id($context)) {
            $DB->delete_records('miniapp_attempt', ['miniappid' => $miniappid]);
        }
    }

    /**
     * Deletes the attempts of the user in the activities
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($miniappid = self::get_miniapp_id($context)) {
                $DB->delete_records('miniapp_attempt', ['miniappid' => $miniappid, 'userid' => $userid]);
            }
        }
    }

    /**
     * Deletes the attempts of the users in the activity
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        if (!($miniappid = self::get_miniapp_id($userlist->get_context())) || !$userlist->get_userids()) {
            return;
        }
        [$usersql, $params] = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        $params['miniappid'] = $miniappid;
        $DB->delete_records_select('miniapp_attempt', "miniappid = :miniappid AND userid $usersql", $params);
    }

    /**
     * The id of the mini app of a module context
     *
     * @param \context $context
     * @return int|null null when the context is not the context of a mini app
     */
    protected static function get_miniapp_id(\context $context): ?int {
        if ($context->contextlevel != CONTEXT_MODULE) {
            return null;
        }
        $cm = get_coursemodule_from_id('miniapp', $context->instanceid);
        return $cm ? (int)$cm->instance : null;
    }
}
