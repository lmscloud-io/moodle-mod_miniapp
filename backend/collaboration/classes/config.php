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

use mod_miniapp\api_exception;
use mod_miniapp\field_types;

/**
 * Configuration of a collaboration activity: its collections and the quota of files
 *
 * The configuration is decoded with objects as \stdClass, so that a JSON object and a list stay apart.
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config {
    /** @var string Field type: plain text, without HTML tags */
    public const TYPE_TEXT = field_types::TYPE_TEXT;

    /** @var string Field type: HTML, cleaned before it is stored */
    public const TYPE_HTML = field_types::TYPE_HTML;

    /** @var string Field type: any text, stored as it is sent, never to be shown as HTML */
    public const TYPE_RAWTEXT = field_types::TYPE_RAWTEXT;

    /** @var string Field type: a whole number */
    public const TYPE_INT = 'int';

    /** @var string Field type: a number */
    public const TYPE_NUMBER = 'number';

    /** @var string Field type: true or false */
    public const TYPE_BOOL = 'bool';

    /** @var string Field type: one of the strings in "options" */
    public const TYPE_CHOICE = 'choice';

    /** @var string Field type: files that the user uploads, kept with the item */
    public const TYPE_FILE = field_types::TYPE_FILE;

    /** @var array[] Allowed keys of each field type */
    public const TYPE_KEYS = [
        self::TYPE_TEXT => ['type', 'limit'],
        self::TYPE_HTML => ['type', 'limit'],
        self::TYPE_RAWTEXT => ['type', 'limit'],
        self::TYPE_INT => ['type', 'min', 'max'],
        self::TYPE_NUMBER => ['type', 'min', 'max'],
        self::TYPE_BOOL => ['type'],
        self::TYPE_CHOICE => ['type', 'options'],
        self::TYPE_FILE => ['type', 'accept', 'maxfiles', 'maxbytes'],
    ];

    /** @var string[] Field types that can be key fields */
    public const KEY_TYPES = [self::TYPE_TEXT, self::TYPE_INT, self::TYPE_CHOICE];

    /** @var string Who may write: the users with mod/miniapp:submit */
    public const WRITE_PARTICIPANTS = 'participants';

    /** @var string Who may write: the users with mod/miniapp:contribute */
    public const WRITE_CONTRIBUTORS = 'contributors';

    /** @var string Rule of "edit" and "delete": the items that the user created */
    public const RULE_OWN = 'own';

    /** @var string Rule of "edit" and "delete": every item */
    public const RULE_ANY = 'any';

    /** @var string Rule of "edit" and "delete": no item */
    public const RULE_NONE = 'none';

    /** @var string Entry of "visible" and "log.visible": who wrote the item last */
    public const AUTHOR = 'author';

    /** @var string Entry of "visible": who created the item */
    public const CREATOR = 'creator';

    /** @var string Entry of "visible": whether the current user created the item */
    public const MINE = 'mine';

    /** @var string Entry of "visible": when the item was created */
    public const TIMECREATED = 'timecreated';

    /** @var string Entry of "visible": when the item was changed last */
    public const TIMEMODIFIED = 'timemodified';

    /** @var string[] Entries of "visible" that are properties of the item, which teachers read only where listed */
    public const PROPERTIES = [self::MINE, self::TIMECREATED, self::TIMEMODIFIED];

    /** @var string Entry of "log.store": the key of the item */
    public const LOG_KEY = 'key';

    /** @var string Entry of "log.store": create, update or delete */
    public const LOG_ACTION = 'action';

    /** @var string Entry of "log.store": the time of the change */
    public const LOG_TIME = 'time';

    /** @var string[] Names that a field cannot have, because "visible" and "log" use them */
    public const RESERVED = [self::AUTHOR, self::CREATOR, self::MINE, self::TIMECREATED, self::TIMEMODIFIED, self::LOG_KEY,
        self::LOG_ACTION, self::LOG_TIME];

    /** @var string[] Allowed keys in the configuration */
    public const CONFIG_KEYS = ['collections', 'userquota', 'live', 'autolock'];

    /** @var string "live": the open pages get the number of each change and load the changes */
    public const LIVE_SYNC = 'sync';

    /** @var string "live": the open pages get each change in its event, see items::export_push() */
    public const LIVE_PUSH = 'push';

    /** @var string "live": the open pages update only when the app asks for it, with the call "refresh" */
    public const LIVE_OFF = 'off';

    /** @var string[] Allowed values of "live" */
    public const LIVE_MODES = [self::LIVE_SYNC, self::LIVE_PUSH, self::LIVE_OFF];

    /** @var int Maximum "autolock", in seconds */
    public const AUTOLOCK_MAX = 365 * DAYSECS;

    /** @var int "autolock" of a board with "live": "push" when the configuration names none, in seconds */
    public const PUSH_AUTOLOCK = 2 * HOURSECS;

    /** @var int Maximum "autolock" of a board with "live": "push", in seconds: a push reaches users who lost access */
    public const PUSH_AUTOLOCK_MAX = 9 * HOURSECS;

    /** @var string[] Allowed keys in a collection */
    public const COLLECTION_KEYS = ['id', 'fields', 'key', 'write', 'edit', 'delete', 'ratelimit', 'maxitems', 'visible',
        'preload', 'preloadfields', 'log'];

    /** @var string Pattern of the ids of collections and fields */
    public const ID_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /** @var int Maximum length of the id of a collection, the length of its column */
    public const COLLECTION_ID_MAX = 100;

    /** @var int Maximum "limit" of a text field */
    public const TEXT_LIMIT_MAX = 100000;

    /** @var int Default writes of a user in a collection in RATELIMIT_SECONDS */
    public const RATELIMIT_COUNT = 30;

    /** @var int Default seconds of the rate limit */
    public const RATELIMIT_SECONDS = 60;

    /** @var int Maximum "count" of the rate limit */
    public const RATELIMIT_COUNT_MAX = 1000;

    /** @var int Maximum "seconds" of the rate limit */
    public const RATELIMIT_SECONDS_MAX = DAYSECS;

    /** @var int Default "maxitems" */
    public const MAXITEMS = 1000;

    /** @var int Maximum "maxitems" */
    public const MAXITEMS_MAX = 10000;

    /** @var int Default "preload" */
    public const PRELOAD = 200;

    /** @var int Maximum size of the initial data, in characters */
    public const INITIAL_DATA_MAX = 1000000;

    /**
     * @var int Size of a preloaded field that is neither text nor files, or of a property, in characters, for the bound
     *     of the initial data
     */
    public const FIELD_SIZE = 20;

    /** @var int Size of each preloaded file, in characters, for its object and URL in the initial data */
    public const FILE_SIZE = 300;

    /** @var int Size of each preloaded item without its values, in characters, for its id and number */
    public const ITEM_SIZE = 50;

    /** @var int Size of a preloaded "author" or "creator", in characters, for the id and the name */
    public const USER_SIZE = 100;

    /** @var int Default quota of each user for files in the activity, in bytes */
    public const USERQUOTA = 104857600;

    /** @var int Maximum quota of each user for files in the activity, in bytes */
    public const USERQUOTA_MAX = 1073741824;

    /**
     * Constructor
     *
     * @param \stdClass[] $collections id => collection with every default filled in
     * @param int $userquota
     * @param string $live
     * @param int $autolock
     */
    protected function __construct(
        /** @var \stdClass[] id => collection, in their order */
        public readonly array $collections = [],
        /** @var int quota of each user for files in the activity, in bytes */
        public readonly int $userquota = self::USERQUOTA,
        /** @var string how the open pages update, one of LIVE_MODES */
        public readonly string $live = self::LIVE_SYNC,
        /** @var int seconds after which an open board locks, 0 for never, see \mod_miniapp\boards::is_locked() */
        public readonly int $autolock = 0,
    ) {
    }

    /**
     * Parses and validates the configuration
     *
     * @param string $json configuration as entered in the form, empty for an activity without collections
     * @return config
     * @throws api_exception with the message of the first problem found
     */
    public static function parse(string $json): config {
        if (trim($json) === '') {
            return new self();
        }
        $data = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new api_exception('The configuration is not valid JSON: ' . json_last_error_msg());
        }
        if (!$data instanceof \stdClass) {
            throw new api_exception('The configuration must be a JSON object.');
        }
        foreach (array_keys((array)$data) as $key) {
            if (!in_array($key, self::CONFIG_KEYS, true)) {
                throw new api_exception('Unknown key "' . $key . '" in the configuration. The allowed keys are: ' .
                    implode(', ', self::CONFIG_KEYS) . '.');
            }
        }
        $userquota = $data->userquota ?? self::USERQUOTA;
        if (!is_int($userquota) || $userquota < 1 || $userquota > self::USERQUOTA_MAX) {
            throw new api_exception('"userquota" must be a whole number of bytes from 1 to ' . self::USERQUOTA_MAX . '.');
        }
        $live = $data->live ?? self::LIVE_SYNC;
        if (!in_array($live, self::LIVE_MODES, true)) {
            throw new api_exception('"live" must be one of "' . implode('", "', self::LIVE_MODES) . '".');
        }
        if ($live === self::LIVE_PUSH) {
            $autolock = $data->autolock ?? self::PUSH_AUTOLOCK;
            if (!is_int($autolock) || $autolock < 1 || $autolock > self::PUSH_AUTOLOCK_MAX) {
                throw new api_exception('With "live": "push", "autolock" must be a number of seconds from 1 to ' .
                    self::PUSH_AUTOLOCK_MAX . ': a push reaches a user who lost access until the board locks.');
            }
        } else {
            $autolock = $data->autolock ?? 0;
            if (!is_int($autolock) || $autolock < 0 || $autolock > self::AUTOLOCK_MAX) {
                throw new api_exception('"autolock" must be a number of seconds from 0 to ' . self::AUTOLOCK_MAX . '.');
            }
        }
        $list = $data->collections ?? [];
        if (!is_array($list)) {
            throw new api_exception('"collections" must be a list of collections.');
        }

        $collections = [];
        foreach ($list as $index => $collection) {
            $id = $collection->id ?? null;
            $name = self::is_id($id) && strlen($id) <= self::COLLECTION_ID_MAX ? '"' . $id . '"' : '#' . ($index + 1);
            $error = self::validate_collection($collection, $collections);
            if ($error !== null) {
                throw new api_exception('Collection ' . $name . ': ' . $error);
            }
            $collections[$id] = self::fill_defaults($collection);
        }

        $size = array_sum(array_map([self::class, 'get_initial_data_size'], $collections));
        if ($size > self::INITIAL_DATA_MAX) {
            throw new api_exception('The initial data could have ' . $size . ' characters, more than ' .
                self::INITIAL_DATA_MAX . ': lower "preload" or the "limit" of the preloaded text fields, or leave fields ' .
                'out with "preloadfields".');
        }
        return new self($collections, $userquota, $live, $autolock);
    }

    /**
     * Validates a collection
     *
     * @param mixed $collection
     * @param \stdClass[] $previous the previous collections by id
     * @return string|null the problem, or null if the collection is valid
     */
    protected static function validate_collection(mixed $collection, array $previous): ?string {
        if (!$collection instanceof \stdClass) {
            return 'every collection must be a JSON object.';
        }
        if (!self::is_id($collection->id ?? null) || strlen($collection->id) > self::COLLECTION_ID_MAX) {
            return 'every collection needs an "id" of 1 to ' . self::COLLECTION_ID_MAX . ' letters, digits, underscores ' .
                'and hyphens.';
        }
        if (array_key_exists($collection->id, $previous)) {
            return 'another collection has the same id.';
        }
        foreach (array_keys((array)$collection) as $key) {
            if (!in_array($key, self::COLLECTION_KEYS, true)) {
                return 'unknown key "' . $key . '". The allowed keys are: ' . implode(', ', self::COLLECTION_KEYS) . '.';
            }
        }
        if (!($collection->fields ?? null) instanceof \stdClass) {
            return '"fields" must be a JSON object with the definition of each field.';
        }
        $fields = (array)$collection->fields;
        foreach ($fields as $id => $field) {
            if (($error = self::validate_field((string)$id, $field)) !== null) {
                return 'field "' . $id . '": ' . $error;
            }
        }

        $keytypes = array_keys(array_filter($fields, fn($field) => in_array($field->type, self::KEY_TYPES, true)));
        if (property_exists($collection, 'key') && !self::is_list_of($collection->key, $keytypes, true)) {
            return '"key" must be a non-empty list of different fields of the type "text", "int" or "choice".';
        }
        $write = [self::WRITE_PARTICIPANTS, self::WRITE_CONTRIBUTORS];
        if (property_exists($collection, 'write') && !self::is_list_of($collection->write, $write, true)) {
            return '"write" must be a non-empty list of different entries: "participants", "contributors".';
        }
        foreach (['edit', 'delete'] as $key) {
            $rules = [self::RULE_OWN, self::RULE_ANY, self::RULE_NONE];
            if (property_exists($collection, $key) && !in_array($collection->$key, $rules, true)) {
                return '"' . $key . '" must be "own", "any" or "none".';
            }
        }
        if (property_exists($collection, 'ratelimit') && !self::is_ratelimit($collection->ratelimit)) {
            return '"ratelimit" must be a JSON object with "count", a whole number from 1 to ' . self::RATELIMIT_COUNT_MAX .
                ', and "seconds", a whole number from 1 to ' . self::RATELIMIT_SECONDS_MAX . '.';
        }
        $maxitems = $collection->maxitems ?? self::MAXITEMS;
        if (!is_int($maxitems) || $maxitems < 1 || $maxitems > self::MAXITEMS_MAX) {
            return '"maxitems" must be a whole number from 1 to ' . self::MAXITEMS_MAX . '.';
        }
        $entries = array_merge(array_keys($fields), [self::AUTHOR, self::CREATOR], self::PROPERTIES);
        if (!self::is_list_of($collection->visible ?? null, $entries, false)) {
            return '"visible" is required: a list of different fields, with "author", "creator", "mine", "timecreated" ' .
                'and "timemodified" where the app uses them.';
        }
        $preload = $collection->preload ?? 0;
        if (!is_int($preload) || $preload < 0 || $preload > $maxitems) {
            return '"preload" must be a whole number from 0 to "maxitems".';
        }
        if (
            property_exists($collection, 'preloadfields')
            && !self::is_list_of($collection->preloadfields, $collection->visible, false)
        ) {
            return '"preloadfields" must be a list of different entries of "visible".';
        }
        return property_exists($collection, 'log') ? self::validate_log($collection->log, $fields) : null;
    }

    /**
     * Validates the definition of a field
     *
     * @param string $id
     * @param mixed $field
     * @return string|null the problem, or null if the field is valid
     */
    protected static function validate_field(string $id, mixed $field): ?string {
        if (!self::is_id($id) || in_array($id, self::RESERVED, true)) {
            return 'the id of a field must be letters, digits, underscores and hyphens, and not "author", "creator", ' .
                '"mine", "timecreated", "timemodified", "key", "action" or "time".';
        }
        if (!$field instanceof \stdClass) {
            return 'the definition must be a JSON object.';
        }
        if (!is_string($field->type ?? null) || !array_key_exists($field->type, self::TYPE_KEYS)) {
            return '"type" must be "text", "html", "rawtext", "int", "number", "bool", "choice" or "file".';
        }
        foreach (array_keys((array)$field) as $key) {
            if (!in_array($key, self::TYPE_KEYS[$field->type], true)) {
                return 'unknown key "' . $key . '". The allowed keys for this type are: ' .
                    implode(', ', self::TYPE_KEYS[$field->type]) . '.';
            }
        }

        if (in_array($field->type, field_types::TEXT_TYPES, true)) {
            $limit = $field->limit ?? field_types::TEXT_LIMIT;
            if (!is_int($limit) || $limit < 1 || $limit > self::TEXT_LIMIT_MAX) {
                return '"limit" must be a whole number from 1 to ' . self::TEXT_LIMIT_MAX . '.';
            }
        } else if ($field->type === self::TYPE_INT || $field->type === self::TYPE_NUMBER) {
            foreach (['min', 'max'] as $key) {
                if (!property_exists($field, $key)) {
                    continue;
                }
                if ($field->type === self::TYPE_INT && !is_int($field->$key)) {
                    return '"' . $key . '" must be a whole number.';
                }
                if (!is_int($field->$key) && !is_float($field->$key)) {
                    return '"' . $key . '" must be a number.';
                }
            }
            if (isset($field->min) && isset($field->max) && $field->min > $field->max) {
                return '"min" must not be greater than "max".';
            }
        } else if ($field->type === self::TYPE_CHOICE) {
            $options = $field->options ?? null;
            $valid = is_array($options) && $options && !array_filter($options, fn($option) => !is_string($option))
                && count(array_unique($options, SORT_STRING)) === count($options);
            if (!$valid) {
                return '"options" must be a non-empty list of different strings.';
            }
        } else if ($field->type === self::TYPE_FILE) {
            return field_types::check_file_definition($field);
        }
        return null;
    }

    /**
     * Validates the log of a collection
     *
     * @param mixed $log
     * @param \stdClass[] $fields the valid fields of the collection by id
     * @return string|null the problem, or null if the log is valid
     */
    protected static function validate_log(mixed $log, array $fields): ?string {
        if (
            !$log instanceof \stdClass || !property_exists($log, 'store')
            || array_diff(array_keys((array)$log), ['store', 'visible'])
        ) {
            return '"log" must be a JSON object with "store" and, optionally, "visible".';
        }
        $notfiles = array_keys(array_filter($fields, fn($field) => $field->type !== self::TYPE_FILE));
        if (!self::is_list_of($log->store, array_merge($notfiles, [self::LOG_KEY, self::LOG_ACTION, self::LOG_TIME]), true)) {
            return '"log.store" must be a non-empty list of different fields that are not files, and "key", "action" and ' .
                '"time".';
        }
        if (
            property_exists($log, 'visible')
            && !self::is_list_of($log->visible, array_merge($log->store, [self::AUTHOR]), false)
        ) {
            return '"log.visible" must be a list of different entries of "log.store", and "author".';
        }
        return null;
    }

    /**
     * A valid collection with every default filled in
     *
     * @param \stdClass $collection
     * @return \stdClass
     */
    protected static function fill_defaults(\stdClass $collection): \stdClass {
        $fields = [];
        foreach ((array)$collection->fields as $id => $field) {
            if (in_array($field->type, field_types::TEXT_TYPES, true)) {
                $field->limit = $field->limit ?? field_types::TEXT_LIMIT;
            }
            $fields[$id] = $field;
        }
        return (object)[
            'id' => $collection->id,
            'fields' => $fields,
            'key' => $collection->key ?? null,
            'write' => $collection->write ?? [self::WRITE_PARTICIPANTS],
            'edit' => $collection->edit ?? self::RULE_OWN,
            'delete' => $collection->delete ?? self::RULE_OWN,
            'ratelimit' => $collection->ratelimit
                ?? (object)['count' => self::RATELIMIT_COUNT, 'seconds' => self::RATELIMIT_SECONDS],
            'maxitems' => $collection->maxitems ?? self::MAXITEMS,
            'visible' => $collection->visible,
            'preload' => $collection->preload ?? min(self::PRELOAD, $collection->maxitems ?? self::MAXITEMS),
            'preloadfields' => $collection->preloadfields ?? $collection->visible,
            'log' => isset($collection->log)
                ? (object)['store' => $collection->log->store, 'visible' => $collection->log->visible ?? []]
                : null,
        ];
    }

    /**
     * The largest size of the initial data of a collection: its preloaded items with their fields at their limits,
     * and the author, the creator and the properties where they are preloaded
     *
     * @param \stdClass $collection a collection with its defaults
     * @return int characters
     */
    protected static function get_initial_data_size(\stdClass $collection): int {
        $size = self::ITEM_SIZE;
        foreach ($collection->preloadfields as $id) {
            $field = $collection->fields[$id] ?? null;
            if (in_array($id, [self::AUTHOR, self::CREATOR], true)) {
                $size += self::USER_SIZE;
            } else if (in_array($id, self::PROPERTIES, true)) {
                $size += self::FIELD_SIZE;
            } else if ($field) {
                if (in_array($field->type, field_types::TEXT_TYPES, true)) {
                    $size += $field->limit;
                } else if ($field->type === self::TYPE_FILE) {
                    $size += field_types::get_maxfiles($field) * self::FILE_SIZE;
                } else {
                    $size += self::FIELD_SIZE;
                }
            }
        }
        return $collection->preload * $size;
    }

    /**
     * Whether a value is a valid id of a collection or a field
     *
     * @param mixed $id
     * @return bool
     */
    protected static function is_id(mixed $id): bool {
        return is_string($id) && preg_match(self::ID_PATTERN, $id);
    }

    /**
     * Whether a value is a list of different entries from the allowed ones
     *
     * @param mixed $value
     * @param array $allowed
     * @param bool $nonempty whether the list needs an entry
     * @return bool
     */
    protected static function is_list_of(mixed $value, array $allowed, bool $nonempty): bool {
        if (!is_array($value) || ($nonempty && !$value)) {
            return false;
        }
        // Fields with numeric ids have integer keys in PHP arrays.
        $allowed = array_map('strval', $allowed);
        foreach ($value as $entry) {
            if (!is_string($entry) || !in_array($entry, $allowed, true)) {
                return false;
            }
        }
        return count(array_unique($value, SORT_STRING)) === count($value);
    }

    /**
     * Whether a value is a valid rate limit
     *
     * @param mixed $ratelimit
     * @return bool
     */
    protected static function is_ratelimit(mixed $ratelimit): bool {
        return $ratelimit instanceof \stdClass
            && !array_diff(array_keys((array)$ratelimit), ['count', 'seconds'])
            && is_int($ratelimit->count ?? null) && $ratelimit->count >= 1 && $ratelimit->count <= self::RATELIMIT_COUNT_MAX
            && is_int($ratelimit->seconds ?? null) && $ratelimit->seconds >= 1
            && $ratelimit->seconds <= self::RATELIMIT_SECONDS_MAX;
    }

    /**
     * The collection with this id
     *
     * @param string $id
     * @return \stdClass|null
     */
    public function get_collection(string $id): ?\stdClass {
        return $this->collections[$id] ?? null;
    }

    /**
     * The file fields of a collection
     *
     * @param \stdClass $collection
     * @return \stdClass[] id => definition
     */
    public static function get_file_fields(\stdClass $collection): array {
        return array_filter($collection->fields, fn($field) => $field->type === self::TYPE_FILE);
    }
}
