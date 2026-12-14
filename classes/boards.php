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
 * Boards that users share, one for the activity or one for each group, with their items and the log of the items
 *
 * Every change of a board is one transaction that starts by adding one to the board's sequence number. The update
 * holds the board's row until the commit, so the changes of a board commit in the order of their numbers, and a page
 * that has a number has every change up to it. A board has no row before its first change: its number is then 0.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class boards {
    /** @var int The most changed items in an answer with changes; a page further behind loads the whole board */
    public const MAX_CHANGES = 500;

    /** @var int The most items that the purge deletes in one query */
    protected const PURGE_CHUNK = 500;

    /**
     * The row of a board
     *
     * @param int $miniappid
     * @param int $groupid
     * @return \stdClass|null null before the first change of the board
     */
    public static function get_board(int $miniappid, int $groupid): ?\stdClass {
        global $DB;
        return $DB->get_record('miniapp_board', ['miniappid' => $miniappid, 'groupid' => $groupid]) ?: null;
    }

    /**
     * Creates the row of a board, outside any transaction, unless another request has just created it
     *
     * @param int $miniappid
     * @param int $groupid
     */
    public static function create_board(int $miniappid, int $groupid): void {
        global $DB;
        try {
            $now = time();
            $DB->insert_record('miniapp_board', ['miniappid' => $miniappid, 'groupid' => $groupid, 'timemodified' => $now,
                'timeopened' => $now]);
        } catch (\dml_write_exception $e) {
            // The unique index refused it: another request created the row.
            return;
        }
    }

    /**
     * Whether a board is locked: by hand, outside the dates of the activity, or after it has been open for autolock seconds
     *
     * autolock counts from the latest of the board's first change, its last unlock by hand and the opening time, and
     * does not lock a board that has none of them.
     *
     * @param \stdClass $miniapp the record of the activity, with timeopen and timeclose
     * @param \stdClass|null $board the row of the board, null before its first change
     * @param int $autolock seconds, 0 for none
     * @param int|null $now
     * @return bool
     */
    public static function is_locked(\stdClass $miniapp, ?\stdClass $board, int $autolock = 0, ?int $now = null): bool {
        $now = $now ?? time();
        if (!empty($board->locked) || !dates::is_open($miniapp, $now)) {
            return true;
        }
        $start = max((int)($board->timeopened ?? 0), (int)($miniapp->timeopen ?? 0));
        return $autolock > 0 && $start > 0 && $now >= $start + $autolock;
    }

    /**
     * Seconds until the clock locks or opens a board, see is_locked()
     *
     * @param \stdClass $miniapp the record of the activity, with timeopen and timeclose
     * @param \stdClass|null $board the row of the board, null before its first change
     * @param int $autolock seconds, 0 for none
     * @param int|null $now
     * @return int|null at least 1, null when the clock will not change the lock: the board is locked by hand, the
     *     activity has closed, autolock has locked it, or no time is set
     */
    public static function next_clock_change(\stdClass $miniapp, ?\stdClass $board, int $autolock = 0, ?int $now = null): ?int {
        $now = $now ?? time();
        $timeopen = (int)($miniapp->timeopen ?? 0);
        $timeclose = (int)($miniapp->timeclose ?? 0);
        if (!empty($board->locked) || ($timeclose && $now >= $timeclose)) {
            return null;
        }
        if ($timeopen > $now) {
            return $timeopen - $now;
        }
        $times = $timeclose ? [$timeclose] : [];
        $start = max((int)($board->timeopened ?? 0), $timeopen);
        if ($autolock > 0 && $start > 0) {
            if ($now >= $start + $autolock) {
                return null;
            }
            $times[] = $start + $autolock;
        }
        return $times ? min($times) - $now : null;
    }

    /**
     * Moves the open pages of an activity to new channels
     *
     * Raises the channel version of the activity, then lets the backend tell the pages on the old channels, see
     * backend::channels_moved(). Telling them after the change means that a page that reloads at once finds it.
     *
     * @param \cm_info $cm
     * @param \stdClass $old the record of the activity before the change, with its channel version
     * @param \stdClass[]|null $boards the rows of its boards before the change, null to read them now
     */
    public static function move_channels(\cm_info $cm, \stdClass $old, ?array $boards = null): void {
        global $DB;
        $boards = $boards ?? $DB->get_records('miniapp_board', ['miniappid' => $old->id]);
        $DB->execute('UPDATE {miniapp} SET channelversion = channelversion + 1 WHERE id = :id', ['id' => $old->id]);
        backend::create($old)->channels_moved($cm, $old, array_values($boards));
    }

    /**
     * Changes a board in one transaction that holds its row, with the next sequence number
     *
     * Must not be called inside another transaction: what is registered with board_change::after_commit() runs after
     * this commit, and pages are notified only of changes that are committed.
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param callable $callback receives the board_change; it may throw to roll the change back
     * @return mixed what the callback returned
     */
    public static function change(\cm_info $cm, int $groupid, callable $callback): mixed {
        global $DB;
        if (!self::get_board($cm->instance, $groupid)) {
            self::create_board($cm->instance, $groupid);
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            $change = self::start_change($cm, $groupid);
            $result = $callback($change);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        $change->run_after_commit();
        return $result;
    }

    /**
     * Starts a change of a board inside the caller's transaction, for a change of several boards in one transaction
     *
     * The board gets the next sequence number, and is created first if it has no row yet; a request that creates it
     * at the same time makes the caller's transaction fail. The caller runs board_change::run_after_commit() after its
     * commit, see change().
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @return board_change
     */
    public static function start_change(\cm_info $cm, int $groupid): board_change {
        global $DB;
        $board = self::get_board($cm->instance, $groupid);
        if (!$board) {
            self::create_board($cm->instance, $groupid);
            $board = self::get_board($cm->instance, $groupid);
        }
        $DB->execute(
            'UPDATE {miniapp_board} SET seq = seq + 1, timemodified = :now WHERE id = :id',
            ['now' => time(), 'id' => $board->id]
        );
        return new board_change($cm, $DB->get_record('miniapp_board', ['id' => $board->id], '*', MUST_EXIST));
    }

    /**
     * The changes of a board since a sequence number, for a page that has every change up to it
     *
     * The row of the board is read first, so a change that commits meanwhile is in the answer and in the next one.
     *
     * @param int $miniappid
     * @param int $groupid
     * @param int $since
     * @return array|null ['seq' => int, 'board' => the row of the board or null, 'items' => \stdClass[] in any state, by
     *     number, 'cleared' => string[] the collections cleared since then]; null when the page must load the whole board:
     *     markers it has not seen were purged, more than MAX_CHANGES items changed, or the board never gave its number
     */
    public static function get_changes(int $miniappid, int $groupid, int $since): ?array {
        global $DB;
        $board = self::get_board($miniappid, $groupid);
        if (!$board) {
            return $since > 0 ? null : ['seq' => 0, 'board' => null, 'items' => [], 'cleared' => []];
        }
        if ($since < $board->purgedseq || $since > $board->seq) {
            return null;
        }
        $items = $DB->get_records_select(
            'miniapp_item',
            'boardid = :boardid AND seq > :since',
            ['boardid' => $board->id, 'since' => $since],
            'seq, id',
            '*',
            0,
            self::MAX_CHANGES + 1
        );
        if (count($items) > self::MAX_CHANGES) {
            return null;
        }
        $cleared = array_filter(json_decode((string)$board->cleared, true) ?: [], fn($seq) => $seq > $since);
        return [
            'seq' => (int)$board->seq,
            'board' => $board,
            'items' => array_values($items),
            'cleared' => array_map('strval', array_keys($cleared)),
        ];
    }

    /**
     * Items of a collection on a board
     *
     * @param int $miniappid
     * @param int $groupid
     * @param string $collection
     * @param array $filters 'since' => int (changed after this number, oldest first), otherwise newest first with
     *     'before' => int (changed before this number); 'itemkey' => string, 'authorid' => int, 'seq' => int (changed
     *     in this number), 'limit' => int, 'states' => int[] (default the active items)
     * @return \stdClass[]
     */
    public static function read(int $miniappid, int $groupid, string $collection, array $filters): array {
        global $DB;
        $board = self::get_board($miniappid, $groupid);
        if (!$board) {
            return [];
        }
        [$statesql, $params] = $DB->get_in_or_equal($filters['states'] ?? [constants::ITEM_ACTIVE], SQL_PARAMS_NAMED);
        $where = ["boardid = :boardid", "collection = :collection", "state $statesql"];
        $params += ['boardid' => $board->id, 'collection' => $collection];
        foreach (['itemkey', 'authorid', 'seq'] as $field) {
            if (isset($filters[$field])) {
                $where[] = "$field = :$field";
                $params[$field] = $filters[$field];
            }
        }
        if (isset($filters['since'])) {
            $where[] = 'seq > :since';
            $params['since'] = $filters['since'];
            $sort = 'seq ASC, id ASC';
        } else {
            if (isset($filters['before'])) {
                $where[] = 'seq < :before';
                $params['before'] = $filters['before'];
            }
            $sort = 'seq DESC, id DESC';
        }
        $records = $DB->get_records_select(
            'miniapp_item',
            implode(' AND ', $where),
            $params,
            $sort,
            '*',
            0,
            $filters['limit'] ?? 0
        );
        return array_values($records);
    }

    /**
     * A page of items of a collection on a board, which never ends inside the items of one change
     *
     * Items that one change touched share its number, so the next page, read with "since" or "before", would skip the
     * rest of them. The page stops before them, or has all of them when they alone are more than the limit.
     *
     * @param int $miniappid
     * @param int $groupid
     * @param string $collection
     * @param array $filters as read() takes them, without 'limit' and 'seq'
     * @param int $limit
     * @return array ['items' => \stdClass[], 'more' => bool, whether more items match after the page]
     */
    public static function read_page(int $miniappid, int $groupid, string $collection, array $filters, int $limit): array {
        $items = self::read($miniappid, $groupid, $collection, ['limit' => $limit + 1] + $filters);
        if (count($items) <= $limit) {
            return ['items' => $items, 'more' => false];
        }
        $seq = (int)$items[$limit]->seq;
        $page = array_values(array_filter(array_slice($items, 0, $limit), fn($item) => (int)$item->seq !== $seq));
        if ($page) {
            return ['items' => $page, 'more' => true];
        }
        $since = isset($filters['since']);
        $page = self::read($miniappid, $groupid, $collection, ['seq' => $seq] + $filters);
        $next = ($since ? ['since' => $seq] : ['before' => $seq]) + ['limit' => 1] + $filters;
        return ['items' => $page, 'more' => (bool)self::read($miniappid, $groupid, $collection, $next)];
    }

    /**
     * Number of active items of a collection on a board
     *
     * @param int $boardid
     * @param string $collection
     * @return int
     */
    public static function count_active(int $boardid, string $collection): int {
        global $DB;
        return $DB->count_records('miniapp_item', ['boardid' => $boardid, 'collection' => $collection,
            'state' => constants::ITEM_ACTIVE]);
    }

    /**
     * Entries of the log of a collection on a board, newest first
     *
     * @param int $miniappid
     * @param int $groupid
     * @param string $collection
     * @param array $filters 'itemid', 'userid', 'from' and 'to' (times), 'before' (an entry id), 'limit', and
     *     'hiddenfor' => true to leave out the entries that are hidden with their item
     * @return \stdClass[]
     */
    public static function read_log(int $miniappid, int $groupid, string $collection, array $filters): array {
        global $DB;
        $board = self::get_board($miniappid, $groupid);
        if (!$board) {
            return [];
        }
        [$from, $where, $params] = self::get_log_sql($board, $collection, $filters);
        return array_values($DB->get_records_sql(
            "SELECT l.* FROM $from WHERE $where ORDER BY l.id DESC",
            $params,
            0,
            $filters['limit'] ?? 0
        ));
    }

    /**
     * Number of entries of the log of a collection on a board, by user and action
     *
     * @param int $miniappid
     * @param int $groupid
     * @param string $collection
     * @param array $filters as in read_log()
     * @return \stdClass[] each with userid, action and count
     */
    public static function count_log(int $miniappid, int $groupid, string $collection, array $filters): array {
        global $DB;
        $board = self::get_board($miniappid, $groupid);
        if (!$board) {
            return [];
        }
        [$from, $where, $params] = self::get_log_sql($board, $collection, $filters);
        $rs = $DB->get_recordset_sql(
            "SELECT l.userid, l.action, COUNT(1) AS count FROM $from WHERE $where GROUP BY l.userid, l.action",
            $params
        );
        $result = [];
        foreach ($rs as $row) {
            $result[] = $row;
        }
        $rs->close();
        return $result;
    }

    /**
     * The FROM, the WHERE and the parameters of a query of the log
     *
     * @param \stdClass $board
     * @param string $collection
     * @param array $filters see read_log()
     * @return array [string $from, string $where, array $params]
     */
    protected static function get_log_sql(\stdClass $board, string $collection, array $filters): array {
        $from = '{miniapp_itemlog} l';
        $where = ['l.boardid = :boardid', 'l.collection = :collection'];
        $params = ['boardid' => $board->id, 'collection' => $collection];
        $conditions = ['itemid' => 'l.itemid = :itemid', 'userid' => 'l.userid = :userid', 'from' => 'l.timecreated >= :from',
            'to' => 'l.timecreated <= :to', 'before' => 'l.id < :before'];
        foreach ($conditions as $filter => $condition) {
            if (isset($filters[$filter])) {
                $where[] = $condition;
                $params[$filter] = $filters[$filter];
            }
        }
        if (!empty($filters['hiddenfor'])) {
            $from .= ' JOIN {miniapp_item} i ON i.id = l.itemid';
            $where[] = 'i.state <> :hiddenstate AND l.seq >= i.loghiddenseq';
            $params['hiddenstate'] = constants::ITEM_HIDDEN;
        }
        return [$from, implode(' AND ', $where), $params];
    }

    /**
     * Deletes the boards of a deleted group, with their items, log and files
     *
     * Each board goes in one transaction that deletes its row first, after a change that holds it. No page is told:
     * nobody can open the board of a deleted group.
     *
     * @param int $groupid
     */
    public static function clear_group(int $groupid): void {
        global $DB;
        if ($groupid <= 0) {
            return;
        }
        foreach ($DB->get_records('miniapp_board', ['groupid' => $groupid]) as $board) {
            $transaction = $DB->start_delegated_transaction();
            $DB->delete_records('miniapp_board', ['id' => $board->id]);
            $itemids = $DB->get_fieldset_select('miniapp_item', 'id', 'boardid = ?', [$board->id]);
            $DB->delete_records('miniapp_itemlog', ['boardid' => $board->id]);
            $DB->delete_records('miniapp_item', ['boardid' => $board->id]);
            $transaction->allow_commit();
            if ($context = self::get_context((int)$board->miniappid)) {
                app_files::delete_for_records($context, constants::ITEM_FILEAREA, $itemids);
            }
        }
    }

    /**
     * Purges the items deleted or hidden before a time, with their log and files
     *
     * Each board goes in one transaction that holds its row first, so no change revives an item meanwhile, and raises
     * the number up to which the board's markers are gone: a page that has not seen them loads the whole board.
     *
     * @param int $before
     */
    public static function purge(int $before): void {
        global $DB;
        $select = 'state <> :active AND timestate < :before';
        $params = ['active' => constants::ITEM_ACTIVE, 'before' => $before];
        $boardids = $DB->get_fieldset_sql("SELECT DISTINCT boardid FROM {miniapp_item} WHERE $select", $params);
        foreach ($boardids as $boardid) {
            $transaction = $DB->start_delegated_transaction();
            $DB->execute('UPDATE {miniapp_board} SET purgedseq = purgedseq WHERE id = :id', ['id' => $boardid]);
            $board = $DB->get_record('miniapp_board', ['id' => $boardid]);
            $items = $DB->get_records_select(
                'miniapp_item',
                "boardid = :boardid AND $select",
                ['boardid' => $boardid] + $params,
                '',
                'id, seq'
            );
            if (!$board || !$items) {
                $transaction->allow_commit();
                continue;
            }
            $maxseq = max(array_map(fn($item) => (int)$item->seq, $items));
            if ($maxseq > $board->purgedseq) {
                $DB->set_field('miniapp_board', 'purgedseq', $maxseq, ['id' => $boardid]);
            }
            $chunks = array_chunk(array_keys($items), self::PURGE_CHUNK);
            foreach ($chunks as $chunk) {
                [$idsql, $idparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'item');
                $DB->delete_records_select('miniapp_itemlog', "itemid $idsql", $idparams);
                $DB->delete_records_select('miniapp_item', "id $idsql AND $select", $idparams + $params);
            }
            $transaction->allow_commit();
            if ($context = self::get_context((int)$board->miniappid)) {
                foreach ($chunks as $chunk) {
                    app_files::delete_for_records($context, constants::ITEM_FILEAREA, $chunk);
                }
            }
        }
    }

    /**
     * The context of an activity
     *
     * @param int $miniappid
     * @return \context_module|null null if the activity is being deleted
     */
    protected static function get_context(int $miniappid): ?\context_module {
        $cm = get_coursemodule_from_instance('miniapp', $miniappid);
        return $cm ? \context_module::instance($cm->id, IGNORE_MISSING) ?: null : null;
    }
}
