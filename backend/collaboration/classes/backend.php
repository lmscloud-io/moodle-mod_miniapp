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
use mod_miniapp\board_change;
use mod_miniapp\boards;
use mod_miniapp\constants;
use mod_miniapp\dates;
use mod_miniapp\event;
use mod_miniapp\field_types;
use mod_miniapp\files;
use mod_miniapp\grades;
use mod_miniapp\submissions;

/**
 * Collaboration backend: a shared board for each group, with changes that reach the other users in real time
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backend extends \mod_miniapp\backend {
    /** @var string[] Calls that need no board, so that the teacher lists and grades the participants of all groups */
    public const CALLS_WITHOUT_BOARD = ['participation', 'setgrades'];

    /** @var int Items that a read returns when the app gives no limit */
    public const READ_LIMIT = 100;

    /** @var int Largest limit of a read */
    public const READ_LIMIT_MAX = 1000;

    /** @var int Largest payload of an event with pushed changes, in bytes; a larger one is sent as the last number, and
     *     the pages sync */
    public const PUSH_MAX_SIZE = 16384;

    /** @var array[] the changes of a request, in their order: groupid, the channel of the open pages, and the payload,
     *     see change() */
    protected array $pings = [];

    /** @var config|false|null the configuration that a restore checks the user data against, false if it is not valid,
     *     null before it is read, see clean_restored_record() */
    protected config|false|null $restoreconfig = null;

    #[\Override]
    public static function get_import_format(): string {
        return 'a new item on the board of the entry\'s group, such as {"collection": "messages", "values": {"text": ' .
            '"Hello", "photo": [{"filename": "photo.jpg", "draftid": 123}]}}: the id of a collection, and the value of ' .
            'each field by its id, of the field\'s type. A file field has the files that the caller uploaded to their ' .
            'own draft area.';
    }

    #[\Override]
    public static function get_instructions(): string {
        return <<<'MD'
Keeps one shared board for each group, or one for the course without group mode. Everybody on a board reads and writes
the same items, and the changes of the others reach the open pages by themselves. Use it for a chat, a pixel board, pins
on a map, a noticeboard, a kanban board or a wiki. A participant's first write meets the completion "Make a submission".

**Configuration**: a JSON object with `collections`, and optionally `userquota` (see "Files"), `live` and `autolock`
(see "Live updates"). A collection is a set of items of one kind. Each collection has these keys and no others:

- `id`: letters, digits, `_` and `-`, unique. Every call names it as `collection`.
- `fields` (required): field id => definition. A field id has letters, digits, `_` and `-`, and is none of `author`,
  `creator`, `mine`, `timecreated`, `timemodified`, `key`, `action` and `time`. Each definition has a `type`:
  - `text`, `html` or `rawtext`, with `limit`, the maximum length, from 1 to 100000, 255 by default. Set it to what the
    field needs, and give the input the same `maxlength`. `text` is plain text and refuses an HTML tag (a `<` followed
    by a letter, `/`, `!` or `?`): use it for names, messages and labels. `html` is cleaned by the backend. `rawtext`
    is stored as sent: use it only for data that the app produces, such as a saved drawing.
  - `int` and `number`, with optional `min` and `max`; `bool`; `choice`, with `options`, a list of strings.
  - `file`, see "Files".
- `key`: the fields that identify an item, of the types `text`, `int` or `choice`. A write with the same values in them
  changes that item, so painting a pixel replaces it. Keys are compared exactly, after trimming. Without `key`, each
  write without an `id` adds an item.
- `write`: `["participants"]` (the default), `["contributors"]` or both. Participants are the students, whose writes
  are counted and graded; contributors are teachers who write without a grade, such as announcements.
- `edit` and `delete`: `"own"` (the default: the items that the user created), `"any"` or `"none"`, for the users that
  `write` allows. Writing to a key that another user created is an edit, so a pixel board or a wiki needs
  `"edit": "any"`.
- `ratelimit`: `{"count", "seconds"}`, at most `count` writes in `seconds` for each user; 30 in 60 by default. Set it
  to what a person does by hand, such as 5 messages in 10 seconds.
- `maxitems`: the most items on one board, 1000 by default, at most 10000. Deleted and hidden items do not count.
- `visible` (required): what everyone reads of an item: field ids, and `"author"` (who changed it last), `"creator"`,
  `"mine"`, `"timecreated"` and `"timemodified"` (see "Items"). List only what the app uses: a chat lists `"author"`
  and `"timecreated"`, a pixel board none of them. Teachers who view the submissions read everything.
- `preload`: how many of the most recently changed items the initial data has, from 0 to `maxitems`, 200 by default.
- `preloadfields`: the entries of `visible` that the preloaded items and `changes` have, all of them by default. A
  wiki preloads the titles, and reads the content of a page when the user opens it.
- `log`: a history of the changes, see "The log". Leave it out unless the app shows a history.

Example, a chat:

```json
{"collections": [{"id": "messages", "fields": {"text": {"type": "text", "limit": 500}},
  "write": ["participants", "contributors"], "ratelimit": {"count": 5, "seconds": 10}, "visible": ["text", "author"]}]}
```

A pixel board:

```json
{"collections": [{"id": "pixels", "key": ["x", "y"],
  "fields": {"x": {"type": "int", "min": 0, "max": 31}, "y": {"type": "int", "min": 0, "max": 31},
    "colour": {"type": "choice", "options": ["red", "blue", "green"]}},
  "edit": "any", "ratelimit": {"count": 1, "seconds": 5}, "maxitems": 1024, "preload": 1024,
  "visible": ["x", "y", "colour"]}]}
```

**Items** are `{"id", "seq", "values"}`, with `author`, `creator`, `mine`, `timecreated` and `timemodified` where
`visible` lists them. `values` has the visible fields that have a value. `author` and `creator` are `{"id", "name"}`,
and missing after the data of the user was deleted. `mine` is true on the user's own items, also when authors are
hidden: list it with the rule `"own"`, to offer editing and deleting. `seq` changes with every change of the item;
times are Unix times. Sort the items as the app shows them, such as by `id`, or by `timecreated` in a chat.

**Student view and teacher view.** `miniapp.ready()` gives `{"collections", "can", "locked", "live", "nogroup",
"noboard", "overallgrade"}`:

- `collections`: collection id => `{"items", "more"}`, the most recently changed first. Read the rest with `read`.
- `can`: `participate` (a student, whose writes count), `contribute`, `write` (the ids of the collections in which the
  user may write), `hide`, `lock`, `clear` and `viewall` (a teacher who reads everything). Offer each action only to
  the users who may do it.
- `locked`: a locked board takes no writes and no deletions; hiding still works. It is locked by `lock`, outside the
  dates of the activity and after `autolock`. Show it, and disable the editing.
- `live`: true while the page updates by itself, see "Live updates".
- `nogroup`: true for a student in no group under a group mode: show a message such as "You are not in a group". With
  visible groups they still read the board of the group selected above the frame, where `noboard` is false: show it
  read-only.
- `noboard`: true for a teacher who selected "All participants" above the frame, and for a student in no group under
  separate groups. Ask the teacher to select a group; only grading works there.
- `overallgrade`: see "Grades".

The group selector above the frame chooses the board, and every call acts on the board of the page.

**Changes.** Register the handler when the app starts, next to `miniapp.ready()`: a message that arrives before is
lost.

```js
miniapp.on("changes", ({items, deleted, cleared, locked, live}) => { /* apply them */ });
```

Apply `cleared` first: the collections whose items were all deleted. Then apply `deleted` and `items` by `id`, both
collection id => items, with only the collections that changed. `items` replace the items with the same `id`. `deleted`
are markers `{"id", "seq", "deleted": true, "hidden"}` for most users: remove the item, or show "Hidden by a moderator"
when `hidden` is true. `locked` and `live` are the new state; a message may change only them. Apply the result of the
user's own call at once. Keep the copy of an item with the higher `seq`. With the same `seq`, add the fields of the new
copy to the one you have: a result has every entry of `visible`, `changes` only those of `preloadfields`.

**Live updates.** `"live"` in the configuration is:

- `"sync"`, the default: an open page gets every change within a few seconds.
- `"push"`: every change reaches the open pages within a second. Use it for a board that many people change while they
  watch, such as a chat or a pixel board during a lesson. A push reaches every page that opened the board since its
  last lock, also of a user who lost access, so a push board always locks after `autolock`, 7200 seconds when the
  configuration names none, at most 32400. Never use it for content that some users of the course must not read.
- `"off"`: a page gets the changes only when the app calls `refresh`. Use it for a board that people do not watch
  while others write, such as a noticeboard.

A page does not update by itself with `"off"`, on a locked board, on a site without the plugin that sends the updates,
and for guests: `live` is false then. Whenever it is false, show a button that calls `miniapp.call("refresh")`.
`autolock`, in seconds, locks the board that long after its first change, after the opening time of the activity when
that is later, and after each unlock: use it for a board that closes after a lesson.

**Calls.** A refused call rejects with an Error whose message is for the user: show it as text.

- `miniapp.call("write", {"collection": "messages", "values": {"text": "Hello"}})` creates an item, or changes the item
  with the same key. `{"collection", "id", "values"}` changes the item with that `id`; key fields never change. Fields
  left out keep their values; null or an empty text removes a value. With `"seq"`, the `seq` of the item as the app
  last read it, the write is refused when somebody else changed the item since: a wiki sends it; then show the
  message, read the item again and let the user merge. It returns the item.
- `miniapp.call("delete", {"collection", "id"})` deletes an item under the rule `delete`, and returns it as the user
  reads it, a marker for most users.
- `miniapp.call("read", {"collection", "since", "key", "author", "before", "limit", "fields", "deleted"})`, all but
  `collection` optional, returns `{"items", "more"}`: the active items, the most recently changed first, `limit` of
  them (100 by default, at most 1000), sometimes fewer or more: rely on `more`. `before` is a `seq`: give the smallest
  one you have, to page back. `key` is an object with the values of the key fields; `author` a user id, only where
  `visible` lists `"author"`, or the user's own id; `fields` the entries of `visible` to return. `since`, a `seq`,
  returns the changes after it, the oldest first, with markers. `"deleted": true`, for `viewall` only, adds the
  deleted and hidden items with their values, `"deleted": true`, `hidden`, `stateuser` (`{"id", "name"}`, who deleted
  or hid it) and `timestate`: read hidden items this way to let teachers show them again.
- `miniapp.call("hide", {"collection", "id"})` hides an item of anybody, and returns it as the user reads it.
  `{"collection", "author"}` hides every item of that user id on the board, and returns `{"seq", "items"}`, with `items`
  a list of items: apply them. Hiding by author needs `"author"` in `visible`, or `viewall`.
  `miniapp.call("unhide", {"collection", "id"})` shows a hidden item again, and returns it. Both need `can.hide`.
  Hidden items are deleted after 30 days.
- `miniapp.call("lock", {"locked": true})` locks the board, false unlocks it; it returns `{"seq", "locked"}`. Needs
  `can.lock`.
- `miniapp.call("refresh")` brings the page up to date with a `changes` message, and resolves then.
- `miniapp.call("clear", {"collection"})` deletes every item of the collection on this board, with the deleted and
  hidden ones, and returns `{"seq"}`: remove the items yourself. Needs `can.clear`. The counts of the students and
  their completion stay.
- The page asks the user to confirm `clear` and hiding by author. When the user cancels, the call rejects with the
  code `cancelled`: show nothing then.

**Files.** A field `{"type": "file", "accept": ["web_image"], "maxfiles": 1, "maxbytes": 2097152}` holds files.
`accept` (required) lists Moodle file types, such as `["web_image"]`, `["web_audio"]`, `["web_video"]`, `["document"]`
or `["*"]`. `maxfiles` is from 1 to 20, 1 by default; `maxbytes` is the size of each file, the course limit by
default. A file field cannot be a key field, nor in the log.

- Upload each file with `miniapp.upload(file, {filename, onprogress})`, record with `miniapp.record({video, prompt,
  maxseconds, maxbytes, onprogress})`, or take a photo with `miniapp.photo({prompt, onprogress})`, and write the field
  as the list of its files: the uploads as they returned, and the files to keep as the item gave them, `{"filename",
  "filesize", "mimetype", "url"}`. A file left out is deleted; an empty list or null removes them all.
- `userquota` is the size of the files of each user in the activity, in bytes, 100 MB by default, at most 1 GB. The
  files of deleted and hidden items count until they are deleted after 30 days.
- Resize photos before uploading them: draw the photo on a canvas with its longest side at most 1600 px, and upload
  `canvas.toBlob(callback, "image/jpeg", 0.85)` with a name ending in `.jpg`.
- Show an image with `<img/>`, audio with `<audio controls></audio>` and video with `<video controls></video>`, with the
  `url` as `src`, and any other file as a link to its `url`. A `url` works until the end of the next day.

**The log** keeps every change of an item, for a history such as the revisions of a wiki page:
`"log": {"store": ["key", "content", "action", "time"], "visible": ["key", "content", "time", "author"]}`. `store`
lists what is kept of each change: fields, `"key"` (the key fields), `"action"` ("create", "update" or "delete") and
`"time"`. `visible` lists what everyone reads, among `store` and `"author"`; without it, only teachers read the log.
`miniapp.call("log", {"collection", "key", "author", "from", "to", "before", "limit"})` returns `{"entries", "more"}`,
the newest first, each `{"id", "item", "seq", "values", "action", "time", "author"}` as far as they are readable;
`before` is the `id` of an entry, `from` and `to` are times. The filters `from` and `to` need `"time"` among what the
user reads of the log, and an `author` other than the user needs `"author"`. With `"count": true` it returns
`{"counts"}`, a list of `{"author", "action", "count"}`. The log of a hidden item is hidden from the users without
`viewall`. Restore an old revision by writing its content.

**Grades.** Students get `overallgrade` in the initial data, `{"grade", "maxgrade", "comment", "studentdata",
"overridden"}`, or null when there is nothing to show. `grade` and `comment` are null until the teacher releases the
grade, and while it is hidden in the gradebook; `studentdata` comes in all cases. `overridden` is true when the grade
was set in the gradebook: say so. A new grade shows after a reload, never in `changes`.

The teacher view also gets `cangrade`, `maxgrade` (in points, 0 when the activity is not graded in points) and
`students`: every participant of the selected group, or of all the groups that the teacher sees, also those who never
wrote. Each student has `userid` and `fullname`; the teacher's grade, with `grade` (in points, also a draft), `comment`,
`released`, `graderdata` (null for a user who cannot grade), `studentdata`, `grader`, `timegraded` and `timemodified`,
all null and `released` false when the teacher saved nothing for the student; `finalgrade`, the grade in the gradebook
that counts, or null, and `overridden`; `counts`, collection id => `{"writes", "hidden"}`, the student's creations and
changes in the whole activity and how many of their items moderators hid; and `lastwrite`, a time or null. Show which
grades are drafts, released or overridden.

- `miniapp.call("participation")` returns `{"students"}`.
MD . "\n" . grades::get_instructions() . "\n" . <<<'MD'
- Here `setgrades` returns `{"students"}`: replace the list. Offer grading with `cangrade`; the grade and its release
  need a `maxgrade` above 0, while the data fields and the comment work without. Without it, give feedback in
  `studentdata`: the comment reaches the student only with a released grade.
- `participation` and `setgrades` work in the teacher view only, also on a page without a board.

**Showing what users wrote.** Show `text` and `rawtext` values, names, filenames and comments as text (`textContent`,
or the `value` of a form field), never as HTML, and never inside attributes or code. Only `html` values may go in
`innerHTML`. Show the picture of an `author` or a `creator` with `miniapp.userpicture(author.id)`.

**Settings to recommend**: a group mode for a board for each group; the completion "Make a submission"; the grade type
"Point" and "Receive a grade" when the teacher grades each student; for a `push` board, the opening and closing time
of the lesson, or a teacher who locks the board after it.
MD;
    }

    /**
     * Without tool_realtime, or without a plugin of it that is set up, the boards update only after a refresh
     *
     * @return string|null
     */
    #[\Override]
    public static function get_warning(): ?string {
        if ((int)get_config('tool_realtime', 'version') < realtime::REQUIRED_VERSION || !realtime::is_set_up()) {
            return get_string('realtimeunavailable', 'miniappbackend_collaboration', realtime::REQUIRED_RELEASE);
        }
        return null;
    }

    #[\Override]
    public function validate_config(string $config, int $miniappid = 0): ?string {
        try {
            $parsed = config::parse($config);
            if ($miniappid) {
                self::check_config_change($miniappid, $parsed);
            }
        } catch (\moodle_exception $e) {
            return $e->getMessage();
        }
        return null;
    }

    /**
     * Refuses a configuration that the stored items would not fit
     *
     * A collection with items, in any state, keeps its fields, their types and its key until it is cleared.
     *
     * @param int $miniappid
     * @param config $config the new configuration
     * @throws api_exception if a collection with items changes its fields, their types or its key
     */
    protected static function check_config_change(int $miniappid, config $config): void {
        global $DB;
        $stored = $DB->get_record('miniapp', ['id' => $miniappid], 'backend, backendconfig');
        if (!$stored || $stored->backend !== 'collaboration') {
            return;
        }
        try {
            $old = config::parse((string)$stored->backendconfig);
        } catch (\moodle_exception $e) {
            return;
        }
        foreach ($old->collections as $id => $collection) {
            $new = $config->get_collection((string)$id);
            $kept = $new && $new->key === $collection->key;
            foreach ($collection->fields as $fieldid => $field) {
                $kept = $kept && isset($new->fields[$fieldid]) && $new->fields[$fieldid]->type === $field->type;
            }
            if (!$kept && $DB->record_exists('miniapp_item', ['miniappid' => $miniappid, 'collection' => (string)$id])) {
                throw new api_exception('The collection "' . $id . '" has items, so it keeps its fields, their types and ' .
                    'its "key". Clear it on every board first.');
            }
        }
    }

    #[\Override]
    public function allows_submissions(): bool {
        return true;
    }

    #[\Override]
    public function show_group_selector(\cm_info $cm): bool {
        return true;
    }

    #[\Override]
    public function get_page_module(): string {
        return 'miniappbackend_collaboration/page';
    }

    /**
     * The largest file that the user can upload: the largest limit of the file fields in the collections that the
     * user can write to on a board, as a participant or a contributor
     *
     * @param \cm_info $cm
     * @param string $view
     * @return int the size in bytes, 0 if the user writes to no file field
     */
    #[\Override]
    public function get_upload_limit(\cm_info $cm, string $view): int {
        try {
            $config = $this->get_config();
        } catch (\moodle_exception $e) {
            return 0;
        }
        $participant = submissions::can_submit($cm);
        $contributor = has_capability('mod/miniapp:contribute', $cm->context);
        $filelimit = items::get_file_limit($cm);
        $limit = 0;
        foreach ($config->collections as $collection) {
            if (
                ($participant && in_array(config::WRITE_PARTICIPANTS, $collection->write, true))
                || ($contributor && in_array(config::WRITE_CONTRIBUTORS, $collection->write, true))
            ) {
                foreach (config::get_file_fields($collection) as $field) {
                    $limit = max($limit, field_types::get_maxbytes($field, $filelimit));
                }
            }
        }
        return $limit;
    }

    /**
     * Whether the current user can open a file of an item: on a board that the user can open, of an item that is
     * neither deleted nor hidden, in a visible field; users with mod/miniapp:viewsubmissions open every file
     *
     * The board comes from the item, never from the session.
     *
     * @param \cm_info $cm
     * @param string $filearea
     * @param int $itemid
     * @param string $filename
     * @return bool
     */
    #[\Override]
    public function can_view_app_file(\cm_info $cm, string $filearea, int $itemid, string $filename): bool {
        global $DB;
        if ($filearea !== constants::ITEM_FILEAREA) {
            return false;
        }
        try {
            $item = $DB->get_record('miniapp_item', ['id' => $itemid, 'miniappid' => $cm->instance]);
            $board = $item ? $DB->get_record('miniapp_board', ['id' => $item->boardid]) : null;
            $collection = $board ? $this->get_config()->get_collection($item->collection) : null;
            $access = $collection ? new access($cm, (int)$board->groupid) : null;
        } catch (\moodle_exception $e) {
            return false;
        }
        if (!$access) {
            return false;
        }
        $viewall = $access->can_view_all();
        if ((int)$item->state !== constants::ITEM_ACTIVE && !$viewall) {
            return false;
        }
        $data = json_decode($item->data, true) ?: [];
        foreach (array_keys(config::get_file_fields($collection)) as $id) {
            if (in_array($filename, items::get_filenames($collection, [$id => $data[$id] ?? []]), true)) {
                return $viewall || in_array((string)$id, $collection->visible, true);
            }
        }
        return false;
    }

    #[\Override]
    public function get_page_group(\cm_info $cm): int {
        return groups_get_activity_groupmode($cm) ? (int)groups_get_activity_group($cm, true) : 0;
    }

    /**
     * Options for the page module: the board's sequence number and state, the channel that the page is on, and what
     * the page needs to apply pushed changes
     *
     * A page that updates by itself subscribes to the board's channel here. A change between reading the board and
     * subscribing reaches the page with its first sync, a few seconds after it starts. A page without a board gets
     * the number 0 and no updates.
     *
     * @param \cm_info $cm
     * @param string $view
     * @return array seq, noboard, the state of get_state(), hash (of the channel when the page is subscribed to it),
     *     userid, viewall (whether the user reads what only teachers read) and mine (the ids of the collections whose
     *     changes have "mine")
     */
    #[\Override]
    public function get_page_module_options(\cm_info $cm, string $view): array {
        global $USER;
        $groupid = $this->get_page_group($cm);
        $mine = array_filter(
            $this->get_config()->collections,
            fn($collection) => in_array(config::MINE, $collection->preloadfields, true)
        );
        $user = [
            'userid' => (int)$USER->id,
            'viewall' => has_capability('mod/miniapp:viewsubmissions', $cm->context),
            'mine' => array_values(array_map(fn($collection) => $collection->id, $mine)),
        ];
        if (!access::has_board($cm, $groupid)) {
            return ['seq' => 0, 'noboard' => true, 'locked' => false, 'live' => false, 'push' => false, 'channel' => null,
                'timer' => null, 'board' => null, 'fileurl' => null, 'hash' => null] + $user;
        }
        $board = boards::get_board($cm->instance, $groupid);
        $state = $this->get_state($cm, $board);
        $hash = $state['live'] ? $this->get_realtime()->subscribe($cm, $groupid, $state['channel']) : null;
        $state['live'] = $hash !== null;
        return ['seq' => (int)($board->seq ?? 0), 'noboard' => false] + $state + ['hash' => $hash] + $user;
    }

    /**
     * The state of a board that the page module follows, in its options and in every sync answer
     *
     * @param \cm_info $cm
     * @param \stdClass|null $board the row of the board, null before its first change
     * @return array locked, live (whether the page can update by itself: see is_live()), push (whether the events
     *     carry the changes, see get_push()), channel (the details of the board's channel, see realtime::get_details()),
     *     timer (the seconds until the clock locks or opens the board, or null, see boards::next_clock_change()), board
     *     (the id of the board, null before its first change) and fileurl (the URL that replaces the placeholder in
     *     pushed changes, with the key of the user, see files::store_urls(); null without push)
     */
    protected function get_state(\cm_info $cm, ?\stdClass $board): array {
        $locked = $this->is_locked($board);
        $push = $this->get_config()->live === config::LIVE_PUSH;
        return [
            'locked' => $locked,
            'live' => !$locked && $this->is_live(),
            'push' => $push,
            'channel' => realtime::get_details($this->miniapp, $cm, $board),
            'timer' => boards::next_clock_change($this->miniapp, $board, $this->get_config()->autolock),
            'board' => $board ? (int)$board->id : null,
            'fileurl' => $push ? files::get_base_url($cm) : null,
        ];
    }

    /**
     * Initial data of the app
     *
     * @param \cm_info $cm
     * @param string $view
     * @return array with collections (id => items, the newest first with the fields of "preloadfields", and more,
     *     whether the board has more), can (what the user can do on the board), locked, live, nogroup (a participant
     *     in no group), noboard (a page without a board) and overallgrade (the user's part of their grade, for a user
     *     who can submit); the teacher view adds cangrade, maxgrade (0 when the activity is not graded in points) and
     *     students, see get_students()
     */
    #[\Override]
    public function get_init_data(\cm_info $cm, string $view): mixed {
        global $USER;
        $groupid = $this->get_page_group($cm);
        $access = access::has_board($cm, $groupid) ? new access($cm, $groupid) : null;
        $board = $access ? boards::get_board($cm->instance, $groupid) : null;
        $config = $this->get_config();
        $write = $access ? array_filter($config->collections, fn($collection) => $access->can_write($collection)) : [];
        $data = [
            'collections' => $access ? $this->get_initial_items($cm, $access) : new \stdClass(),
            'can' => [
                'participate' => $access?->is_participant() ?? false,
                'contribute' => $access?->is_contributor() ?? false,
                'write' => array_values(array_map(fn($collection) => $collection->id, $write)),
                'hide' => $access?->can_hide() ?? false,
                'lock' => $access?->can_lock() ?? false,
                'clear' => $access?->can_clear() ?? false,
                'viewall' => has_capability('mod/miniapp:viewsubmissions', $cm->context),
            ],
            'locked' => $this->is_locked($board),
            'live' => $access && !$this->is_locked($board) && $this->is_live(),
            'nogroup' => access::is_without_group($cm),
            'noboard' => $access === null,
            'overallgrade' => submissions::can_submit($cm) ? grades::export_for_student($this->miniapp, $USER->id) : null,
        ];
        if ($view === constants::VIEW_TEACHER) {
            $data += [
                'cangrade' => has_capability('mod/miniapp:grade', $cm->context),
                'maxgrade' => max(0, (int)$this->miniapp->grade),
                'students' => $this->get_students($cm, $groupid),
            ];
        }
        return $data;
    }

    /**
     * The participants of the page's group with their grades and their participation in the whole activity
     *
     * @param \cm_info $cm
     * @param int $groupid the group of the page, 0 for every group that the user can see
     * @return array[] each as submissions::get_participants() gives it, with comment in place of feedback, and counts
     *     (collection id => writes and hidden, for the whole activity) and lastwrite (the time of the last write, or
     *     null), from the finished submission
     */
    protected function get_students(\cm_info $cm, int $groupid): array {
        global $DB;
        $collections = array_map(fn($collection) => $collection->id, $this->get_config()->collections);
        $submissions = $DB->get_records_menu(
            'miniapp_submission',
            ['miniappid' => $cm->instance, 'status' => constants::SUBMISSION_STATUS_FINISHED],
            '',
            'userid, data'
        );
        return array_map(function (array $participant) use ($collections, $submissions): array {
            $data = submissions::decode($submissions[$participant['userid']] ?? null);
            $counts = [];
            $lastwrite = 0;
            foreach ($collections as $collection) {
                $collectioncounts = participation::get_counts(is_array($data) ? $data : [], $collection);
                $counts[$collection] = ['writes' => $collectioncounts['writes'], 'hidden' => $collectioncounts['hidden']];
                $lastwrite = max($lastwrite, (int)$collectioncounts['last']);
            }
            return [
                'userid' => $participant['userid'],
                'fullname' => $participant['fullname'],
                'grade' => $participant['grade'],
                'comment' => $participant['feedback'],
                'released' => $participant['released'],
                'graderdata' => $participant['graderdata'],
                'studentdata' => $participant['studentdata'],
                'grader' => $participant['grader'],
                'timegraded' => $participant['timegraded'],
                'timemodified' => $participant['timemodified'],
                'finalgrade' => $participant['finalgrade'],
                'overridden' => $participant['overridden'],
                'counts' => (object)$counts,
                'lastwrite' => $lastwrite ?: null,
            ];
        }, submissions::get_participants($cm, $groupid));
    }

    /**
     * Handles a call of the teacher view that needs no board: "participation", or "setgrades" as in the questionnaire
     *
     * @param \cm_info $cm
     * @param string $view
     * @param int $groupid the group of the page, 0 for every group that the user can see
     * @param string $action
     * @param mixed $data for "setgrades", see grades::handle_call()
     * @return array students, see get_students()
     */
    protected function handle_teacher_call(\cm_info $cm, string $view, int $groupid, string $action, mixed $data): array {
        if ($view !== constants::VIEW_TEACHER) {
            throw new api_exception('The backend does not support the action "' . $action . '".');
        }
        if ($action === 'setgrades') {
            grades::handle_call($cm, $this->miniapp, $data);
        }
        return ['students' => $this->get_students($cm, $groupid)];
    }

    /**
     * The newest items of each collection, with the fields of "preloadfields", as the initial data gives them
     *
     * @param \cm_info $cm
     * @param access $access
     * @return \stdClass collection id => ['items' => array[], the newest first, 'more' => whether the board has more]
     */
    protected function get_initial_items(\cm_info $cm, access $access): \stdClass {
        $board = boards::get_board($cm->instance, $access->groupid);
        $collections = new \stdClass();
        foreach ($this->get_config()->collections as $collection) {
            $filters = ['limit' => $collection->preload + 1];
            $items = $collection->preload ? boards::read($cm->instance, $access->groupid, $collection->id, $filters) : [];
            $more = $collection->preload ? count($items) > $collection->preload
                : $board && boards::count_active($board->id, $collection->id) > 0;
            $items = array_slice($items, 0, $collection->preload);
            $collections->{$collection->id} = [
                'items' => items::export_list($cm, $access, $collection, $items, $collection->preloadfields),
                'more' => $more,
            ];
        }
        return $collections;
    }

    /**
     * The changes of a board since a number, as the page module posts them to the app
     *
     * Items come with the fields of "preloadfields", as in the initial data. A page that is too far behind, see
     * boards::get_changes(), gets every collection as cleared and the items of the initial data.
     *
     * @param \cm_info $cm
     * @param access $access
     * @param int $since the number up to which the page has every change
     * @return array seq, locked, items (changed items, by number), deleted (deleted and hidden items, markers for
     *     most users), both \stdClass of collection id => items, and cleared (the ids of the collections cleared since
     *     then)
     */
    public function get_changes(\cm_info $cm, access $access, int $since): array {
        $config = $this->get_config();
        $changes = boards::get_changes($cm->instance, $access->groupid, $since);
        if ($changes === null) {
            $board = boards::get_board($cm->instance, $access->groupid);
            $items = new \stdClass();
            foreach ($this->get_initial_items($cm, $access) as $id => $collection) {
                if ($collection['items']) {
                    $items->$id = $collection['items'];
                }
            }
            return [
                'seq' => (int)($board->seq ?? 0),
                'items' => $items,
                'deleted' => new \stdClass(),
                'cleared' => array_values(array_map(fn($collection) => $collection->id, $config->collections)),
            ] + $this->get_state($cm, $board);
        }
        $bycollection = [];
        foreach ($changes['items'] as $item) {
            $bycollection[$item->collection][] = $item;
        }
        $items = new \stdClass();
        $deleted = new \stdClass();
        foreach ($bycollection as $id => $records) {
            if (!$collection = $config->get_collection((string)$id)) {
                continue;
            }
            foreach (items::export_list($cm, $access, $collection, $records, $collection->preloadfields) as $export) {
                if (empty($export['deleted'])) {
                    $items->{$id}[] = $export;
                } else {
                    $deleted->{$id}[] = $export;
                }
            }
        }
        return [
            'seq' => $changes['seq'],
            'items' => $items,
            'deleted' => $deleted,
            'cleared' => $changes['cleared'],
        ] + $this->get_state($cm, $changes['board']);
    }

    /**
     * The answer of a sync: the changes of the board since a number, and its state
     *
     * The board's row is read first: when its number is the page's, no item is loaded.
     *
     * @param \cm_info $cm
     * @param access $access
     * @param int $since the number up to which the page has every change
     * @return array see get_changes()
     */
    public function sync(\cm_info $cm, access $access, int $since): array {
        $board = boards::get_board($cm->instance, $access->groupid);
        if ((int)($board->seq ?? 0) !== $since) {
            return $this->get_changes($cm, $access, $since);
        }
        return ['seq' => $since, 'items' => new \stdClass(), 'deleted' => new \stdClass(), 'cleared' => []]
            + $this->get_state($cm, $board);
    }

    /**
     * Registers the current channel of a board in the session, for a page that has loaded and joins it
     *
     * The page then subscribes with the data, see tool_realtime/api.
     *
     * @param \cm_info $cm
     * @param access $access
     * @return array channel (the details of the board's channel), hash (of the channel) and subscription (the data
     *     for the page), both null when the page cannot update by itself: see is_live()
     */
    public function register_subscription(\cm_info $cm, access $access): array {
        $board = boards::get_board($cm->instance, $access->groupid);
        $channel = realtime::get_details($this->miniapp, $cm, $board);
        $registered = null;
        if (!$this->is_locked($board) && $this->is_live()) {
            $registered = $this->get_realtime()->register($cm, $access->groupid, $channel);
        }
        return ['channel' => $channel, 'hash' => $registered['hash'] ?? null,
            'subscription' => $registered['subscription'] ?? null];
    }

    /**
     * Checks the user data that a restore brings against the configuration, as the writes of the app are checked
     *
     * Without a valid configuration nothing is kept. A submission is the first attempt and keeps the counts of its
     * user, see participation::clean(). An item of a collection keeps the values that pass, see items::clean_stored(),
     * and is left out without its key fields, whose key is computed again. An entry of the log is kept for a
     * collection with a log, with the values that pass and only a known action.
     *
     * @param string $table
     * @param \stdClass $record
     * @return \stdClass|null
     */
    #[\Override]
    public function clean_restored_record(string $table, \stdClass $record): ?\stdClass {
        if ($this->restoreconfig === null) {
            try {
                $this->restoreconfig = $this->get_config();
            } catch (\moodle_exception $e) {
                $this->restoreconfig = false;
            }
        }
        if (!$this->restoreconfig) {
            return null;
        }
        if ($table === 'miniapp_board') {
            return $record;
        }
        if ($table === 'miniapp_submission') {
            if ((int)$record->attempt !== 1) {
                return null;
            }
            $data = submissions::decode($record->data);
            $record->data = $data === null ? null : json_encode(participation::clean($data));
            return $record;
        }
        $collection = $this->restoreconfig->get_collection((string)$record->collection);
        if ($table === 'miniapp_item' && $collection) {
            $values = items::clean_stored($collection, json_decode((string)$record->data, true), false);
            if ($values === null) {
                return null;
            }
            $record->data = json_encode((object)$values);
            if ($collection->key) {
                $record->itemkey = items::get_itemkey($collection, $values);
            }
            return $record;
        }
        if ($table === 'miniapp_itemlog' && $collection && $collection->log) {
            $values = $record->data === null ? [] :
                items::clean_stored($collection, json_decode((string)$record->data, true), true);
            $record->data = $values ? json_encode((object)$values) : null;
            $actions = [items::ACTION_CREATE, items::ACTION_UPDATE, items::ACTION_DELETE];
            $record->action = in_array($record->action, $actions, true) ? $record->action : null;
            return $record;
        }
        return null;
    }

    /**
     * Checks an entry of an import: a new item on the board of its group, which the user creates and writes
     *
     * The values are checked as a write of the user, under the collection's rule of who can write, its key and its
     * maximum number of items, counting the entries before it. A key of an active item is refused: the import never
     * changes an item. The rate limit and the lock of the board do not apply.
     *
     * @param \cm_info $cm
     * @param array $entry see \mod_miniapp\backend::prepare_import_entry(); data has collection and values, as the
     *     call "write" without id and seq, with uploads for the file fields
     * @param array $prepared
     * @return array with userid, groupid, time, collection, itemkey and values
     */
    #[\Override]
    public function prepare_import_entry(\cm_info $cm, array $entry, array $prepared): array {
        global $DB;
        $data = $entry['data'];
        $valid = is_array($data) && is_string($data['collection'] ?? null) && is_array($data['values'] ?? null)
            && !array_diff(array_keys($data), ['collection', 'values']);
        if (!$valid) {
            throw new api_exception('The data must be an object such as {"collection": "posts", "values": {"text": ' .
                '"Hello"}}.');
        }
        ['userid' => $userid, 'groupid' => $groupid] = $entry;
        if (!access::has_board($cm, $groupid)) {
            throw new api_exception('Give one of the user\'s groups when the activity has groups, and no group when it ' .
                'has none.');
        }
        $collection = $this->get_call_collection($data['collection']);
        $canwrite = in_array(config::WRITE_PARTICIPANTS, $collection->write, true)
            || (in_array(config::WRITE_CONTRIBUTORS, $collection->write, true)
                && has_capability('mod/miniapp:contribute', $cm->context, $userid));
        if (!$canwrite) {
            throw new api_exception('The user cannot write in the collection "' . $collection->id . '".');
        }
        $values = files::store_urls(items::clean_values($collection, $data['values'], false), $cm);
        foreach (array_keys(config::get_file_fields($collection)) as $id) {
            foreach ($values[$id] ?? [] as $file) {
                if (!isset($file['draftid'])) {
                    throw new \moodle_exception('valuefilenotfound', 'mod_miniapp', '', $file['filename']);
                }
            }
        }
        items::check_uploads($cm, $collection, $values, true);
        $values = array_filter($values, fn($value) => $value !== null);
        $itemkey = items::get_itemkey($collection, $values);

        $board = boards::get_board($cm->instance, $groupid);
        $same = array_filter($prepared, fn($other) => $other['groupid'] === $groupid
            && $other['collection'] === $collection->id);
        $params = ['boardid' => $board->id ?? 0, 'collection' => $collection->id, 'itemkey' => $itemkey,
            'state' => constants::ITEM_ACTIVE];
        if (
            $collection->key && (in_array($itemkey, array_column($same, 'itemkey'), true)
                || ($board && $DB->record_exists('miniapp_item', $params)))
        ) {
            throw new api_exception('The collection "' . $collection->id . '" already has an item with this key on the ' .
                'board: the import does not change items.');
        }
        $active = $board ? boards::count_active((int)$board->id, $collection->id) : 0;
        if ($active + count($same) >= $collection->maxitems) {
            $a = ['collection' => $collection->id, 'max' => $collection->maxitems];
            throw new \moodle_exception('maxitems', 'miniappbackend_collaboration', '', $a);
        }
        return ['userid' => $userid, 'groupid' => $groupid, 'time' => $entry['time'], 'collection' => $collection->id,
            'itemkey' => $itemkey, 'values' => $values];
    }

    /**
     * Stores each prepared entry of an import as a new item, in a change of the board of its group
     *
     * The boards are locked first, in the order of their groups, and then the submissions of the users, the order of
     * a write. The checks of the key and of the maximum number of items run again under the lock.
     *
     * @param \cm_info $cm
     * @param array[] $prepared as prepare_import_entry() returned them
     * @return callable runs what the changes registered for after the commit, and tells the open pages
     */
    #[\Override]
    public function store_import(\cm_info $cm, array $prepared): ?callable {
        $config = $this->get_config();
        $groupids = array_unique(array_column($prepared, 'groupid'));
        sort($groupids);
        $changes = [];
        foreach ($groupids as $groupid) {
            $changes[$groupid] = boards::start_change($cm, $groupid);
        }
        $submissions = [];
        $counts = [];
        foreach ($changes as $groupid => $change) {
            $entries = array_filter($prepared, fn($entry) => $entry['groupid'] === $groupid);
            $this->with_ping($cm, $groupid, $change, function (board_change $change) use (
                $cm,
                $config,
                $groupid,
                $entries,
                &$submissions,
                &$counts
) {
                foreach ($entries as $entry) {
                    ['userid' => $userid, 'time' => $time, 'itemkey' => $itemkey, 'values' => $values] = $entry;
                    if (!isset($submissions[$userid])) {
                        submissions::prepare_shared($cm, $userid);
                        $submissions[$userid] = submissions::lock_shared($cm, $userid);
                        if (!$submissions[$userid]) {
                            throw new \moodle_exception('invalidrecord', 'error', '', 'miniapp_submission');
                        }
                        $counts[$userid] = submissions::decode($submissions[$userid]->data) ?? [];
                    }
                    $collection = $config->get_collection($entry['collection']);
                    $row = $collection->key ? $change->get_item($collection->id, $itemkey) : null;
                    if ($row && (int)$row->state === constants::ITEM_ACTIVE) {
                        throw new api_exception('The collection "' . $collection->id . '" already has an item with this ' .
                            'key on the board: the import does not change items.');
                    }
                    if (boards::count_active($change->board->id, $collection->id) >= $collection->maxitems) {
                        $a = ['collection' => $collection->id, 'max' => $collection->maxitems];
                        throw new \moodle_exception('maxitems', 'miniappbackend_collaboration', '', $a);
                    }
                    $itemid = $row ? (int)$row->id : 0;
                    if (!$itemid && items::has_uploads($collection, $values)) {
                        $itemid = (int)$change->save_item($collection->id, $itemkey, [], $userid, $time)->id;
                    }
                    $previous = $row ? items::get_filenames($collection, json_decode($row->data, true) ?: []) : [];
                    $values = items::store_files($change, $cm, $collection, $itemid, $values, [], $previous, PHP_INT_MAX);
                    $saved = $change->save_item($collection->id, $itemkey, $values, $userid, $time);
                    items::add_log($change, $collection, $saved, items::ACTION_CREATE, $userid, $time);
                    $counts[$userid] = participation::count_import($counts[$userid], $collection->id, $time);
                    $other = ['collection' => $collection->id];
                    event\item_imported::create_from_item($cm, (int)$saved->id, $groupid, $userid, $other)->trigger();
                }
            });
        }
        $needsgrading = (int)($this->miniapp->grade ?? 0) > 0;
        foreach ($submissions as $userid => $submission) {
            submissions::save_shared($submission, $counts[$userid], true, $needsgrading);
        }
        return function () use ($cm, $changes) {
            foreach ($changes as $change) {
                $change->run_after_commit();
            }
            $this->send_pings($cm);
        };
    }

    /**
     * Tells the open pages of each board of the activity to sync and join the board's new channel
     *
     * The event goes to the old channel of every board that may have open pages, also of a group whose board has no
     * row yet. A locked board has none.
     *
     * @param \cm_info $cm
     * @param \stdClass $old the record of the activity before the change, with the old channel version
     * @param \stdClass[] $boards the rows of the activity's boards before the change
     */
    #[\Override]
    public function channels_moved(\cm_info $cm, \stdClass $old, array $boards): void {
        if (!realtime::is_set_up() || $this->get_config()->live === config::LIVE_OFF) {
            return;
        }
        $rows = [];
        foreach ($boards as $board) {
            $rows[(int)$board->groupid] = $board;
        }
        $groupids = [0];
        if (groups_get_activity_groupmode($cm)) {
            $groupids = array_keys(groups_get_all_groups($cm->course, 0, $cm->groupingid, 'g.id'));
        }
        foreach ($groupids as $groupid) {
            $board = $rows[$groupid] ?? null;
            if (!$this->is_locked($board)) {
                $this->get_realtime()->notify($cm, $groupid, realtime::get_details($old, $cm, $board), null);
            }
        }
    }

    /**
     * A change of "live" or "autolock" moves the open pages to new channels
     *
     * @param \stdClass $old the record of the activity before the change
     * @param \stdClass $new the record of the activity after the change
     * @return bool
     */
    #[\Override]
    public function changes_channels(\stdClass $old, \stdClass $new): bool {
        if ($old->backend !== $new->backend) {
            return false;
        }
        try {
            $before = config::parse((string)$old->backendconfig);
            $after = config::parse((string)$new->backendconfig);
        } catch (\moodle_exception $e) {
            return false;
        }
        return $before->live !== $after->live || $before->autolock !== $after->autolock;
    }

    /**
     * Handles the calls of a request on the board of the page
     *
     * The calls on the board share one access for the page's group, and are refused on a page without a board.
     * The calls in CALLS_WITHOUT_BOARD go to handle_teacher_call().
     *
     * After the calls, each channel gets one event for the changes of the request: with "push" their payloads, as
     * {"changes": [...]} when there are several, and otherwise the last number.
     *
     * @param \cm_info $cm
     * @param string $view
     * @param array[] $calls
     * @param int $groupid the group of the page
     * @return array[]
     */
    #[\Override]
    public function handle_calls(\cm_info $cm, string $view, array $calls, int $groupid = 0): array {
        $access = null;
        $this->pings = [];
        $results = [];
        foreach ($calls as $call) {
            try {
                if (in_array($call['action'], self::CALLS_WITHOUT_BOARD, true)) {
                    $result = $this->handle_teacher_call($cm, $view, $groupid, $call['action'], $call['data']);
                } else {
                    if (!access::has_board($cm, $groupid)) {
                        throw new \moodle_exception('noboard', 'miniappbackend_collaboration');
                    }
                    $access = $access ?? new access($cm, $groupid);
                    $result = $this->handle_board_call($cm, $view, $access, $call['action'], $call['data']);
                }
                $results[] = ['result' => $result];
            } catch (\coding_exception $e) {
                throw $e;
            } catch (\moodle_exception $e) {
                $results[] = ['error' => $e->getMessage(), 'code' => \mod_miniapp\error_codes::get($e)];
            }
        }
        $this->send_pings($cm);
        return $results;
    }

    /**
     * Sends the events of the changes that were committed, one for each channel, see handle_calls()
     *
     * @param \cm_info $cm
     */
    protected function send_pings(\cm_info $cm): void {
        $events = [];
        foreach ($this->pings as ['groupid' => $pinggroupid, 'channel' => $channel, 'payload' => $payload]) {
            $events[$channel] ??= ['groupid' => $pinggroupid, 'payloads' => []];
            $events[$channel]['payloads'][] = $payload;
        }
        $this->pings = [];
        $push = $this->get_config()->live === config::LIVE_PUSH;
        foreach ($events as $channel => ['groupid' => $pinggroupid, 'payloads' => $payloads]) {
            $last = ['seq' => end($payloads)['seq']];
            $payload = !$push ? $last : (count($payloads) === 1 ? $payloads[0] : ['changes' => $payloads]);
            if (strlen(json_encode($payload)) > self::PUSH_MAX_SIZE) {
                $payload = $last;
            }
            $this->get_realtime()->notify($cm, $pinggroupid, (string)$channel, $payload);
        }
    }

    /**
     * Handles a call of the app on the board of the page
     *
     * @param \cm_info $cm
     * @param string $view constants::VIEW_STUDENT or constants::VIEW_TEACHER
     * @param access $access what the user can do on the board
     * @param string $action
     * @param mixed $data data of the call, decoded from JSON with arrays for objects
     * @return mixed result for the app
     * @throws \moodle_exception the app receives its message as the error of the call
     */
    protected function handle_board_call(\cm_info $cm, string $view, access $access, string $action, mixed $data): mixed {
        switch ($action) {
            case 'write':
                return $this->write($cm, $access, $this->check_call(
                    $action,
                    $data,
                    ['collection', 'values'],
                    ['id' => 'is_int', 'seq' => 'is_int']
                ));
            case 'delete':
                return $this->delete($cm, $access, $this->check_call($action, $data, ['collection', 'id'], []));
            case 'read':
                return $this->read($cm, $access, $this->check_call($action, $data, ['collection'], [
                    'since' => 'is_int', 'before' => 'is_int', 'author' => 'is_int', 'key' => 'is_array',
                    'deleted' => 'is_bool',
                    'limit' => fn($limit) => is_int($limit) && $limit >= 1 && $limit <= self::READ_LIMIT_MAX,
                    'fields' => fn($fields) => is_array($fields) && array_is_list($fields)
                        && !array_filter($fields, fn($field) => !is_string($field)),
                ]));
            case 'hide':
                return $this->hide($cm, $access, $this->check_call($action, $data, ['collection'], [
                    'id' => 'is_int', 'author' => 'is_int',
                ]));
            case 'unhide':
                return $this->unhide($cm, $access, $this->check_call($action, $data, ['collection', 'id'], []));
            case 'lock':
                return $this->lock($cm, $access, $this->check_call($action, $data, ['locked'], []));
            case 'clear':
                return $this->clear($cm, $access, $this->check_call($action, $data, ['collection'], []));
            case 'log':
                return $this->log($cm, $access, $this->check_call($action, $data, ['collection'], [
                    'key' => 'is_array', 'author' => 'is_int', 'from' => 'is_int', 'to' => 'is_int', 'before' => 'is_int',
                    'limit' => fn($limit) => is_int($limit) && $limit >= 1 && $limit <= self::READ_LIMIT_MAX,
                    'count' => 'is_bool',
                ]));
        }
        throw new api_exception('The backend does not support the action "' . $action . '".');
    }

    /**
     * Checks the shape of the data of a call
     *
     * @param string $action
     * @param mixed $data
     * @param string[] $required keys that the call needs: "collection" a string, "id" an integer, "values" an array,
     *     "locked" a boolean
     * @param callable[] $optional other keys, each with the check of its value
     * @return array the data
     * @throws api_exception if the data is not valid
     */
    protected function check_call(string $action, mixed $data, array $required, array $optional): array {
        $checks = array_intersect_key(
            ['collection' => 'is_string', 'id' => 'is_int', 'values' => 'is_array', 'locked' => 'is_bool'],
            array_flip($required)
        ) + $optional;
        $valid = is_array($data) && !array_diff(array_keys($data), array_keys($checks));
        foreach ($valid ? $checks : [] as $key => $check) {
            $isrequired = in_array($key, $required, true);
            $valid = $valid && (array_key_exists($key, $data) ? $check($data[$key]) : !$isrequired);
        }
        if (!$valid) {
            throw new api_exception('The data of the call "' . $action . '" is not valid.');
        }
        return $data;
    }

    /**
     * The collection of a call
     *
     * @param string $id
     * @return \stdClass
     * @throws api_exception if the collection does not exist
     */
    protected function get_call_collection(string $id): \stdClass {
        $collection = $this->get_config()->get_collection($id);
        if (!$collection) {
            throw new api_exception('Unknown collection "' . $id . '".');
        }
        return $collection;
    }

    /**
     * Checks the rule "edit" or "delete" of a collection for an item
     *
     * @param string $rule config::RULE_OWN (created by the user), RULE_ANY or RULE_NONE
     * @param \stdClass $item
     * @param int $userid
     * @param string $error the string of the refusal
     * @throws \moodle_exception
     */
    protected static function check_rule(string $rule, \stdClass $item, int $userid, string $error): void {
        $own = $item->creatorid && (int)$item->creatorid === $userid;
        if ($rule !== config::RULE_ANY && !($rule === config::RULE_OWN && $own)) {
            throw new \moodle_exception($error, 'miniappbackend_collaboration');
        }
    }

    /**
     * The call "write": creates or changes an item
     *
     * In a collection with a key, the key fields of the values choose the item; with "id", the item with this id.
     * On a change, the fields left out keep their values. With "seq", the write fails when the item changed since.
     *
     * @param \cm_info $cm
     * @param access $access
     * @param array $data collection, values, id (optional), seq (optional)
     * @return array the item as the user reads it, with its new sequence number
     */
    protected function write(\cm_info $cm, access $access, array $data): array {
        global $USER;
        $collection = $this->get_call_collection($data['collection']);
        if (!$access->can_write($collection)) {
            throw new \moodle_exception('nowrite', 'miniappbackend_collaboration', '', $collection->id);
        }
        $id = $data['id'] ?? null;
        $values = files::store_urls(items::clean_values($collection, $data['values'], $id !== null), $cm);
        items::check_uploads($cm, $collection, $values);
        $quota = $this->get_config()->userquota;
        $userid = (int)$USER->id;
        $participant = $access->is_participant();
        $needsgrading = $participant && (int)($this->miniapp->grade ?? 0) > 0;
        submissions::prepare_shared($cm, $userid);

        $item = $this->change($cm, $access->groupid, function (board_change $change) use (
            $cm,
            $collection,
            $data,
            $id,
            $values,
            $userid,
            $participant,
            $needsgrading,
            $quota
) {
            $submission = submissions::lock_shared($cm, $userid);
            if (!$submission) {
                throw new \moodle_exception('invalidrecord', 'error', '', 'miniapp_submission');
            }
            if ($this->is_locked($change->board)) {
                throw new \moodle_exception('boardlocked', 'miniappbackend_collaboration');
            }
            $counts = participation::check_and_count(submissions::decode($submission->data) ?? [], $collection, time());

            if ($id !== null) {
                $item = $change->get_item_by_id($id);
                if (!$item || $item->collection !== $collection->id || (int)$item->state !== constants::ITEM_ACTIVE) {
                    throw new \moodle_exception('itemnotfound', 'miniappbackend_collaboration');
                }
                $itemkey = $item->itemkey;
                $row = $item;
            } else {
                $itemkey = items::get_itemkey($collection, $values);
                $row = $collection->key ? $change->get_item($collection->id, $itemkey) : null;
                $item = $row && (int)$row->state === constants::ITEM_ACTIVE ? $row : null;
            }
            if ($item) {
                self::check_rule($collection->edit, $item, $userid, 'noedit');
                $values = array_replace(json_decode($item->data, true) ?: [], $values);
            } else if (boards::count_active($change->board->id, $collection->id) >= $collection->maxitems) {
                $a = ['collection' => $collection->id, 'max' => $collection->maxitems];
                throw new \moodle_exception('maxitems', 'miniappbackend_collaboration', '', $a);
            }
            if (isset($data['seq']) && (!$item || (int)$item->seq !== $data['seq'])) {
                throw new \moodle_exception('itemchanged', 'miniappbackend_collaboration');
            }
            $values = array_filter($values, fn($value) => $value !== null);
            if ($id !== null && $collection->key && items::get_itemkey($collection, $values) !== $itemkey) {
                throw new api_exception('The values of the key fields of an item cannot change.');
            }

            $itemid = $row ? (int)$row->id : 0;
            if (!$itemid && items::has_uploads($collection, $values)) {
                $itemid = (int)$change->save_item($collection->id, $itemkey, [], $userid)->id;
            }
            $values = items::store_files(
                $change,
                $cm,
                $collection,
                $itemid,
                $values,
                $item ? (json_decode($item->data, true) ?: []) : [],
                $row ? items::get_filenames($collection, json_decode($row->data, true) ?: []) : [],
                $quota
            );
            $saved = $change->save_item($collection->id, $itemkey, $values, $userid);
            items::add_log($change, $collection, $saved, $item ? items::ACTION_UPDATE : items::ACTION_CREATE, $userid);
            $finishes = $participant && $submission->status === constants::SUBMISSION_STATUS_INPROGRESS;
            $submission = submissions::save_shared($submission, $counts, $participant, $needsgrading);
            if ($finishes) {
                $change->after_commit(fn() => submissions::finished_shared($cm, $submission));
            }
            return $saved;
        });
        return items::export($cm, $access, $collection, $item);
    }

    /**
     * The call "delete": deletes an item under the rule "delete" of its collection
     *
     * @param \cm_info $cm
     * @param access $access
     * @param array $data collection, id
     * @return array the deleted item as the user reads it, a marker for most users
     */
    protected function delete(\cm_info $cm, access $access, array $data): array {
        global $USER;
        $collection = $this->get_call_collection($data['collection']);
        if (!$access->can_write($collection)) {
            throw new \moodle_exception('nowrite', 'miniappbackend_collaboration', '', $collection->id);
        }
        $userid = (int)$USER->id;
        $item = $this->change($cm, $access->groupid, function (board_change $change) use ($collection, $data, $userid) {
            if ($this->is_locked($change->board)) {
                throw new \moodle_exception('boardlocked', 'miniappbackend_collaboration');
            }
            $item = $change->get_item_by_id($data['id']);
            if (!$item || $item->collection !== $collection->id || (int)$item->state !== constants::ITEM_ACTIVE) {
                throw new \moodle_exception('itemnotfound', 'miniappbackend_collaboration');
            }
            self::check_rule($collection->delete, $item, $userid, 'nodelete');
            $deleted = $change->set_state($item, constants::ITEM_DELETED, $userid);
            items::add_log($change, $collection, $deleted, items::ACTION_DELETE, $userid);
            return $deleted;
        });
        return items::export($cm, $access, $collection, $item);
    }

    /**
     * The call "read": items of a collection on the board
     *
     * With "since", the items changed after this number, the oldest change first, with the markers of the deleted
     * and hidden ones; otherwise the active items, the newest first, before the number "before".
     *
     * @param \cm_info $cm
     * @param access $access
     * @param array $data collection, and optionally since, before, key (the values of the key fields), author (a user
     *     id), limit, fields (the entries of "visible" to return), deleted (true to add the deleted and hidden items)
     * @return array items, and more: whether more items match
     */
    protected function read(\cm_info $cm, access $access, array $data): array {
        global $USER;
        $collection = $this->get_call_collection($data['collection']);
        $limit = $data['limit'] ?? self::READ_LIMIT;
        $filters = array_intersect_key($data, ['since' => 1, 'before' => 1]);
        if (isset($data['author'])) {
            $visible = in_array(config::AUTHOR, $collection->visible, true);
            if ($data['author'] !== (int)$USER->id && !$visible && !$access->can_view_all()) {
                throw new api_exception('Authors are not visible in this collection: you can only read your own items by ' .
                    'author.');
            }
            $filters['authorid'] = $data['author'];
        }
        if (isset($data['key'])) {
            $filters['itemkey'] = $this->get_call_itemkey($cm, 'read', $collection, $data['key']);
        }
        if (!empty($data['deleted']) && !$access->can_view_all()) {
            throw new \moodle_exception('nodeleted', 'miniappbackend_collaboration');
        }
        if (!empty($data['deleted']) || isset($data['since'])) {
            $filters['states'] = [constants::ITEM_ACTIVE, constants::ITEM_DELETED, constants::ITEM_HIDDEN];
        }
        $page = boards::read_page($cm->instance, $access->groupid, $collection->id, $filters, $limit);
        return [
            'items' => items::export_list($cm, $access, $collection, $page['items'], $data['fields'] ?? null),
            'more' => $page['more'],
        ];
    }

    /**
     * The key of the item that a call names by the values of its key fields
     *
     * @param \cm_info $cm
     * @param string $action
     * @param \stdClass $collection
     * @param array $key field id => value, for the key fields only
     * @return string
     * @throws api_exception if the collection has no key or the data is not valid
     * @throws \moodle_exception a refused value
     */
    protected function get_call_itemkey(\cm_info $cm, string $action, \stdClass $collection, array $key): string {
        if (!$collection->key) {
            throw new api_exception('The collection "' . $collection->id . '" has no key.');
        }
        if (array_diff(array_keys($key), $collection->key)) {
            throw new api_exception('The data of the call "' . $action . '" is not valid.');
        }
        return items::get_itemkey($collection, files::store_urls(items::clean_values($collection, $key, false), $cm));
    }

    /**
     * The call "hide": hides an item, or all active items of an author in the collection, on a locked board too
     *
     * The author's submission counts the hidden items; an author who is 0 or has no submission gets no count.
     *
     * @param \cm_info $cm
     * @param access $access
     * @param array $data collection, and either id or author (a user id)
     * @return array with "id", the hidden item as the user reads it; with "author", seq and items
     */
    protected function hide(\cm_info $cm, access $access, array $data): array {
        global $USER;
        if (!$access->can_hide()) {
            throw new \moodle_exception('nohide', 'miniappbackend_collaboration');
        }
        if (isset($data['id']) === isset($data['author'])) {
            throw new api_exception('The data of the call "hide" is not valid.');
        }
        $collection = $this->get_call_collection($data['collection']);
        $byauthor = isset($data['author']);
        if ($byauthor && !in_array(config::AUTHOR, $collection->visible, true) && !$access->can_view_all()) {
            throw new \moodle_exception('nohideauthor', 'miniappbackend_collaboration');
        }
        $userid = (int)$USER->id;
        [$seq, $hidden] = $this->change($cm, $access->groupid, function (board_change $change) use (
            $cm,
            $access,
            $collection,
            $data,
            $byauthor,
            $userid
) {
            if ($byauthor) {
                $authorid = $data['author'];
                $items = boards::read($cm->instance, $access->groupid, $collection->id, ['authorid' => $authorid]);
            } else {
                $item = $change->get_item_by_id($data['id']);
                if (!$item || $item->collection !== $collection->id || (int)$item->state !== constants::ITEM_ACTIVE) {
                    throw new \moodle_exception('itemnotfound', 'miniappbackend_collaboration');
                }
                $authorid = (int)$item->authorid;
                $items = [$item];
            }
            $hidden = array_map(fn($item) => $change->set_state($item, constants::ITEM_HIDDEN, $userid), $items);
            if ($hidden) {
                self::count_hidden($cm, $collection->id, $authorid, count($hidden));
                $other = ['collection' => $collection->id] + ($byauthor ? [] : ['itemid' => (int)$item->id]);
                $event = event\items_hidden::create_from_cm($cm, $access->groupid, count($hidden), $authorid, $other);
                $change->after_commit(fn() => $event->trigger());
            }
            return [(int)$change->board->seq, $hidden];
        });
        $items = items::export_list($cm, $access, $collection, $hidden);
        return $byauthor ? ['seq' => $seq, 'items' => $items] : $items[0];
    }

    /**
     * The call "unhide": shows a hidden item again, with its values, creator and author, on a locked board too, unless
     * the collection is full
     *
     * @param \cm_info $cm
     * @param access $access
     * @param array $data collection, id
     * @return array the item as the user reads it
     */
    protected function unhide(\cm_info $cm, access $access, array $data): array {
        global $USER;
        if (!$access->can_hide()) {
            throw new \moodle_exception('nohide', 'miniappbackend_collaboration');
        }
        $collection = $this->get_call_collection($data['collection']);
        $userid = (int)$USER->id;
        $groupid = $access->groupid;
        $item = $this->change($cm, $groupid, function (board_change $change) use ($cm, $groupid, $collection, $data, $userid) {
            $item = $change->get_item_by_id($data['id']);
            if (!$item || $item->collection !== $collection->id || (int)$item->state !== constants::ITEM_HIDDEN) {
                throw new \moodle_exception('itemnotfound', 'miniappbackend_collaboration');
            }
            if (boards::count_active($change->board->id, $collection->id) >= $collection->maxitems) {
                $a = ['collection' => $collection->id, 'max' => $collection->maxitems];
                throw new \moodle_exception('maxitems', 'miniappbackend_collaboration', '', $a);
            }
            $shown = $change->set_state($item, constants::ITEM_ACTIVE, $userid);
            self::count_hidden($cm, $collection->id, (int)$item->authorid, -1);
            $other = ['collection' => $collection->id, 'itemid' => (int)$item->id];
            $event = event\items_shown::create_from_cm($cm, $groupid, 1, (int)$item->authorid, $other);
            $change->after_commit(fn() => $event->trigger());
            return $shown;
        });
        return items::export($cm, $access, $collection, $item);
    }

    /**
     * Changes the number of an author's items that moderators hid, in the author's submission, locked after the board
     *
     * @param \cm_info $cm
     * @param string $collection
     * @param int $authorid 0 for no author: no count
     * @param int $delta
     */
    protected static function count_hidden(\cm_info $cm, string $collection, int $authorid, int $delta): void {
        $submission = $authorid ? submissions::lock_shared($cm, $authorid) : null;
        if ($submission) {
            $data = participation::add_hidden(submissions::decode($submission->data) ?? [], $collection, $delta);
            submissions::save_shared($submission, $data, false, false);
        }
    }

    /**
     * Whether a board is locked, see boards::is_locked()
     *
     * @param \stdClass|null $board the row of the board, null before its first change
     * @return bool
     */
    public function is_locked(?\stdClass $board): bool {
        return boards::is_locked($this->miniapp, $board, $this->get_config()->autolock);
    }

    /**
     * The call "lock": locks or unlocks the board by hand; outside the dates of the activity it cannot be unlocked
     *
     * @param \cm_info $cm
     * @param access $access
     * @param array $data locked
     * @return array seq and locked
     */
    protected function lock(\cm_info $cm, access $access, array $data): array {
        if (!$access->can_lock()) {
            throw new \moodle_exception('nolock', 'miniappbackend_collaboration');
        }
        if (!$data['locked'] && !dates::is_open($this->miniapp)) {
            throw new \moodle_exception('activityclosed', 'mod_miniapp');
        }
        [$seq, $locked] = $this->change($cm, $access->groupid, function (board_change $change) use ($cm, $data) {
            $change->set_locked($data['locked']);
            $event = $data['locked'] ? event\board_locked::create_from_board($cm, $change->board)
                : event\board_unlocked::create_from_board($cm, $change->board);
            $change->after_commit(fn() => $event->trigger());
            return [(int)$change->board->seq, $this->is_locked($change->board)];
        });
        return ['seq' => $seq, 'locked' => $locked];
    }

    /**
     * The call "clear": deletes the items of a collection on the board, in every state, with their log
     *
     * @param \cm_info $cm
     * @param access $access
     * @param array $data collection
     * @return array seq
     */
    protected function clear(\cm_info $cm, access $access, array $data): array {
        if (!$access->can_clear()) {
            throw new \moodle_exception('noclear', 'miniappbackend_collaboration');
        }
        $collection = $this->get_call_collection($data['collection']);
        $seq = $this->change($cm, $access->groupid, function (board_change $change) use ($cm, $collection) {
            $change->clear($collection->id);
            $event = event\board_cleared::create_from_board($cm, $change->board, ['collection' => $collection->id]);
            $change->after_commit(fn() => $event->trigger());
            return (int)$change->board->seq;
        });
        return ['seq' => $seq];
    }

    /**
     * The call "log": entries of the log of a collection on the board, the newest first, or their counts
     *
     * Users with mod/miniapp:viewsubmissions read everything stored; everyone else reads the entries of "visible",
     * and not the entries that are hidden with their item.
     *
     * @param \cm_info $cm
     * @param access $access
     * @param array $data collection, and optionally key (the values of the key fields), author (a user id), from
     *     and to (times), before (an entry id), limit, count (true for the counts by author and action)
     * @return array entries and more (whether more entries match), or counts
     */
    protected function log(\cm_info $cm, access $access, array $data): array {
        global $USER;
        $collection = $this->get_call_collection($data['collection']);
        if (!$collection->log) {
            throw new \moodle_exception('nolog', 'miniappbackend_collaboration', '', $collection->id);
        }
        $viewall = $access->can_view_all();
        $readable = $viewall ? array_merge($collection->log->store, [config::AUTHOR]) : $collection->log->visible;
        if (!$readable) {
            throw new \moodle_exception('nologaccess', 'miniappbackend_collaboration', '', $collection->id);
        }
        $filters = array_intersect_key($data, ['from' => 1, 'to' => 1, 'before' => 1]) + ['hiddenfor' => !$viewall];
        if ((isset($data['from']) || isset($data['to'])) && !in_array(config::LOG_TIME, $readable, true)) {
            throw new api_exception('Times are not visible in the log of this collection: you cannot filter it by time.');
        }
        if (isset($data['author'])) {
            if ($data['author'] !== (int)$USER->id && !in_array(config::AUTHOR, $readable, true)) {
                throw new api_exception('Authors are not visible in the log of this collection: you can only read your ' .
                    'own changes by author.');
            }
            $filters['userid'] = $data['author'];
        }
        $count = !empty($data['count']);
        if (isset($data['key'])) {
            $states = [constants::ITEM_ACTIVE, constants::ITEM_DELETED, constants::ITEM_HIDDEN];
            $itemkey = $this->get_call_itemkey($cm, 'log', $collection, $data['key']);
            $items = boards::read($cm->instance, $access->groupid, $collection->id, ['itemkey' => $itemkey,
                'states' => $states, 'limit' => 1]);
            if (!$items) {
                return $count ? ['counts' => []] : ['entries' => [], 'more' => false];
            }
            $filters['itemid'] = (int)$items[0]->id;
        }
        if ($count) {
            $rows = boards::count_log($cm->instance, $access->groupid, $collection->id, $filters);
            return ['counts' => items::export_log_counts($cm, $readable, $rows)];
        }
        $limit = $data['limit'] ?? self::READ_LIMIT;
        $entries = boards::read_log($cm->instance, $access->groupid, $collection->id, $filters + ['limit' => $limit + 1]);
        return [
            'entries' => items::export_log($cm, $collection, $readable, array_slice($entries, 0, $limit)),
            'more' => count($entries) > $limit,
        ];
    }

    /**
     * The configuration of the activity
     *
     * @return config
     * @throws \moodle_exception if the configuration is not valid
     */
    protected function get_config(): config {
        return config::parse((string)($this->miniapp->backendconfig ?? ''));
    }

    /**
     * Whether the pages of the current user can update by themselves while the board is open
     *
     * Not when "live" is "off", without tool_realtime or a plugin of it that is set up, and for users whom it does
     * not serve, such as guests.
     *
     * @return bool
     */
    protected function is_live(): bool {
        return $this->get_config()->live !== config::LIVE_OFF && realtime::can_subscribe();
    }

    /**
     * Changes the board in one transaction, see boards::change(), and keeps the event of the change for the open pages
     *
     * The event goes to the channel that the pages were on before the change, so that a lock is the last event there.
     * A board that was locked before the change has no open pages to tell: an unlock is not published, and neither
     * is a change of a locked board, such as hiding an item. handle_calls() sends the events of the changes that were
     * committed, after the calls.
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param callable $callback receives the board_change
     * @return mixed what the callback returned
     */
    protected function change(\cm_info $cm, int $groupid, callable $callback): mixed {
        return boards::change($cm, $groupid, fn(board_change $change) => $this->with_ping($cm, $groupid, $change, $callback));
    }

    /**
     * Runs a change of a board, and registers the event for its open pages, see change()
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param board_change $change
     * @param callable $callback receives the board_change
     * @return mixed what the callback returned
     */
    protected function with_ping(\cm_info $cm, int $groupid, board_change $change, callable $callback): mixed {
        $live = $this->get_config()->live;
        $open = !$this->is_locked($change->board) && $live !== config::LIVE_OFF;
        $channel = realtime::get_details($this->miniapp, $cm, $change->board);
        $result = $callback($change);
        if ($open) {
            $payload = $live === config::LIVE_PUSH ? $this->get_push($cm, $change) : ['seq' => (int)$change->board->seq];
            $ping = ['groupid' => $groupid, 'channel' => $channel, 'payload' => $payload];
            $change->after_commit(function () use ($ping) {
                $this->pings[] = $ping;
            });
        }
        return $result;
    }

    /**
     * The payload of a pushed change: the change as every user on the board reads it, see items::export_push()
     *
     * It is built in the transaction, from the rows that the change wrote. handle_calls() sends it.
     *
     * @param \cm_info $cm
     * @param board_change $change
     * @return array seq; and items and deleted (\stdClass of collection id => items), cleared (collection ids),
     *     locked and timer, as in a sync answer, see get_changes() and get_state()
     */
    protected function get_push(\cm_info $cm, board_change $change): array {
        $config = $this->get_config();
        $seq = (int)$change->board->seq;
        $bycollection = [];
        foreach ($change->get_written() as $item) {
            $bycollection[$item->collection][] = $item;
        }
        $items = new \stdClass();
        $deleted = new \stdClass();
        foreach ($bycollection as $id => $records) {
            if (!$collection = $config->get_collection((string)$id)) {
                continue;
            }
            foreach (items::export_push($cm, $collection, $records) as $export) {
                if (empty($export['deleted'])) {
                    $items->{$id}[] = $export;
                } else {
                    $deleted->{$id}[] = $export;
                }
            }
        }
        return [
            'seq' => $seq,
            'items' => $items,
            'deleted' => $deleted,
            'cleared' => $change->get_cleared(),
            'locked' => $this->is_locked($change->board),
            'timer' => boards::next_clock_change($this->miniapp, $change->board, $config->autolock),
        ];
    }

    /**
     * The channels of tool_realtime
     *
     * @return realtime
     */
    protected function get_realtime(): realtime {
        return new realtime();
    }
}
