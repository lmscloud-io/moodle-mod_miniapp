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

namespace miniappbackend_collaboration;

use mod_miniapp\app_files;
use mod_miniapp\board_change;
use mod_miniapp\constants;
use mod_miniapp\field_types;
use mod_miniapp\files;

/**
 * The values of items, their keys, and what users read of them
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class items {
    /** @var string action in the log: a new item, also one in place of a deleted or hidden item */
    public const ACTION_CREATE = 'create';

    /** @var string action in the log: a change of an item */
    public const ACTION_UPDATE = 'update';

    /** @var string action in the log: a deletion */
    public const ACTION_DELETE = 'delete';

    /**
     * Checks the values of a write against the fields of the collection
     *
     * @param \stdClass $collection with its defaults, see config
     * @param array $values field id => value, as the app sent them
     * @param bool $partial whether the item exists, so that its key fields may be left out
     * @return array field id => value to store; null removes the value of the field; a file field has a list of files,
     *     each with its filename, and with its draftid when it was just uploaded, see field_types::parse_files()
     * @throws \moodle_exception with the message for the app
     */
    public static function clean_values(\stdClass $collection, array $values, bool $partial): array {
        $result = [];
        $key = $collection->key ?? [];
        foreach ($values as $id => $value) {
            $field = $collection->fields[$id] ?? null;
            if (!$field) {
                throw new \moodle_exception('unknownfield', 'miniappbackend_collaboration', '', $id);
            }
            if ($field->type === config::TYPE_FILE) {
                $result[$id] = self::clean_files((string)$id, $field, $value);
                continue;
            }
            $iskey = in_array((string)$id, $key, true);
            if ($iskey && is_string($value)) {
                $value = trim($value);
            }
            if ($value !== null && ($error = self::check_value($field, $value)) !== null) {
                $a = ['field' => $id, 'error' => $error];
                throw new \moodle_exception('fieldvalue', 'miniappbackend_collaboration', '', $a);
            }
            if ($value !== null && in_array($field->type, field_types::TEXT_TYPES, true)) {
                $value = field_types::clean_text($field->type, $value);
            }
            if ($iskey && $value === null) {
                throw new \moodle_exception('keyrequired', 'miniappbackend_collaboration', '', $id);
            }
            $result[$id] = $value;
        }
        foreach ($partial ? [] : $key as $id) {
            if (!array_key_exists($id, $result)) {
                throw new \moodle_exception('keyrequired', 'miniappbackend_collaboration', '', $id);
            }
        }
        return $result;
    }

    /**
     * Checks the value of a file field: a list of files, at most "maxfiles"
     *
     * @param string $id the field id
     * @param \stdClass $field
     * @param mixed $value
     * @return array[]|null the files, see field_types::parse_files(); null for none
     * @throws \moodle_exception fieldvalue, or valuefilestoomany for the user
     */
    protected static function clean_files(string $id, \stdClass $field, mixed $value): ?array {
        if ($value === null || $value === []) {
            return null;
        }
        $files = field_types::parse_files($value);
        if ($files === null) {
            $a = ['field' => $id, 'error' => get_string('valuefiles', 'miniappbackend_collaboration')];
            throw new \moodle_exception('fieldvalue', 'miniappbackend_collaboration', '', $a);
        }
        field_types::check_maxfiles($field, $files);
        return $files;
    }

    /**
     * Checks the values of an item or of an entry of its log that a restore brings
     *
     * Each value must have the type of its field, as the code that reads it expects: a text without tags, a string for
     * a choice, a list of files, which keeps only their names. Html is cleaned again. The limits, the options and the
     * number of files are not checked: the configuration can change them while the collection has items.
     *
     * @param \stdClass $collection
     * @param mixed $data the decoded data
     * @param bool $partial whether the key fields may be missing, as in the log
     * @return array|null field id => value; null when a key field is missing
     */
    public static function clean_stored(\stdClass $collection, mixed $data, bool $partial): ?array {
        $result = [];
        foreach (is_array($data) ? $data : [] as $id => $value) {
            $field = $collection->fields[$id] ?? null;
            if (!$field) {
                continue;
            }
            if ($field->type === config::TYPE_FILE) {
                $files = field_types::parse_files($value);
                $filenames = $files ? array_values(array_unique(array_column($files, 'filename'))) : [];
                $value = $filenames ? array_map(fn($filename) => ['filename' => $filename], $filenames) : null;
            } else if (in_array($field->type, field_types::TEXT_TYPES, true)) {
                $valid = is_string($value) && ($field->type !== config::TYPE_TEXT || !field_types::has_tag($value));
                $value = $valid ? field_types::clean_text($field->type, $value) : null;
            } else {
                $valid = match ($field->type) {
                    config::TYPE_INT => is_int($value),
                    config::TYPE_NUMBER => is_int($value) || is_float($value),
                    config::TYPE_BOOL => is_bool($value),
                    config::TYPE_CHOICE => is_string($value),
                    default => false,
                };
                $value = $valid ? $value : null;
            }
            if ($value !== null) {
                $result[$id] = $value;
            }
        }
        foreach ($partial ? [] : $collection->key ?? [] as $id) {
            if (!array_key_exists($id, $result)) {
                return null;
            }
        }
        return $result;
    }

    /**
     * The limit of the site and the course for the files that users upload
     *
     * @param \cm_info $cm
     * @return int in bytes
     */
    public static function get_file_limit(\cm_info $cm): int {
        global $CFG;
        return (int)get_max_upload_file_size($CFG->maxbytes, $cm->get_course()->maxbytes);
    }

    /**
     * Checks the uploads of a write: drafts of the current user, of accepted types and sizes
     *
     * @param \cm_info $cm
     * @param \stdClass $collection
     * @param array $values as clean_values() returned them
     * @throws \moodle_exception with a message for the user, see field_types::check_draft()
     */
    public static function check_uploads(\cm_info $cm, \stdClass $collection, array $values): void {
        $limit = self::get_file_limit($cm);
        foreach (config::get_file_fields($collection) as $id => $field) {
            foreach ($values[$id] ?? [] as $file) {
                if (isset($file['draftid'])) {
                    field_types::check_draft($field, $file, $limit);
                }
            }
        }
    }

    /**
     * Whether the values of a write have uploads
     *
     * @param \stdClass $collection
     * @param array $values
     * @return bool
     */
    public static function has_uploads(\stdClass $collection, array $values): bool {
        foreach (array_keys(config::get_file_fields($collection)) as $id) {
            if (array_filter($values[$id] ?? [], fn($file) => isset($file['draftid']))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The names of the files that the file fields of stored values list
     *
     * @param \stdClass $collection
     * @param array $data the values of an item
     * @return string[]
     */
    public static function get_filenames(\stdClass $collection, array $data): array {
        $filenames = [];
        foreach (array_keys(config::get_file_fields($collection)) as $id) {
            $filenames = array_merge($filenames, array_column($data[$id] ?? [], 'filename'));
        }
        return array_map('strval', $filenames);
    }

    /**
     * Stores the files of a write in its item, inside the change
     *
     * A kept file must be one that the active item lists in the same field. The uploads are copied into the item, which keeps their
     * drafts, and the user's files in the activity, with the new ones and without the ones that the write takes off
     * the item, must fit in the quota. After the commit, the drafts go, and exactly the files that the write took off
     * the item, by name: another write may have added files that this one does not list.
     *
     * @param board_change $change
     * @param \cm_info $cm
     * @param \stdClass $collection
     * @param int $itemid the id of the item, 0 for a new item without uploads
     * @param array $values the values to store, where the file fields list kept files and uploads
     * @param array $active the values of the active item, empty for none
     * @param string[] $previous the files that the row of the item lists, in any state
     * @param int $quota the quota of each user in the activity, in bytes
     * @return array the values, with each upload as its filename in the item
     * @throws \moodle_exception valuefilenotfound for a kept file that the field of the item does not list, quotaexceeded
     */
    public static function store_files(
        board_change $change,
        \cm_info $cm,
        \stdClass $collection,
        int $itemid,
        array $values,
        array $active,
        array $previous,
        int $quota
    ): array {
        global $DB, $USER;
        $drafts = [];
        foreach (array_keys(config::get_file_fields($collection)) as $id) {
            $keepable = self::get_filenames($collection, [$id => $active[$id] ?? []]);
            foreach ($values[$id] ?? [] as $i => $file) {
                if (!isset($file['draftid'])) {
                    if (!in_array($file['filename'], $keepable, true)) {
                        throw new \moodle_exception('valuefilenotfound', 'mod_miniapp', '', $file['filename']);
                    }
                    continue;
                }
                $stored = app_files::add_from_draft(
                    $cm,
                    $itemid,
                    $file['draftid'],
                    $file['filename'],
                    constants::ITEM_FILEAREA,
                    false
                );
                $values[$id][$i] = ['filename' => $stored->get_filename()];
                $drafts[] = $file;
            }
        }
        $removed = array_diff($previous, self::get_filenames($collection, $values));
        if ($drafts) {
            $used = (int)$DB->get_field_sql(
                "SELECT SUM(filesize) FROM {files}
                  WHERE contextid = :contextid AND component = 'mod_miniapp' AND filearea = :filearea AND userid = :userid",
                ['contextid' => $cm->context->id, 'filearea' => constants::ITEM_FILEAREA, 'userid' => $USER->id]
            );
            $itemfiles = app_files::get_files($cm, $itemid, constants::ITEM_FILEAREA);
            foreach (array_intersect_key($itemfiles, array_flip($removed)) as $file) {
                $used -= (int)$file->get_userid() === (int)$USER->id ? (int)$file->get_filesize() : 0;
            }
            if ($used > $quota) {
                throw new \moodle_exception('quotaexceeded', 'miniappbackend_collaboration', '', display_size($quota));
            }
            $change->after_commit(function () use ($drafts) {
                foreach ($drafts as $file) {
                    app_files::get_draft_file($file['draftid'], $file['filename'])?->delete();
                }
            });
        }
        if ($removed) {
            $contextid = $cm->context->id;
            $change->after_commit(function () use ($contextid, $itemid, $removed) {
                $fs = get_file_storage();
                foreach ($removed as $filename) {
                    $file = $fs->get_file($contextid, 'mod_miniapp', constants::ITEM_FILEAREA, $itemid, '/', $filename);
                    if ($file) {
                        $file->delete();
                    }
                }
            });
        }
        return $values;
    }

    /**
     * The problem with the value of a field
     *
     * @param \stdClass $field
     * @param mixed $value not null
     * @return string|null the problem with a value that the app sent, to show with the field; null if the value is valid
     * @throws \moodle_exception with a message for the user: a text too long or with tags, a number beyond its limits
     */
    protected static function check_value(\stdClass $field, mixed $value): ?string {
        $str = fn(string $identifier, mixed $a = null) => get_string($identifier, 'miniappbackend_collaboration', $a);
        switch ($field->type) {
            case config::TYPE_INT:
            case config::TYPE_NUMBER:
                if ($field->type === config::TYPE_INT && !is_int($value)) {
                    return $str('valueint');
                }
                if (!is_int($value) && !is_float($value)) {
                    return $str('valuenumber');
                }
                field_types::check_number($value, $field);
                return null;
            case config::TYPE_BOOL:
                return is_bool($value) ? null : $str('valuebool');
            case config::TYPE_CHOICE:
                return in_array($value, $field->options, true) ? null : $str('valuechoice', implode(', ', $field->options));
            default:
                return field_types::check_text($field->type, $value, $field->limit);
        }
    }

    /**
     * The key under which an item is stored: a hash of the values of its key fields, or a new id without a key
     *
     * The hash makes the unique index behave the same on every database, and lets a key have any length.
     *
     * @param \stdClass $collection
     * @param array $values the values of the item, with every key field, as clean_values() returned them
     * @return string at most 40 characters
     */
    public static function get_itemkey(\stdClass $collection, array $values): string {
        if (!$collection->key) {
            return \core\uuid::generate();
        }
        return sha1(json_encode(array_map(fn($id) => trim((string)$values[$id]), $collection->key)));
    }

    /**
     * What the current user reads of an item
     *
     * @param \cm_info $cm
     * @param access $access
     * @param \stdClass $collection
     * @param \stdClass $item record from the miniapp_item table
     * @param string[]|null $fields the entries of "visible" to return, null for all
     * @return array see export_list()
     */
    public static function export(
        \cm_info $cm,
        access $access,
        \stdClass $collection,
        \stdClass $item,
        ?array $fields = null
    ): array {
        return self::export_list($cm, $access, $collection, [$item], $fields)[0];
    }

    /**
     * What the current user reads of items
     *
     * Users with mod/miniapp:viewsubmissions read every field, the author and the creator, and the values of deleted
     * and hidden items with who deleted or hid them; everyone else reads the entries of "visible", and only a marker
     * of a deleted or hidden item. Everyone reads the properties (mine, timecreated, timemodified) that "visible" lists.
     * The items do not name their collection.
     *
     * @param \cm_info $cm
     * @param access $access
     * @param \stdClass $collection
     * @param \stdClass[] $items records from the miniapp_item table
     * @param string[]|null $fields the entries of "visible" to return, null for all
     * @return array[] in the order of the items, each with id and seq, and then either deleted and hidden for a
     *     marker, or values (an object), author and creator ({id, name}, when visible and known), mine (created by
     *     the user), timecreated and timemodified where visible, and for a deleted or hidden item deleted, hidden,
     *     stateuser and timestate
     */
    public static function export_list(
        \cm_info $cm,
        access $access,
        \stdClass $collection,
        array $items,
        ?array $fields = null
    ): array {
        global $USER;
        $viewall = $access->can_view_all();
        $visible = $viewall ? array_merge(
            array_map('strval', array_keys($collection->fields)),
            [config::AUTHOR, config::CREATOR],
            array_intersect(config::PROPERTIES, $collection->visible)
        ) : $collection->visible;
        if ($fields !== null) {
            $visible = array_values(array_intersect($visible, $fields));
        }
        $users = self::get_users($cm, $items, $viewall);
        $user = fn($id) => isset($users[$id]) ? ['id' => (int)$id, 'name' => $users[$id]] : null;
        $filefields = array_intersect_key(
            config::get_file_fields($collection),
            array_flip(array_filter($visible, fn($id) => isset($collection->fields[$id])))
        );
        $withvalues = array_column(
            array_filter($items, fn($item) => $viewall || (int)$item->state === constants::ITEM_ACTIVE),
            'id'
        );
        $files = $filefields ? app_files::get_files_for_records($cm, constants::ITEM_FILEAREA, $withvalues) : [];

        $result = [];
        foreach ($items as $item) {
            $export = ['id' => (int)$item->id, 'seq' => (int)$item->seq];
            $active = (int)$item->state === constants::ITEM_ACTIVE;
            $hidden = (int)$item->state === constants::ITEM_HIDDEN;
            if (!$active && !$viewall) {
                $result[] = $export + ['deleted' => true, 'hidden' => $hidden];
                continue;
            }
            $data = json_decode($item->data, true) ?: [];
            $values = new \stdClass();
            foreach (array_keys($collection->fields) as $id) {
                if (!array_key_exists($id, $data) || !in_array((string)$id, $visible, true)) {
                    continue;
                }
                $value = $data[$id];
                if (isset($filefields[$id])) {
                    $itemfiles = $files[(int)$item->id] ?? [];
                    $value = [];
                    foreach (array_column($data[$id], 'filename') as $filename) {
                        if (isset($itemfiles[$filename])) {
                            $value[] = app_files::export($cm, $itemfiles[$filename]);
                        }
                    }
                    if (!$value) {
                        continue;
                    }
                }
                $values->$id = $value;
            }
            $export['values'] = $values;
            if (in_array(config::AUTHOR, $visible, true) && ($author = $user($item->authorid))) {
                $export['author'] = $author;
            }
            if (in_array(config::CREATOR, $visible, true) && ($creator = $user($item->creatorid))) {
                $export['creator'] = $creator;
            }
            $properties = [
                config::MINE => $item->creatorid && (int)$item->creatorid === (int)$USER->id,
                config::TIMECREATED => (int)$item->timecreated,
                config::TIMEMODIFIED => (int)$item->timemodified,
            ];
            $export += array_intersect_key($properties, array_flip($visible));
            if (!$active) {
                $export += [
                    'deleted' => true,
                    'hidden' => $hidden,
                    'stateuser' => $user($item->stateuserid),
                    'timestate' => (int)$item->timestate,
                ];
            }
            $result[] = $export;
        }
        return $result;
    }

    /**
     * Items as every user on the board reads them, for a pushed change, see backend::get_push()
     *
     * This is the common view: the entries of "preloadfields", authors and creators as user ids, and deleted and hidden
     * items as markers. It has no names, no "mine" and nothing that only the users who view the submissions read, and
     * does not depend on the current user. URLs of file.php have the placeholder in place of the key, which each page
     * fills in with the key of its user.
     *
     * @param \cm_info $cm
     * @param \stdClass $collection
     * @param \stdClass[] $items records from the miniapp_item table
     * @return array[] in the order of the items, each with id and seq, and then either deleted and hidden for a
     *     marker, or values (an object), author and creator (user ids, when set), timecreated and timemodified, where
     *     "preloadfields" lists them
     */
    public static function export_push(\cm_info $cm, \stdClass $collection, array $items): array {
        $fields = $collection->preloadfields;
        $filefields = array_intersect_key(
            config::get_file_fields($collection),
            array_flip(array_filter($fields, fn($id) => isset($collection->fields[$id])))
        );
        $active = array_filter($items, fn($item) => (int)$item->state === constants::ITEM_ACTIVE);
        $files = $filefields && $active
            ? app_files::get_files_for_records($cm, constants::ITEM_FILEAREA, array_column($active, 'id')) : [];

        $result = [];
        foreach ($items as $item) {
            $export = ['id' => (int)$item->id, 'seq' => (int)$item->seq];
            if ((int)$item->state !== constants::ITEM_ACTIVE) {
                $result[] = $export + ['deleted' => true, 'hidden' => (int)$item->state === constants::ITEM_HIDDEN];
                continue;
            }
            $data = json_decode($item->data, true) ?: [];
            $values = new \stdClass();
            foreach (array_keys($collection->fields) as $id) {
                if (!array_key_exists($id, $data) || !in_array((string)$id, $fields, true)) {
                    continue;
                }
                $value = $data[$id];
                if (isset($filefields[$id])) {
                    $itemfiles = $files[(int)$item->id] ?? [];
                    $value = [];
                    foreach (array_column($data[$id], 'filename') as $filename) {
                        if (isset($itemfiles[$filename])) {
                            $value[] = app_files::export($cm, $itemfiles[$filename], true);
                        }
                    }
                    if (!$value) {
                        continue;
                    }
                }
                $values->$id = $value;
            }
            $export['values'] = $values;
            $properties = [
                config::AUTHOR => (int)$item->authorid,
                config::CREATOR => (int)$item->creatorid,
                config::TIMECREATED => (int)$item->timecreated,
                config::TIMEMODIFIED => (int)$item->timemodified,
            ];
            $export += array_filter(array_intersect_key($properties, array_flip($fields)));
            $result[] = $export;
        }
        return files::store_urls($result, $cm);
    }

    /**
     * The names of the users of items
     *
     * @param \cm_info $cm
     * @param \stdClass[] $items
     * @param bool $viewall whether the names of who deleted or hid items are needed
     * @return string[] id => full name
     */
    protected static function get_users(\cm_info $cm, array $items, bool $viewall): array {
        $ids = [];
        foreach ($items as $item) {
            $ids[] = $item->authorid;
            $ids[] = $item->creatorid;
            if ($viewall) {
                $ids[] = $item->stateuserid;
            }
        }
        return self::get_names($cm, $ids);
    }

    /**
     * Adds an entry to the log of a collection that has one: the user, and what "store" lists
     *
     * A deletion stores no values but the key fields, when "store" lists "key".
     *
     * @param board_change $change
     * @param \stdClass $collection
     * @param \stdClass $item the item as it is stored after the change
     * @param string $action ACTION_CREATE, ACTION_UPDATE or ACTION_DELETE
     * @param int $userid
     * @param int|null $time when the user made the change, null for now
     */
    public static function add_log(
        board_change $change,
        \stdClass $collection,
        \stdClass $item,
        string $action,
        int $userid,
        ?int $time = null
    ): void {
        if (!$collection->log) {
            return;
        }
        $store = $collection->log->store;
        $entries = $action === self::ACTION_DELETE ? array_intersect($store, [config::LOG_KEY]) : $store;
        $fields = self::get_log_fields($collection, $entries);
        $change->add_log(
            (int)$item->id,
            $collection->id,
            $userid,
            in_array(config::LOG_ACTION, $store, true) ? $action : null,
            in_array(config::LOG_TIME, $store, true) ? $time ?? time() : 0,
            $fields ? array_intersect_key(json_decode($item->data, true) ?: [], array_flip($fields)) : null
        );
    }

    /**
     * What the current user reads of entries of the log
     *
     * @param \cm_info $cm
     * @param \stdClass $collection a collection with a log
     * @param string[] $readable what the user reads: "store" and "author" with mod/miniapp:viewsubmissions,
     *     "visible" without
     * @param \stdClass[] $entries records from the miniapp_itemlog table
     * @return array[] each with id, item (its id) and seq, and where the user reads them: values (an object of the
     *     stored fields), action, time and author ({id, name})
     */
    public static function export_log(\cm_info $cm, \stdClass $collection, array $readable, array $entries): array {
        $fields = array_flip(self::get_log_fields($collection, $readable));
        $names = in_array(config::AUTHOR, $readable, true) ? self::get_names($cm, array_column($entries, 'userid')) : [];
        $result = [];
        foreach ($entries as $entry) {
            $export = ['id' => (int)$entry->id, 'item' => (int)$entry->itemid, 'seq' => (int)$entry->seq];
            if ($entry->data !== null && $fields) {
                $export['values'] = (object)array_intersect_key(json_decode($entry->data, true) ?: [], $fields);
            }
            if ($entry->action !== null && in_array(config::LOG_ACTION, $readable, true)) {
                $export['action'] = $entry->action;
            }
            if ($entry->timecreated && in_array(config::LOG_TIME, $readable, true)) {
                $export['time'] = (int)$entry->timecreated;
            }
            if (isset($names[$entry->userid])) {
                $export['author'] = ['id' => (int)$entry->userid, 'name' => $names[$entry->userid]];
            }
            $result[] = $export;
        }
        return $result;
    }

    /**
     * What the current user reads of the counts of the log: by author and by action, where the user reads them
     *
     * @param \cm_info $cm
     * @param string[] $readable see export_log()
     * @param \stdClass[] $rows each with userid, action and count, see boards::count_log()
     * @return array[] each with count, and author ({id, name}) and action where the user reads them
     */
    public static function export_log_counts(\cm_info $cm, array $readable, array $rows): array {
        $byauthor = in_array(config::AUTHOR, $readable, true);
        $byaction = in_array(config::LOG_ACTION, $readable, true);
        $names = $byauthor ? self::get_names($cm, array_column($rows, 'userid')) : [];
        $counts = [];
        foreach ($rows as $row) {
            $userid = $byauthor ? (int)$row->userid : 0;
            $action = $byaction ? $row->action : null;
            $group = $userid . '/' . $action;
            if (!isset($counts[$group])) {
                $counts[$group] = isset($names[$userid]) ? ['author' => ['id' => $userid, 'name' => $names[$userid]]] : [];
                $counts[$group] += $action !== null ? ['action' => $action] : [];
                $counts[$group]['count'] = 0;
            }
            $counts[$group]['count'] += (int)$row->count;
        }
        return array_values($counts);
    }

    /**
     * The fields whose values the log stores or a user reads
     *
     * @param \stdClass $collection
     * @param string[] $entries entries of "store" or "visible": field ids, and "key" for the key fields
     * @return string[] field ids
     */
    protected static function get_log_fields(\stdClass $collection, array $entries): array {
        $fields = in_array(config::LOG_KEY, $entries, true) ? ($collection->key ?? []) : [];
        foreach (array_keys($collection->fields) as $id) {
            if (in_array((string)$id, $entries, true) && !in_array((string)$id, $fields, true)) {
                $fields[] = (string)$id;
            }
        }
        return $fields;
    }

    /**
     * The full names of users
     *
     * @param \cm_info $cm
     * @param mixed[] $ids user ids, 0 and repeated ones allowed
     * @return string[] id => full name
     */
    protected static function get_names(\cm_info $cm, array $ids): array {
        global $DB;
        $ids = array_unique(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        $viewfullnames = has_capability('moodle/site:viewfullnames', $cm->context);
        return array_map(fn($user) => fullname($user, $viewfullnames), $DB->get_records_list('user', 'id', $ids, '', $fields));
    }
}
