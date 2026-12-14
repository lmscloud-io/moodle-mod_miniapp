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
 * One change of a board, inside the transaction that boards::change() holds
 *
 * Every item that the change writes gets the board's new sequence number. The object is not kept after the change.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class board_change {
    /** @var callable[] what to run after the commit */
    protected array $aftercommit = [];

    /** @var \stdClass[] id => the items as this change stored them last, see get_written() */
    protected array $written = [];

    /** @var string[] the collections that this change cleared */
    protected array $cleared = [];

    /**
     * Constructor, see boards::change()
     *
     * @param \cm_info $cm
     * @param \stdClass $board the row of the board with its new sequence number, held until the commit
     */
    public function __construct(
        /** @var \cm_info $cm the activity */
        protected readonly \cm_info $cm,
        /** @var \stdClass $board the row of the board with its new sequence number */
        public readonly \stdClass $board,
    ) {
    }

    /**
     * An item of this board, in any state
     *
     * @param string $collection
     * @param string $itemkey
     * @return \stdClass|null
     */
    public function get_item(string $collection, string $itemkey): ?\stdClass {
        global $DB;
        $params = ['boardid' => $this->board->id, 'collection' => $collection, 'itemkey' => $itemkey];
        return $DB->get_record('miniapp_item', $params) ?: null;
    }

    /**
     * An item of this board by its id, in any state
     *
     * @param int $id
     * @return \stdClass|null null if the board has no such item
     */
    public function get_item_by_id(int $id): ?\stdClass {
        global $DB;
        return $DB->get_record('miniapp_item', ['id' => $id, 'boardid' => $this->board->id]) ?: null;
    }

    /**
     * Writes an item: inserts it, or updates the item with this key
     *
     * The user becomes the author. A new item, or one in place of a deleted or hidden item, gets the user as its
     * creator and the time as its creation time, and is active. In place of a hidden item, the log before this write
     * stays hidden from the users who cannot view the submissions.
     *
     * @param string $collection
     * @param string $itemkey
     * @param array $data the values of the fields
     * @param int $userid
     * @param int|null $time when the user wrote it, null for now
     * @return \stdClass the item as it is stored
     */
    public function save_item(string $collection, string $itemkey, array $data, int $userid, ?int $time = null): \stdClass {
        global $DB;
        $now = $time ?? time();
        $item = $this->get_item($collection, $itemkey);
        $replaced = !$item || (int)$item->state !== constants::ITEM_ACTIVE;
        $values = [
            'data' => json_encode((object)$data),
            'creatorid' => $replaced ? $userid : (int)$item->creatorid,
            'authorid' => $userid,
            'seq' => (int)$this->board->seq,
            'state' => constants::ITEM_ACTIVE,
            'stateuserid' => 0,
            'timestate' => 0,
            'timemodified' => $now,
        ];
        if ($replaced) {
            $values['timecreated'] = $now;
        }
        if ($item && (int)$item->state === constants::ITEM_HIDDEN) {
            $values['loghiddenseq'] = (int)$this->board->seq;
        }
        if ($item) {
            $item = (object)($values + (array)$item);
            $DB->update_record('miniapp_item', $item);
        } else {
            $item = (object)([
                'miniappid' => $this->cm->instance,
                'boardid' => $this->board->id,
                'collection' => $collection,
                'itemkey' => $itemkey,
                'loghiddenseq' => 0,
            ] + $values);
            $item->id = $DB->insert_record('miniapp_item', $item);
        }
        $this->written[(int)$item->id] = $item;
        return $item;
    }

    /**
     * Deletes or hides an item, or shows it again
     *
     * The log of a hidden item is hidden too, until it is shown again; see boards::read_log().
     *
     * @param \stdClass $item an item of this board
     * @param int $state constants::ITEM_DELETED, ITEM_HIDDEN, or ITEM_ACTIVE to show a hidden item again
     * @param int $userid who deleted or hid it
     * @return \stdClass the item as it is stored
     */
    public function set_state(\stdClass $item, int $state, int $userid): \stdClass {
        global $DB;
        $item = clone $item;
        $item->state = $state;
        $item->stateuserid = $state === constants::ITEM_ACTIVE ? 0 : $userid;
        $item->timestate = $state === constants::ITEM_ACTIVE ? 0 : time();
        $item->seq = (int)$this->board->seq;
        $DB->update_record('miniapp_item', $item);
        $this->written[(int)$item->id] = $item;
        return $item;
    }

    /**
     * Deletes the items of a collection on this board, in any state, with their log; their files go after the commit
     *
     * The changes since an earlier number then list the collection as cleared.
     *
     * @param string $collection
     */
    public function clear(string $collection): void {
        global $DB;
        $params = ['boardid' => $this->board->id, 'collection' => $collection];
        $itemids = $DB->get_fieldset_select('miniapp_item', 'id', 'boardid = :boardid AND collection = :collection', $params);
        $DB->delete_records('miniapp_itemlog', $params);
        $DB->delete_records('miniapp_item', $params);
        $cleared = json_decode((string)$this->board->cleared, true) ?: [];
        $cleared[$collection] = (int)$this->board->seq;
        $this->board->cleared = json_encode($cleared);
        $DB->set_field('miniapp_board', 'cleared', $this->board->cleared, ['id' => $this->board->id]);
        $this->written = array_filter($this->written, fn($item) => $item->collection !== $collection);
        $this->cleared[] = $collection;
        $context = $this->cm->context;
        $this->after_commit(fn() => app_files::delete_for_records($context, constants::ITEM_FILEAREA, $itemids));
    }

    /**
     * Locks or unlocks the board by hand, which gives it a new channel; an unlock restarts the time that autolock counts
     *
     * @param bool $locked
     */
    public function set_locked(bool $locked): void {
        global $DB;
        $this->board->locked = (int)$locked;
        $this->board->channelversion = (int)$this->board->channelversion + 1;
        if (!$locked) {
            $this->board->timeopened = time();
        }
        $DB->update_record('miniapp_board', (object)['id' => $this->board->id, 'locked' => $this->board->locked,
            'channelversion' => $this->board->channelversion, 'timeopened' => $this->board->timeopened]);
    }

    /**
     * Adds an entry to the log of an item, with the board's sequence number of this change
     *
     * @param int $itemid
     * @param string $collection
     * @param int $userid
     * @param string|null $action null when the configuration does not store it
     * @param int $time 0 when the configuration does not store it
     * @param array|null $data the stored values, null when nothing is stored
     */
    public function add_log(int $itemid, string $collection, int $userid, ?string $action, int $time, ?array $data): void {
        global $DB;
        $DB->insert_record('miniapp_itemlog', [
            'miniappid' => $this->cm->instance,
            'boardid' => $this->board->id,
            'collection' => $collection,
            'itemid' => $itemid,
            'userid' => $userid,
            'seq' => (int)$this->board->seq,
            'action' => $action,
            'data' => $data === null ? null : json_encode((object)$data),
            'timecreated' => $time,
        ]);
    }

    /**
     * The items that this change wrote, deleted, hid or showed again, as it stored them last
     *
     * The items of a collection that the change cleared afterwards are not listed.
     *
     * @return \stdClass[] records of the miniapp_item table, in the order of their first change
     */
    public function get_written(): array {
        return array_values($this->written);
    }

    /**
     * The collections that this change cleared
     *
     * @return string[]
     */
    public function get_cleared(): array {
        return array_values(array_unique($this->cleared));
    }

    /**
     * Registers what to do after the commit, such as deleting files or notifying the open pages
     *
     * Nothing registered runs when the change fails.
     *
     * @param callable $callback
     */
    public function after_commit(callable $callback): void {
        $this->aftercommit[] = $callback;
    }

    /**
     * Runs what was registered with after_commit(), called by boards::change() after the commit
     *
     * The change is committed by then: a callback that fails is reported with debugging(), and the others still run.
     */
    public function run_after_commit(): void {
        $callbacks = $this->aftercommit;
        $this->aftercommit = [];
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (\Throwable $e) {
                debugging('Exception after the change of a board: ' . $e->getMessage(), DEBUG_DEVELOPER, $e->getTrace());
            }
        }
    }
}
