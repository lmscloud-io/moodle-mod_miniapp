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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\boards::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\board_change::class)]
/**
 * Tests for the boards: their changes, items, log and purge
 *
 * @covers     \mod_miniapp\boards
 * @covers     \mod_miniapp\board_change
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class boards_test extends \advanced_testcase {
    /**
     * The first change creates the row of the board, also when it is a lock
     */
    public function test_first_change_creates_row(): void {
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $this->assertNull(boards::get_board($cm->instance, 0));

        $result = boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', 'k1', ['t' => 'a'], 5));
        $this->assertSame('k1', $result->itemkey);
        $board = boards::get_board($cm->instance, 0);
        $this->assertEquals([1, 0], [$board->seq, $board->locked]);

        $this->assertNull(boards::get_board($cm->instance, 7));
        boards::change($cm, 7, fn(board_change $change) => $change->set_locked(true));
        $board = boards::get_board($cm->instance, 7);
        $this->assertEquals([1, 1], [$board->seq, $board->locked]);
    }

    /**
     * The first change sets the time from which autolock counts, and each lock and unlock by hand raises the version of
     * the board's channel; an unlock sets the time again
     */
    public function test_lock_version_and_time(): void {
        global $DB;
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $start = time();
        boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', 'k1', ['t' => 'a'], 5));
        $board = boards::get_board($cm->instance, 0);
        $this->assertEquals(0, $board->channelversion);
        $this->assertGreaterThanOrEqual($start, (int)$board->timeopened);

        $DB->set_field('miniapp_board', 'timeopened', 1000, ['id' => $board->id]);
        boards::change($cm, 0, fn(board_change $change) => $change->set_locked(true));
        $board = boards::get_board($cm->instance, 0);
        $this->assertEquals([1, 1, 1000], [$board->locked, $board->channelversion, $board->timeopened]);

        boards::change($cm, 0, fn(board_change $change) => $change->set_locked(false));
        $board = boards::get_board($cm->instance, 0);
        $this->assertEquals([0, 2], [$board->locked, $board->channelversion]);
        $this->assertGreaterThanOrEqual($start, (int)$board->timeopened);

        // Other changes keep both.
        boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', 'k2', ['t' => 'b'], 5));
        $this->assertEquals([2, $board->timeopened], [boards::get_board($cm->instance, 0)->channelversion,
            boards::get_board($cm->instance, 0)->timeopened]);
    }

    /**
     * A board is locked by hand, outside the dates of the activity, and after autolock seconds from the latest of its
     * first change, its last unlock by hand and the opening time
     */
    public function test_is_locked(): void {
        $miniapp = fn(int $timeopen = 0, int $timeclose = 0) => (object)['timeopen' => $timeopen, 'timeclose' => $timeclose];
        $board = fn(int $timeopened, int $locked = 0) => (object)['locked' => $locked, 'timeopened' => $timeopened];

        $this->assertFalse(boards::is_locked($miniapp(), null, 0, 1000));
        $this->assertTrue(boards::is_locked($miniapp(), $board(900, 1), 0, 1000));
        $this->assertTrue(boards::is_locked($miniapp(1001), null, 0, 1000));
        $this->assertTrue(boards::is_locked($miniapp(0, 1000), $board(900), 0, 1000));
        $this->assertFalse(boards::is_locked($miniapp(900, 1100), $board(900), 0, 1000));

        // Autolock counts from the board's time.
        $this->assertFalse(boards::is_locked($miniapp(), $board(900), 200, 1099));
        $this->assertTrue(boards::is_locked($miniapp(), $board(900), 200, 1100));

        // Or from the opening time, when that is later, also before the first change.
        $this->assertFalse(boards::is_locked($miniapp(950), $board(900), 200, 1100));
        $this->assertTrue(boards::is_locked($miniapp(950), $board(900), 200, 1150));
        $this->assertTrue(boards::is_locked($miniapp(800), null, 200, 1000));

        // A board that has neither is not locked by it.
        $this->assertFalse(boards::is_locked($miniapp(), null, 200, 1000));
        $this->assertFalse(boards::is_locked($miniapp(), $board(0), 200, 1000));
    }

    /**
     * The seconds until the clock locks or opens a board, by the same rule as is_locked()
     */
    public function test_next_clock_change(): void {
        $miniapp = fn(int $timeopen = 0, int $timeclose = 0) => (object)['timeopen' => $timeopen, 'timeclose' => $timeclose];
        $board = fn(int $timeopened, int $locked = 0) => (object)['locked' => $locked, 'timeopened' => $timeopened];

        // Nothing changes without times, on a board locked by hand, and after the closing time.
        $this->assertNull(boards::next_clock_change($miniapp(), null, 0, 1000));
        $this->assertNull(boards::next_clock_change($miniapp(), $board(900), 0, 1000));
        $this->assertNull(boards::next_clock_change($miniapp(0, 1100), $board(900, 1), 0, 1000));
        $this->assertNull(boards::next_clock_change($miniapp(0, 1000), $board(900), 0, 1000));

        // The opening time, then the earlier of the closing time and autolock.
        $this->assertSame(50, boards::next_clock_change($miniapp(1050, 1100), null, 0, 1000));
        $this->assertSame(100, boards::next_clock_change($miniapp(0, 1100), $board(900), 0, 1000));
        $this->assertSame(100, boards::next_clock_change($miniapp(0, 1200), $board(900), 200, 1000));
        $this->assertSame(100, boards::next_clock_change($miniapp(0, 1100), $board(900), 300, 1000));

        // Autolock counts from the later of the board's time and the opening time, and once it locked nothing changes.
        $this->assertSame(150, boards::next_clock_change($miniapp(950), $board(900), 200, 1000));
        $this->assertNull(boards::next_clock_change($miniapp(), $board(800), 200, 1000));
        $this->assertNull(boards::next_clock_change($miniapp(), null, 200, 1000));
    }

    /**
     * Moving the channels raises the activity's version once
     */
    public function test_move_channels(): void {
        global $DB;
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $old = $DB->get_record('miniapp', ['id' => $cm->instance]);
        boards::move_channels($cm, $old);
        boards::move_channels($cm, $DB->get_record('miniapp', ['id' => $cm->instance]), []);
        $this->assertEquals(2, $DB->get_field('miniapp', 'channelversion', ['id' => $cm->instance]));
    }

    /**
     * Creating a board that another request created is not an error
     */
    public function test_create_board_exists(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $cm = $this->create_activity();

        boards::create_board($cm->instance, 0);
        boards::create_board($cm->instance, 0);
        $this->assertSame(1, $DB->count_records('miniapp_board', ['miniappid' => $cm->instance]));
    }

    /**
     * Each change takes the next number, and the changes since a number are the items changed after it
     */
    public function test_seq_and_changes(): void {
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $empty = ['seq' => 0, 'board' => null, 'items' => [], 'cleared' => []];
        $this->assertSame($empty, boards::get_changes($cm->instance, 0, 0));

        foreach (['k1', 'k2', 'k3'] as $key) {
            boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', $key, ['t' => $key], 5));
        }
        $changes = boards::get_changes($cm->instance, 0, 1);
        $this->assertEquals([3, 3, []], [$changes['seq'], $changes['board']->seq, $changes['cleared']]);
        $this->assertSame(['k2', 'k3'], array_column($changes['items'], 'itemkey'));
        $this->assertEquals([2, 3], array_column($changes['items'], 'seq'));
        $this->assertSame([], boards::get_changes($cm->instance, 0, 3)['items']);

        // A page that has a number the board never gave, as after a course reset, loads the whole board.
        $this->assertNull(boards::get_changes($cm->instance, 0, 4));
        $this->assertNull(boards::get_changes($cm->instance, 1, 4));
    }

    /**
     * A change that fails changes nothing and runs no callback after the commit
     */
    public function test_rollback(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $cm = $this->create_activity();
        boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', 'k1', [], 5));
        $called = false;

        try {
            boards::change($cm, 0, function (board_change $change) use (&$called) {
                $change->save_item('notes', 'k2', [], 5);
                $change->after_commit(function () use (&$called) {
                    $called = true;
                });
                throw new \moodle_exception('error');
            });
            $this->fail('The exception must reach the caller');
        } catch (\moodle_exception $e) {
            $this->assertSame('error', $e->errorcode);
        }
        $this->assertEquals(1, boards::get_board($cm->instance, 0)->seq);
        $this->assertSame(['k1'], $DB->get_fieldset_select('miniapp_item', 'itemkey', 'miniappid = ?', [$cm->instance]));
        $this->assertFalse($called);

        boards::change($cm, 0, function (board_change $change) use (&$called) {
            $change->after_commit(function () use (&$called) {
                $called = true;
            });
        });
        $this->assertTrue($called);
    }

    /**
     * A failure after the commit does not make the committed change fail, and the other callbacks still run
     */
    public function test_after_commit_failure(): void {
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $called = false;
        $item = boards::change($cm, 0, function (board_change $change) use (&$called) {
            $change->after_commit(function () {
                throw new \moodle_exception('error');
            });
            $change->after_commit(function () use (&$called) {
                $called = true;
            });
            return $change->save_item('notes', 'k1', [], 5);
        });
        $this->assertSame('k1', $item->itemkey);
        $this->assertTrue($called);
        $this->assertDebuggingCalledCount(1);
    }

    /**
     * Writing the key of a hidden or deleted item makes a new item of the writer; writing an active item keeps its
     * creator
     */
    public function test_save_item_replaces_deleted(): void {
        global $DB;
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $save = fn(string $key, int $userid) => boards::change(
            $cm,
            0,
            fn(board_change $change) => $change->save_item('notes', $key, ['t' => "$key by $userid"], $userid)
        );
        $save('k1', 5);
        $DB->set_field('miniapp_item', 'timecreated', 1000, ['itemkey' => 'k1']);
        $item = $save('k1', 6);
        $this->assertEquals([5, 6, 2, '{"t":"k1 by 6"}', 1000], [$item->creatorid, $item->authorid, $item->seq, $item->data,
            $item->timecreated]);

        boards::change($cm, 0, fn(board_change $change) => $change->set_state(
            $change->get_item('notes', 'k1'),
            constants::ITEM_HIDDEN,
            9
        ));
        $item = $save('k1', 7);
        $this->assertEquals(
            [7, 7, constants::ITEM_ACTIVE, 0, 0, 4, 4],
            [$item->creatorid, $item->authorid, $item->state, $item->stateuserid, $item->timestate, $item->loghiddenseq,
                $item->seq]
        );
        $this->assertGreaterThan(1000, (int)$item->timecreated);
        $this->assertEquals($item, boards::change($cm, 0, fn(board_change $change) => $change->get_item('notes', 'k1')));
        $this->assertNull(boards::change($cm, 0, fn(board_change $change) => $change->get_item('notes', 'k2')));
    }

    /**
     * Deleting, hiding and showing again keep the values and record who did it and when
     */
    public function test_states(): void {
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $state = fn(string $key, int $state, int $userid) => boards::change(
            $cm,
            0,
            fn(board_change $change) => $change->set_state($change->get_item('notes', $key), $state, $userid)
        );
        boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', 'k1', ['t' => 'a'], 5));
        boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', 'k2', ['t' => 'b'], 5));

        $item = $state('k1', constants::ITEM_DELETED, 5);
        $this->assertEquals([constants::ITEM_DELETED, 5, 0, 3, '{"t":"a"}'], [$item->state, $item->stateuserid,
            $item->loghiddenseq, $item->seq, $item->data]);
        $this->assertGreaterThan(0, $item->timestate);

        $item = $state('k2', constants::ITEM_HIDDEN, 9);
        $this->assertEquals([constants::ITEM_HIDDEN, 9, 0, 4], [$item->state, $item->stateuserid, $item->loghiddenseq,
            $item->seq]);
        $this->assertGreaterThan(0, $item->timestate);

        $item = $state('k2', constants::ITEM_ACTIVE, 9);
        $this->assertEquals([constants::ITEM_ACTIVE, 0, 0, 0, 5, 5, 5, '{"t":"b"}'], [$item->state, $item->stateuserid,
            $item->timestate, $item->loghiddenseq, $item->seq, $item->creatorid, $item->authorid, $item->data]);
        $this->assertEquals($item, boards::change($cm, 0, fn(board_change $change) => $change->get_item_by_id($item->id)));
    }

    /**
     * Clearing a collection deletes its items of any state, their log and their files, and the changes list it
     */
    public function test_clear(): void {
        global $DB;
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $other = $this->create_activity();
        $note = $this->add_item($cm, 'notes', 'k1', 5);
        $this->add_item($cm, 'notes', 'k2', 5);
        boards::change($cm, 0, fn(board_change $change) => $change->set_state(
            $change->get_item('notes', 'k2'),
            constants::ITEM_DELETED,
            5
        ));
        $vote = $this->add_item($cm, 'votes', 'v1', 5);
        $otherboard = $this->add_item($other, 'notes', 'k1', 5);

        boards::change($cm, 0, fn(board_change $change) => $change->clear('notes'));
        $this->assertSame([$vote->id], array_keys($DB->get_records('miniapp_item', ['miniappid' => $cm->instance])));
        $this->assertEquals([$vote->id], $DB->get_fieldset_select('miniapp_itemlog', 'itemid', 'miniappid = ?', [$cm->instance]));
        $this->assertSame([], $this->get_filenames($cm, $note->id));
        $this->assertSame(['v1.txt'], $this->get_filenames($cm, $vote->id));
        $this->assertSame(['k1.txt'], $this->get_filenames($other, $otherboard->id));

        $this->assertSame(['notes'], boards::get_changes($cm->instance, 0, 4)['cleared']);
        $this->assertSame([], boards::get_changes($cm->instance, 0, 5)['cleared']);
        $this->assertSame([], boards::get_changes($cm->instance, 0, 4)['items']);
    }

    /**
     * A change knows the items that it wrote, as it stored them last, and the collections that it cleared, which drop
     * the items written before
     */
    public function test_written_and_cleared(): void {
        $this->resetAfterTest();
        $cm = $this->create_activity();
        [$written, $cleared] = boards::change($cm, 0, function (board_change $change) {
            $note = $change->save_item('notes', 'k1', ['t' => 'a'], 5);
            $vote = $change->save_item('votes', 'v1', ['v' => 1], 5);
            $change->save_item('votes', 'v1', ['v' => 2], 5);
            $change->set_state($vote, constants::ITEM_HIDDEN, 6);
            $change->clear('notes');
            $change->clear('notes');
            return [$change->get_written(), $change->get_cleared()];
        });
        $this->assertSame(['notes'], $cleared);
        $this->assertCount(1, $written);
        $this->assertEquals(['votes', constants::ITEM_HIDDEN, 1], [$written[0]->collection, $written[0]->state,
            $written[0]->seq]);
    }

    /**
     * A page that is too far behind gets the whole board: after more than 500 changed items, or after a purge of
     * markers it has not seen
     */
    public function test_full_board_answer(): void {
        global $DB;
        $this->resetAfterTest();
        $cm = $this->create_activity();
        boards::change($cm, 0, function (board_change $change) {
            for ($i = 1; $i <= 500; $i++) {
                $change->save_item('notes', 'k' . $i, [], 5);
            }
        });
        $this->assertCount(500, boards::get_changes($cm->instance, 0, 0)['items']);
        boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', 'k501', [], 5));
        $this->assertNull(boards::get_changes($cm->instance, 0, 0));
        $this->assertCount(1, boards::get_changes($cm->instance, 0, 1)['items']);

        $DB->set_field('miniapp_board', 'purgedseq', 2, ['miniappid' => $cm->instance]);
        $this->assertNull(boards::get_changes($cm->instance, 0, 1));
        $this->assertSame(2, boards::get_changes($cm->instance, 0, 2)['seq']);
    }

    /**
     * Items are read newest first, or oldest first since a number, by key, by author and by state
     */
    public function test_read_filters(): void {
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $this->assertSame([], boards::read($cm->instance, 0, 'notes', []));
        $this->add_item($cm, 'notes', 'k1', 5);
        $this->add_item($cm, 'notes', 'k2', 6);
        $this->add_item($cm, 'notes', 'k3', 5);
        $this->add_item($cm, 'notes', 'k4', 5);
        $this->add_item($cm, 'votes', 'v1', 5);
        boards::change($cm, 0, fn(board_change $change) => $change->set_state(
            $change->get_item('notes', 'k3'),
            constants::ITEM_DELETED,
            5
        ));
        $keys = fn(array $filters) => array_column(boards::read($cm->instance, 0, 'notes', $filters), 'itemkey');

        $this->assertSame(['k4', 'k2', 'k1'], $keys([]));
        $this->assertSame(['k1'], $keys(['before' => 2]));
        $this->assertSame(['k2', 'k4'], $keys(['since' => 1]));
        $this->assertSame(['k4', 'k1'], $keys(['authorid' => 5]));
        $this->assertSame(['k2'], $keys(['itemkey' => 'k2']));
        $this->assertSame(['k3'], $keys(['states' => [constants::ITEM_DELETED]]));
        $this->assertSame(['k3', 'k4', 'k2'], $keys(['states' => [constants::ITEM_ACTIVE, constants::ITEM_DELETED],
            'limit' => 3]));
        $this->assertSame(['k4'], $keys(['limit' => 1]));
        $this->assertSame([], boards::read($cm->instance, 1, 'notes', []));

        $board = boards::get_board($cm->instance, 0);
        $this->assertSame(3, boards::count_active($board->id, 'notes'));
        $this->assertSame(1, boards::count_active($board->id, 'votes'));
    }

    /**
     * A page never ends inside the items of one change: it stops before them, or has all of them
     */
    public function test_read_page(): void {
        $this->resetAfterTest();
        $cm = $this->create_activity();
        foreach (['k1', 'k2', 'k3', 'k4', 'k5'] as $key) {
            $this->add_item($cm, 'notes', $key, 5);
        }
        boards::change($cm, 0, function (board_change $change): void {
            foreach (['k2', 'k3', 'k4'] as $key) {
                $change->set_state($change->get_item('notes', $key), constants::ITEM_HIDDEN, 9);
            }
        });
        $this->add_item($cm, 'notes', 'k6', 5);
        $page = function (array $filters, int $limit) use ($cm): array {
            $filters['states'] = [constants::ITEM_ACTIVE, constants::ITEM_HIDDEN];
            $page = boards::read_page($cm->instance, 0, 'notes', $filters, $limit);
            return [array_column($page['items'], 'itemkey'), $page['more']];
        };

        $this->assertSame([['k1', 'k5'], true], $page(['since' => 0], 2));
        $this->assertSame([['k5'], true], $page(['since' => 4], 2));
        $this->assertSame([['k2', 'k3', 'k4'], true], $page(['since' => 5], 2));
        $this->assertSame([['k6'], false], $page(['since' => 6], 2));
        $this->assertSame([['k6'], true], $page([], 2));
        $this->assertSame([['k4', 'k3', 'k2'], true], $page(['before' => 7], 2));
        $this->assertSame([['k5', 'k1'], false], $page(['before' => 6], 2));
        $this->assertSame([['k6', 'k4', 'k3', 'k2', 'k5', 'k1'], false], $page([], 6));
    }

    /**
     * The log is read newest first with its filters, can leave out the entries hidden with their item, and is counted
     * by user and action
     */
    public function test_log_hidden(): void {
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $item = $this->add_item($cm, 'notes', 'k1', 5, 100);
        $this->add_item($cm, 'notes', 'k1', 6, 200);
        $other = $this->add_item($cm, 'notes', 'k2', 6, 300);
        boards::change($cm, 0, fn(board_change $change) => $change->set_state(
            $change->get_item('notes', 'k1'),
            constants::ITEM_HIDDEN,
            9
        ));
        $this->add_item($cm, 'notes', 'k1', 7, 400);
        $this->add_item($cm, 'votes', 'v1', 7, 500);
        $log = fn(array $filters) => array_map(
            fn(\stdClass $entry) => [(int)$entry->seq, (int)$entry->userid, (int)$entry->timecreated],
            boards::read_log($cm->instance, 0, 'notes', $filters)
        );

        $this->assertSame([[5, 7, 400], [3, 6, 300], [2, 6, 200], [1, 5, 100]], $log([]));
        $this->assertSame([[5, 7, 400], [3, 6, 300]], $log(['hiddenfor' => true]));
        $this->assertSame([[5, 7, 400], [2, 6, 200], [1, 5, 100]], $log(['itemid' => $item->id]));
        $this->assertSame([[3, 6, 300], [2, 6, 200]], $log(['userid' => 6]));
        $this->assertSame([[3, 6, 300], [2, 6, 200]], $log(['from' => 200, 'to' => 300]));
        $entries = boards::read_log($cm->instance, 0, 'notes', []);
        $this->assertSame([[2, 6, 200]], $log(['before' => $entries[1]->id, 'limit' => 1]));
        $this->assertSame([[3, 6, 300]], $log(['itemid' => $other->id]));
        $this->assertSame([], boards::read_log($cm->instance, 1, 'notes', []));

        $counts = array_map(
            fn(\stdClass $row) => [(int)$row->userid, $row->action, (int)$row->count],
            boards::count_log($cm->instance, 0, 'notes', [])
        );
        $this->assertEqualsCanonicalizing([[5, 'update', 1], [6, 'update', 2], [7, 'update', 1]], $counts);
        $counts = array_map(
            fn(\stdClass $row) => [(int)$row->userid, $row->action, (int)$row->count],
            boards::count_log($cm->instance, 0, 'notes', ['hiddenfor' => true])
        );
        $this->assertEqualsCanonicalizing([[6, 'update', 1], [7, 'update', 1]], $counts);
    }

    /**
     * The purge deletes the items deleted or hidden before the time, with their files and log, and raises the number
     * up to which the board's markers are gone
     */
    public function test_purge(): void {
        global $DB;
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $old = $this->add_item($cm, 'notes', 'old', 5);
        $recent = $this->add_item($cm, 'notes', 'recent', 5);
        $revived = $this->add_item($cm, 'notes', 'revived', 5);
        $live = $this->add_item($cm, 'notes', 'live', 5);
        boards::change($cm, 0, function (board_change $change) {
            $change->set_state($change->get_item('notes', 'old'), constants::ITEM_DELETED, 5);
            $change->set_state($change->get_item('notes', 'recent'), constants::ITEM_HIDDEN, 9);
            $change->set_state($change->get_item('notes', 'revived'), constants::ITEM_DELETED, 5);
        });
        $DB->set_field('miniapp_item', 'timestate', time() - 31 * DAYSECS, ['id' => $old->id]);
        $DB->set_field('miniapp_item', 'timestate', time() - 29 * DAYSECS, ['id' => $recent->id]);
        $DB->set_field('miniapp_item', 'timestate', time() - 31 * DAYSECS, ['id' => $revived->id]);
        $this->add_item($cm, 'notes', 'revived', 6);

        boards::purge(time() - 30 * DAYSECS);
        $this->assertEqualsCanonicalizing(
            [$recent->id, $revived->id, $live->id],
            array_keys($DB->get_records('miniapp_item', ['miniappid' => $cm->instance]))
        );
        $this->assertEqualsCanonicalizing(
            [$recent->id, $revived->id, $revived->id, $live->id],
            $DB->get_fieldset_select('miniapp_itemlog', 'itemid', 'miniappid = ?', [$cm->instance])
        );
        $this->assertSame([], $this->get_filenames($cm, $old->id));
        $this->assertSame(['recent.txt'], $this->get_filenames($cm, $recent->id));
        $this->assertSame(['revived.txt'], $this->get_filenames($cm, $revived->id));
        $this->assertEquals(5, boards::get_board($cm->instance, 0)->purgedseq);
        $this->assertEquals(6, boards::get_board($cm->instance, 0)->seq);
    }

    /**
     * The purge of more items than fit in one query deletes them all, with their log and files
     */
    public function test_purge_many(): void {
        global $DB;
        $this->resetAfterTest();
        $cm = $this->create_activity();
        boards::change($cm, 0, function (board_change $change) {
            for ($i = 1; $i <= 1001; $i++) {
                $item = $change->save_item('notes', 'n' . $i, ['t' => 'n' . $i], 5);
                $change->add_log($item->id, 'notes', 5, 'update', 0, ['t' => 'n' . $i]);
                $change->set_state($item, constants::ITEM_DELETED, 5);
            }
        });
        $last = $this->add_item($cm, 'notes', 'n1001', 5);
        boards::change($cm, 0, fn(board_change $change) => $change->set_state($last, constants::ITEM_DELETED, 5));
        $DB->set_field('miniapp_item', 'timestate', time() - 31 * DAYSECS, ['miniappid' => $cm->instance]);

        boards::purge(time() - 30 * DAYSECS);
        $this->assertFalse($DB->record_exists('miniapp_item', ['miniappid' => $cm->instance]));
        $this->assertFalse($DB->record_exists('miniapp_itemlog', ['miniappid' => $cm->instance]));
        $this->assertSame([], $this->get_filenames($cm, $last->id));
    }

    /**
     * Clearing the boards of a deleted group deletes them with their items, log and files, and keeps the others
     */
    public function test_clear_group(): void {
        global $DB;
        $this->resetAfterTest();
        $cm = $this->create_activity();
        $other = $this->create_activity();
        $item1 = $this->add_item($cm, 'notes', 'k1', 5, 0, 11);
        $this->add_item($other, 'notes', 'k1', 5, 0, 11);
        $item2 = $this->add_item($cm, 'notes', 'k1', 5, 0, 12);
        $item0 = $this->add_item($cm, 'notes', 'k1', 5, 0, 0);

        boards::clear_group(11);
        boards::clear_group(0);
        $this->assertEqualsCanonicalizing([0, 12], $DB->get_fieldset_select(
            'miniapp_board',
            'groupid',
            'miniappid = ?',
            [$cm->instance]
        ));
        $this->assertSame([], $DB->get_records('miniapp_board', ['miniappid' => $other->instance]));
        $this->assertEqualsCanonicalizing([$item2->id, $item0->id], $DB->get_fieldset_select('miniapp_item', 'id', ''));
        $this->assertEqualsCanonicalizing([$item2->id, $item0->id], $DB->get_fieldset_select('miniapp_itemlog', 'itemid', ''));
        $this->assertSame([], $this->get_filenames($cm, $item1->id));
        $this->assertSame(['k1.txt'], $this->get_filenames($cm, $item2->id));
    }

    /**
     * Creates an activity
     *
     * @return \cm_info
     */
    private function create_activity(): \cm_info {
        $course = $this->getDataGenerator()->create_course();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        return get_fast_modinfo($course)->get_cm($miniapp->cmid);
    }

    /**
     * Writes an item with a log entry and a file named after its key, in one change
     *
     * @param \cm_info $cm
     * @param string $collection
     * @param string $key
     * @param int $userid
     * @param int $time time of the log entry
     * @param int $groupid
     * @return \stdClass the item
     */
    private function add_item(
        \cm_info $cm,
        string $collection,
        string $key,
        int $userid,
        int $time = 0,
        int $groupid = 0
    ): \stdClass {
        return boards::change($cm, $groupid, function (board_change $change) use ($cm, $collection, $key, $userid, $time) {
            $item = $change->save_item($collection, $key, ['t' => $key], $userid);
            $change->add_log($item->id, $collection, $userid, 'update', $time, ['t' => $key]);
            $fs = get_file_storage();
            $record = ['contextid' => $cm->context->id, 'component' => 'mod_miniapp', 'filearea' => constants::ITEM_FILEAREA,
                'itemid' => $item->id, 'filepath' => '/', 'filename' => $key . '.txt'];
            if (!$fs->file_exists(...array_values($record))) {
                $fs->create_file_from_string($record, $key);
            }
            return $item;
        });
    }

    /**
     * The names of the files of an item
     *
     * @param \cm_info $cm
     * @param int $itemid
     * @return string[]
     */
    private function get_filenames(\cm_info $cm, int $itemid): array {
        $files = get_file_storage()->get_area_files(
            $cm->context->id,
            'mod_miniapp',
            constants::ITEM_FILEAREA,
            $itemid,
            'filename',
            false
        );
        return array_values(array_map(fn(\stored_file $file) => $file->get_filename(), $files));
    }
}
