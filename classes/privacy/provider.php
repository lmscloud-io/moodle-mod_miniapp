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
use mod_miniapp\constants;

/**
 * Privacy provider for mod_miniapp: the attempts of the users, and their keys for the files of the activities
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
            'needsgrading' => 'privacy:metadata:miniapp_attempt:needsgrading',
            'feedback' => 'privacy:metadata:miniapp_attempt:feedback',
            'graderid' => 'privacy:metadata:miniapp_attempt:graderid',
            'timegraded' => 'privacy:metadata:miniapp_attempt:timegraded',
        ], 'privacy:metadata:miniapp_attempt');
        $collection->add_subsystem_link('core_userkey', [], 'privacy:metadata:core_userkey');
        return $collection;
    }

    /**
     * The contexts of the activities where the user has attempts or a key, or graded attempts
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $params = ['modname' => 'miniapp', 'contextlevel' => CONTEXT_MODULE, 'userid' => $userid,
            'script' => constants::USER_KEY_SCRIPT];
        $contextlist = new contextlist();
        $contextlist->add_from_sql("SELECT ctx.id
                                      FROM {miniapp_attempt} a
                                      JOIN {course_modules} cm ON cm.instance = a.miniappid
                                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                                      JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                                     WHERE a.userid = :userid", $params);
        $contextlist->add_from_sql("SELECT ctx.id
                                      FROM {miniapp_attempt} a
                                      JOIN {course_modules} cm ON cm.instance = a.miniappid
                                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                                      JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                                     WHERE a.graderid = :userid", $params);
        $contextlist->add_from_sql("SELECT ctx.id
                                      FROM {user_private_key} k
                                      JOIN {course_modules} cm ON cm.id = k.instance
                                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                                      JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                                     WHERE k.script = :script AND k.userid = :userid", $params);
        return $contextlist;
    }

    /**
     * The users with attempts or a key in the activity, and the graders of the attempts
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        if (!$cm = self::get_cm($userlist->get_context())) {
            return;
        }
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {miniapp_attempt} WHERE miniappid = :miniappid",
            ['miniappid' => $cm->instance]
        );
        $userlist->add_from_sql(
            'graderid',
            "SELECT graderid FROM {miniapp_attempt} WHERE miniappid = :miniappid AND graderid > 0",
            ['miniappid' => $cm->instance]
        );
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {user_private_key} WHERE script = :script AND instance = :cmid",
            ['script' => constants::USER_KEY_SCRIPT, 'cmid' => $cm->id]
        );
    }

    /**
     * Exports the attempts of the user, one per subcontext, their key, and the attempts they graded
     *
     * The attempts the user graded are exported with the comment of the user, without the answers of the student.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $user = $contextlist->get_user();
        foreach ($contextlist->get_contexts() as $context) {
            if (!$cm = self::get_cm($context)) {
                continue;
            }
            $records = $DB->get_records('miniapp_attempt', ['miniappid' => $cm->instance, 'userid' => $user->id], 'attempt');
            $keys = $DB->get_records(
                'user_private_key',
                ['script' => constants::USER_KEY_SCRIPT, 'userid' => $user->id, 'instance' => $cm->id],
                'id'
            );
            $graded = $DB->get_records_select(
                'miniapp_attempt',
                'miniappid = :miniappid AND graderid = :graderid',
                ['miniappid' => $cm->instance, 'graderid' => $user->id],
                'id',
                'id, attempt, feedback, timegraded'
            );
            if (!$records && !$keys && !$graded) {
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
                    'needsgrading' => transform::yesno($record->needsgrading),
                    'feedback' => $record->feedback,
                    'timegraded' => $record->timegraded ? transform::datetime($record->timegraded) : null,
                ]);
            }
            foreach ($graded as $record) {
                $writer->export_data([get_string('privacy:gradedattempts', 'mod_miniapp'), $record->id], (object)[
                    'attempt' => (int)$record->attempt,
                    'feedback' => $record->feedback,
                    'timegraded' => transform::datetime($record->timegraded),
                ]);
            }
            if ($keys) {
                $writer->export_related_data([], 'userkeys', (object)['keys' => array_map(fn($key) => (object)[
                    'script' => $key->script,
                    'instance' => $key->instance,
                    'iprestriction' => $key->iprestriction,
                    'validuntil' => transform::datetime($key->validuntil),
                    'timecreated' => transform::datetime($key->timecreated),
                ], array_values($keys))]);
            }
        }
    }

    /**
     * Deletes the attempts and the keys of all users in the activity
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($cm = self::get_cm($context)) {
            $DB->delete_records('miniapp_attempt', ['miniappid' => $cm->instance]);
            \core_userkey\privacy\provider::delete_userkeys(constants::USER_KEY_SCRIPT, null, $cm->id);
        }
    }

    /**
     * Deletes the attempts and the keys of the user in the activities
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($cm = self::get_cm($context)) {
                $DB->delete_records('miniapp_attempt', ['miniappid' => $cm->instance, 'userid' => $userid]);
                \core_userkey\privacy\provider::delete_userkeys(constants::USER_KEY_SCRIPT, $userid, $cm->id);
            }
        }
    }

    /**
     * Deletes the attempts and the keys of the users in the activity
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        if (!($cm = self::get_cm($userlist->get_context())) || !$userlist->get_userids()) {
            return;
        }
        [$usersql, $params] = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        $DB->delete_records_select(
            'miniapp_attempt',
            "miniappid = :miniappid AND userid $usersql",
            $params + ['miniappid' => $cm->instance]
        );
        $DB->delete_records_select(
            'user_private_key',
            "script = :script AND instance = :cmid AND userid $usersql",
            $params + ['script' => constants::USER_KEY_SCRIPT, 'cmid' => $cm->id]
        );
    }

    /**
     * The course module of a module context
     *
     * @param \context $context
     * @return \stdClass|null record with id and instance, null when the context is not the context of a mini app
     */
    protected static function get_cm(\context $context): ?\stdClass {
        if ($context->contextlevel != CONTEXT_MODULE) {
            return null;
        }
        return get_coursemodule_from_id('miniapp', $context->instanceid) ?: null;
    }
}
