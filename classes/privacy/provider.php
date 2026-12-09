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
use mod_miniapp\app_files;
use mod_miniapp\submissions;
use mod_miniapp\backend;
use mod_miniapp\constants;
use mod_miniapp\grades;

/**
 * Privacy provider for mod_miniapp: the attempts and the grades of the users, and their keys for the files of the activities
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string[] Scripts of the user keys of an activity: of its files and of the files of its app */
    protected const KEY_SCRIPTS = [constants::USER_KEY_SCRIPT, constants::APP_FILES_KEY_SCRIPT];

    /** @var array[] The tables with the field miniappid and their fields with the ids of users: [table, field] */
    protected const USER_FIELDS = [
        ['miniapp_submission', 'userid'],
        ['miniapp_submission', 'graderid'],
        ['miniapp_grade', 'userid'],
        ['miniapp_grade', 'graderid'],
        ['miniapp_item', 'creatorid'],
        ['miniapp_item', 'authorid'],
        ['miniapp_item', 'stateuserid'],
        ['miniapp_itemlog', 'userid'],
    ];

    /** @var string[] Names of the states of the items on the boards, in the export */
    protected const ITEM_STATES = [
        constants::ITEM_ACTIVE => 'active',
        constants::ITEM_DELETED => 'deleted',
        constants::ITEM_HIDDEN => 'hidden',
    ];

    /**
     * Describes the data that the plugin stores
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('miniapp_submission', [
            'userid' => 'privacy:metadata:miniapp_submission:userid',
            'attempt' => 'privacy:metadata:miniapp_submission:attempt',
            'status' => 'privacy:metadata:miniapp_submission:status',
            'data' => 'privacy:metadata:miniapp_submission:data',
            'rawgrade' => 'privacy:metadata:miniapp_submission:rawgrade',
            'timecreated' => 'privacy:metadata:miniapp_submission:timecreated',
            'timemodified' => 'privacy:metadata:miniapp_submission:timemodified',
            'timefinished' => 'privacy:metadata:miniapp_submission:timefinished',
            'needsgrading' => 'privacy:metadata:miniapp_submission:needsgrading',
            'feedback' => 'privacy:metadata:miniapp_submission:feedback',
            'graderid' => 'privacy:metadata:miniapp_submission:graderid',
            'timegraded' => 'privacy:metadata:miniapp_submission:timegraded',
        ], 'privacy:metadata:miniapp_submission');
        $collection->add_database_table('miniapp_grade', [
            'userid' => 'privacy:metadata:miniapp_grade:userid',
            'grade' => 'privacy:metadata:miniapp_grade:grade',
            'feedback' => 'privacy:metadata:miniapp_grade:feedback',
            'released' => 'privacy:metadata:miniapp_grade:released',
            'graderdata' => 'privacy:metadata:miniapp_grade:graderdata',
            'studentdata' => 'privacy:metadata:miniapp_grade:studentdata',
            'graderid' => 'privacy:metadata:miniapp_grade:graderid',
            'timegraded' => 'privacy:metadata:miniapp_grade:timegraded',
            'timemodified' => 'privacy:metadata:miniapp_grade:timemodified',
        ], 'privacy:metadata:miniapp_grade');
        $collection->add_database_table('miniapp_item', [
            'creatorid' => 'privacy:metadata:miniapp_item:creatorid',
            'authorid' => 'privacy:metadata:miniapp_item:authorid',
            'data' => 'privacy:metadata:miniapp_item:data',
            'state' => 'privacy:metadata:miniapp_item:state',
            'stateuserid' => 'privacy:metadata:miniapp_item:stateuserid',
            'timestate' => 'privacy:metadata:miniapp_item:timestate',
            'timecreated' => 'privacy:metadata:miniapp_item:timecreated',
            'timemodified' => 'privacy:metadata:miniapp_item:timemodified',
        ], 'privacy:metadata:miniapp_item');
        $collection->add_database_table('miniapp_itemlog', [
            'userid' => 'privacy:metadata:miniapp_itemlog:userid',
            'action' => 'privacy:metadata:miniapp_itemlog:action',
            'data' => 'privacy:metadata:miniapp_itemlog:data',
            'timecreated' => 'privacy:metadata:miniapp_itemlog:timecreated',
        ], 'privacy:metadata:miniapp_itemlog');
        $collection->link_subsystem('core_files', 'privacy:metadata:core_files');
        $collection->add_subsystem_link('core_userkey', [], 'privacy:metadata:core_userkey');
        return $collection;
    }

    /**
     * The contexts of the activities where the user has attempts, a grade or a key, or graded attempts or users
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        [$scriptsql, $scriptparams] = self::get_key_scripts_sql();
        $params = ['modname' => 'miniapp', 'contextlevel' => CONTEXT_MODULE, 'userid' => $userid] + $scriptparams;
        $contextlist = new contextlist();
        foreach (self::USER_FIELDS as [$table, $field]) {
            $contextlist->add_from_sql("SELECT ctx.id
                                          FROM {{$table}} a
                                          JOIN {course_modules} cm ON cm.instance = a.miniappid
                                          JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                                          JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                                         WHERE a.$field = :userid", $params);
        }
        $contextlist->add_from_sql("SELECT ctx.id
                                      FROM {user_private_key} k
                                      JOIN {course_modules} cm ON cm.id = k.instance
                                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                                      JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                                     WHERE k.script $scriptsql AND k.userid = :userid", $params);
        return $contextlist;
    }

    /**
     * The users with attempts, a grade or a key in the activity, and the graders of the attempts and of the users
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        if (!$cm = self::get_cm($userlist->get_context())) {
            return;
        }
        [$scriptsql, $scriptparams] = self::get_key_scripts_sql();
        foreach (self::USER_FIELDS as [$table, $field]) {
            $userlist->add_from_sql(
                $field,
                "SELECT $field FROM {{$table}} WHERE miniappid = :miniappid AND $field > 0",
                ['miniappid' => $cm->instance]
            );
        }
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {user_private_key} WHERE script $scriptsql AND instance = :cmid",
            $scriptparams + ['cmid' => $cm->id]
        );
    }

    /**
     * Exports the attempts of the user, one per subcontext, their grade, their key, and the attempts and the users they
     * graded
     *
     * The attempts the user graded are exported with the comment of the user, without the answers of the student, and
     * the grades the user gave with the grade and the comment, without the student.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $user = $contextlist->get_user();
        [$scriptsql, $scriptparams] = self::get_key_scripts_sql();
        foreach ($contextlist->get_contexts() as $context) {
            if (!$cm = self::get_cm($context)) {
                continue;
            }
            $records = $DB->get_records('miniapp_submission', ['miniappid' => $cm->instance, 'userid' => $user->id], 'attempt');
            $keys = $DB->get_records_select(
                'user_private_key',
                "script $scriptsql AND userid = :userid AND instance = :instance",
                $scriptparams + ['userid' => $user->id, 'instance' => $cm->id],
                'id'
            );
            $graded = $DB->get_records_select(
                'miniapp_submission',
                'miniappid = :miniappid AND graderid = :graderid',
                ['miniappid' => $cm->instance, 'graderid' => $user->id],
                'id',
                'id, attempt, feedback, timegraded'
            );
            $grade = $DB->get_record('miniapp_grade', ['miniappid' => $cm->instance, 'userid' => $user->id]);
            $grade = $grade ? grades::get_student_part($grade) : null;
            $given = $DB->get_records('miniapp_grade', ['miniappid' => $cm->instance, 'graderid' => $user->id], 'id');
            $items = $DB->get_records_select(
                'miniapp_item',
                'miniappid = :miniappid AND (creatorid = :creatorid OR authorid = :authorid OR stateuserid = :stateuserid)',
                ['miniappid' => $cm->instance, 'creatorid' => $user->id, 'authorid' => $user->id, 'stateuserid' => $user->id],
                'id'
            );
            $log = $DB->get_records('miniapp_itemlog', ['miniappid' => $cm->instance, 'userid' => $user->id], 'id');
            if (!$records && !$keys && !$graded && !$grade && !$given && !$items && !$log) {
                continue;
            }
            $writer = writer::with_context($context);
            $writer->export_data([], helper::get_context_data($context, $user));
            helper::export_context_files($context, $user);
            foreach ($records as $record) {
                $subcontext = [get_string('privacy:submissions', 'mod_miniapp'), $record->attempt];
                $writer->export_area_files($subcontext, 'mod_miniapp', constants::SUBMISSION_FILEAREA, $record->id);
                $writer->export_data($subcontext, (object)[
                    'attempt' => (int)$record->attempt,
                    'status' => $record->status,
                    'data' => submissions::decode($record->data),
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
                $writer->export_data([get_string('privacy:gradedsubmissions', 'mod_miniapp'), $record->id], (object)[
                    'attempt' => (int)$record->attempt,
                    'feedback' => $record->feedback,
                    'timegraded' => transform::datetime($record->timegraded),
                ]);
            }
            if ($grade) {
                $writer->export_data([get_string('privacy:grade', 'mod_miniapp')], (object)[
                    'grade' => $grade['grade'],
                    'feedback' => $grade['feedback'],
                    'timegraded' => $grade['timegraded'] ? transform::datetime($grade['timegraded']) : null,
                    'studentdata' => $grade['studentdata'],
                ]);
            }
            foreach ($given as $record) {
                $writer->export_data([get_string('privacy:gradesgiven', 'mod_miniapp'), $record->id], self::export_grade($record));
            }
            self::export_board_data($writer, (int)$user->id, $items, $log);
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
     * Deletes the attempts with their files and the keys of all users in the activity
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($cm = self::get_cm($context)) {
            app_files::delete_all($context);
            foreach (constants::USER_DATA_TABLES as $table) {
                $DB->delete_records($table, ['miniappid' => $cm->instance]);
            }
            foreach (self::KEY_SCRIPTS as $script) {
                \core_userkey\privacy\provider::delete_userkeys($script, null, $cm->id);
            }
        }
    }

    /**
     * Deletes the data of the user in the activities, which the backend chooses, and the keys
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($cm = self::get_cm($context)) {
                self::delete_user_data($cm, [$userid]);
                foreach (self::KEY_SCRIPTS as $script) {
                    \core_userkey\privacy\provider::delete_userkeys($script, $userid, $cm->id);
                }
            }
        }
    }

    /**
     * Deletes the data of the users in the activity, which the backend chooses, and the keys
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        if (!($cm = self::get_cm($userlist->get_context())) || !$userlist->get_userids()) {
            return;
        }
        self::delete_user_data($cm, $userlist->get_userids());
        [$usersql, $params] = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        [$scriptsql, $scriptparams] = self::get_key_scripts_sql();
        $DB->delete_records_select(
            'user_private_key',
            "script $scriptsql AND instance = :cmid AND userid $usersql",
            $params + $scriptparams + ['cmid' => $cm->id]
        );
    }

    /**
     * The condition on the script of the user keys of an activity
     *
     * @return array SQL fragment and its named parameters
     */
    protected static function get_key_scripts_sql(): array {
        global $DB;
        return $DB->get_in_or_equal(self::KEY_SCRIPTS, SQL_PARAMS_NAMED, 'keyscript');
    }

    /**
     * Deletes the grades of users, takes them off the items on the boards, and lets the backend of the activity delete
     * their other data
     *
     * The grades and the attempts that the users gave keep them as the graders. The items, their files and their log
     * stay, without the users: what users write on a shared board is not theirs only.
     *
     * @param \stdClass $cm the course module
     * @param int[] $userids
     */
    protected static function delete_user_data(\stdClass $cm, array $userids): void {
        global $DB;
        [$usersql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $DB->delete_records_select('miniapp_grade', "miniappid = :miniappid AND userid $usersql", $params + [
            'miniappid' => $cm->instance,
        ]);
        foreach (['creatorid', 'authorid', 'stateuserid'] as $field) {
            $DB->set_field_select('miniapp_item', $field, 0, "miniappid = :miniappid AND $field $usersql", $params + [
                'miniappid' => $cm->instance,
            ]);
        }
        $DB->set_field_select('miniapp_itemlog', 'userid', 0, "miniappid = :miniappid AND userid $usersql", $params + [
            'miniappid' => $cm->instance,
        ]);
        $DB->set_field_select(
            'files',
            'userid',
            null,
            "contextid = :contextid AND component = :component AND filearea = :filearea AND userid $usersql",
            $params + [
                'contextid' => \context_module::instance($cm->id)->id,
                'component' => 'mod_miniapp',
                'filearea' => constants::ITEM_FILEAREA,
            ]
        );
        $miniapp = $DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST);
        backend::create($miniapp)->delete_user_data(\cm_info::create($cm), $userids);
    }

    /**
     * Exports the items on the boards that the user created, wrote last, deleted or hid, with their files, and the
     * entries of the user in the log, under the ids of their collections
     *
     * @param \core_privacy\local\request\content_writer $writer
     * @param int $userid
     * @param \stdClass[] $items records from the miniapp_item table
     * @param \stdClass[] $log records from the miniapp_itemlog table
     */
    protected static function export_board_data(
        \core_privacy\local\request\content_writer $writer,
        int $userid,
        array $items,
        array $log
    ): void {
        foreach ($items as $item) {
            $subcontext = [get_string('privacy:items', 'mod_miniapp'), $item->collection, $item->id];
            $writer->export_area_files($subcontext, 'mod_miniapp', constants::ITEM_FILEAREA, $item->id);
            $writer->export_data($subcontext, (object)[
                'data' => json_decode((string)$item->data),
                'state' => self::ITEM_STATES[(int)$item->state] ?? (string)$item->state,
                'createdbyyou' => transform::yesno($item->creatorid == $userid),
                'lastwrittenbyyou' => transform::yesno($item->authorid == $userid),
                'statechangedbyyou' => transform::yesno($item->stateuserid == $userid),
                'timecreated' => transform::datetime($item->timecreated),
                'timemodified' => transform::datetime($item->timemodified),
                'timestate' => $item->timestate ? transform::datetime($item->timestate) : null,
            ]);
        }
        $entries = [];
        foreach ($log as $entry) {
            $entries[$entry->collection][] = (object)[
                'item' => (int)$entry->itemid,
                'action' => $entry->action,
                'data' => $entry->data === null ? null : json_decode($entry->data),
                'time' => $entry->timecreated ? transform::datetime($entry->timecreated) : null,
            ];
        }
        foreach ($entries as $collection => $list) {
            $writer->export_data([get_string('privacy:log', 'mod_miniapp'), $collection], (object)['entries' => $list]);
        }
    }

    /**
     * A grade that a teacher gave, as it is exported for the teacher
     *
     * @param \stdClass $record record from the miniapp_grade table
     * @return \stdClass with grade (a fraction of the maximum grade, or null), feedback and timegraded
     */
    protected static function export_grade(\stdClass $record): \stdClass {
        return (object)[
            'grade' => $record->grade === null ? null : (float)$record->grade,
            'feedback' => $record->feedback,
            'timegraded' => transform::datetime($record->timegraded),
        ];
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
