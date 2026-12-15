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

/**
 * Structure step to restore one Mini app activity
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_miniapp_activity_structure_step extends restore_activity_structure_step {
    /** @var \mod_miniapp\backend|null the backend of the restored activity, which checks its user data */
    protected ?\mod_miniapp\backend $backend = null;

    /** @var array[] the restored submissions, grades, boards and items by the fields of their unique indexes, which
     *     allow each once */
    protected array $restoredkeys = ['submissions' => [], 'grades' => [], 'boards' => [], 'items' => []];

    /** @var int[] the sequence numbers of the restored boards, by their new ids */
    protected array $boardseqs = [];

    /**
     * Structure step to restore one miniapp activity
     *
     * @return array
     */
    protected function define_structure() {

        $userinfo = $this->get_setting_value('userinfo');

        $paths = [];
        $paths[] = new restore_path_element('miniapp', '/activity/miniapp');
        if ($userinfo) {
            $paths[] = new restore_path_element('miniapp_submission', '/activity/miniapp/submissions/submission');
            $paths[] = new restore_path_element('miniapp_grade', '/activity/miniapp/grades/grade');
            $paths[] = new restore_path_element('miniapp_board', '/activity/miniapp/boards/board');
            $paths[] = new restore_path_element('miniapp_item', '/activity/miniapp/boards/board/items/item');
            $paths[] = new restore_path_element('miniapp_itemlog', '/activity/miniapp/boards/board/logs/log');
        }

        // Return the paths wrapped into standard activity structure.
        return $this->prepare_activity_structure($paths);
    }

    /**
     * Process a miniapp restore
     *
     * The display settings keep only their texts, which is what they all are.
     *
     * @param array $data
     * @return void
     */
    protected function process_miniapp($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->course = $this->get_courseid();
        $data->timeopen = $this->apply_date_offset($data->timeopen ?? 0);
        $data->timeclose = $this->apply_date_offset($data->timeclose ?? 0);
        $displayconfig = json_decode((string)($data->displayconfig ?? ''), true);
        $displayconfig = is_array($displayconfig) ? array_filter($displayconfig, 'is_string') : [];
        $data->displayconfig = $displayconfig ? json_encode($displayconfig) : null;

        // Insert the miniapp record.
        $newitemid = $DB->insert_record('miniapp', $data);
        // Immediately after inserting "activity" record, call this.
        $this->apply_activity_instance($newitemid);
        $data->id = $newitemid;
        $this->backend = \mod_miniapp\backend::create($data);
    }

    /**
     * Process a miniapp submission restore
     *
     * A submission of a user that the backup does not have is left out, and so is a second one of the same user and
     * attempt. The backend checks the rest, see \mod_miniapp\backend::clean_restored_record().
     *
     * @param array $data
     * @return void
     */
    protected function process_miniapp_submission($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->miniappid = $this->get_new_parentid('miniapp');
        $data->userid = $this->get_mappingid('user', $data->userid);
        $data->graderid = $this->get_mappingid('user', $data->graderid ?? 0, 0);
        if (!$data->userid) {
            return;
        }
        $data->data = $this->remove_placeholders($data->data ?? null);
        $data->feedback = \mod_miniapp\files::remove_placeholders($data->feedback ?? null);
        $data = $this->backend->clean_restored_record('miniapp_submission', $data);
        $key = $data ? $data->userid . '/' . (int)$data->attempt : null;
        if (!$data || isset($this->restoredkeys['submissions'][$key])) {
            return;
        }
        $this->restoredkeys['submissions'][$key] = true;

        $newitemid = $DB->insert_record('miniapp_submission', $data);
        $this->set_mapping('miniapp_submission', $oldid, $newitemid, true);
    }

    /**
     * Process the restore of a grade that a teacher gave
     *
     * A grade of a user that the backup does not have is left out, and so is a second one of the same user.
     *
     * @param array $data
     * @return void
     */
    protected function process_miniapp_grade($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->miniappid = $this->get_new_parentid('miniapp');
        $data->userid = $this->get_mappingid('user', $data->userid);
        $data->graderid = $this->get_mappingid('user', $data->graderid ?? 0, 0);
        if (!$data->userid || isset($this->restoredkeys['grades'][$data->userid])) {
            return;
        }
        $this->restoredkeys['grades'][$data->userid] = true;
        foreach (['graderdata', 'studentdata'] as $field) {
            $data->$field = $this->remove_placeholders($data->$field ?? null);
        }
        $data->feedback = \mod_miniapp\files::remove_placeholders($data->feedback ?? null);

        $newitemid = $DB->insert_record('miniapp_grade', $data);
        $this->set_mapping('miniapp_grade', $oldid, $newitemid);
    }

    /**
     * Process the restore of a board; the board of a group that is not restored is left out with its items and log
     *
     * The sequence numbers of the board's purge and clears, and those of its items and log, are at most the board's
     * own, so that the open pages do not get the same changes again or reload at every sync. The backend checks the
     * board, see \mod_miniapp\backend::clean_restored_record(), and a second board of the same group is left out.
     *
     * @param array $data
     * @return int|void self::SKIP_ALL_CHILDREN for a board that is left out
     */
    protected function process_miniapp_board($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->miniappid = $this->get_new_parentid('miniapp');
        if ($data->groupid) {
            $data->groupid = $this->get_mappingid('group', $data->groupid);
            if (!$data->groupid) {
                return self::SKIP_ALL_CHILDREN;
            }
        }
        $data->seq = max(0, (int)$data->seq);
        $data->purgedseq = $this->get_seq($data->purgedseq, $data->seq);
        $cleared = json_decode((string)($data->cleared ?? ''), true);
        $cleared = is_array($cleared) ? array_filter($cleared, 'is_int') : [];
        $cleared = array_map(fn($seq) => $this->get_seq($seq, $data->seq), $cleared);
        $data->cleared = $cleared ? json_encode($cleared) : null;
        $data = $this->backend->clean_restored_record('miniapp_board', $data);
        if (!$data || isset($this->restoredkeys['boards'][$data->groupid])) {
            return self::SKIP_ALL_CHILDREN;
        }
        $this->restoredkeys['boards'][$data->groupid] = true;

        $newitemid = $DB->insert_record('miniapp_board', $data);
        $this->set_mapping('miniapp_board', $oldid, $newitemid);
        $this->boardseqs[$newitemid] = $data->seq;
    }

    /**
     * Process the restore of an item on a board
     *
     * The item needs a known state and a key that fits its column, and its sequence numbers are at most the board's;
     * the backend checks the rest, see
     * \mod_miniapp\backend::clean_restored_record(). A second item with the same key is left out, compared without
     * case as the unique index compares it on some databases.
     *
     * @param array $data
     * @return void
     */
    protected function process_miniapp_item($data) {
        global $DB;

        $data = (object)$data;
        $oldid = $data->id;
        $data->boardid = $this->get_new_parentid('miniapp_board');
        $data->miniappid = $this->get_new_parentid('miniapp');
        foreach (['creatorid', 'authorid', 'stateuserid'] as $field) {
            $data->$field = $this->get_mappingid('user', $data->$field, 0);
        }
        foreach (['seq', 'loghiddenseq'] as $field) {
            $data->$field = $this->get_seq($data->$field, $this->boardseqs[$data->boardid]);
        }
        $states = [\mod_miniapp\constants::ITEM_ACTIVE, \mod_miniapp\constants::ITEM_DELETED,
            \mod_miniapp\constants::ITEM_HIDDEN];
        if (!in_array((int)$data->state, $states, true)) {
            return;
        }
        $data->itemkey = \mod_miniapp\files::remove_placeholders((string)$data->itemkey, true);
        if ($data->itemkey === '' || core_text::strlen($data->itemkey) > 40) {
            $data->itemkey = \core\uuid::generate();
        }
        $data->data = $this->remove_placeholders($data->data ?? null);
        $data = $this->backend->clean_restored_record('miniapp_item', $data);
        $key = $data ? core_text::strtolower($data->boardid . '/' . $data->collection . '/' . $data->itemkey) : null;
        if (!$data || isset($this->restoredkeys['items'][$key])) {
            return;
        }
        $this->restoredkeys['items'][$key] = true;

        $newitemid = $DB->insert_record('miniapp_item', $data);
        $this->set_mapping('miniapp_item', $oldid, $newitemid, true);
    }

    /**
     * Process the restore of an entry in the log of the items on a board
     *
     * The entry of an item that is left out is left out too, its sequence number is at most the board's, and the
     * backend checks the rest, see
     * \mod_miniapp\backend::clean_restored_record().
     *
     * @param array $data
     * @return void
     */
    protected function process_miniapp_itemlog($data) {
        global $DB;

        $data = (object)$data;
        $data->boardid = $this->get_new_parentid('miniapp_board');
        $data->itemid = $this->get_mappingid('miniapp_item', $data->itemid);
        if (!$data->itemid) {
            return;
        }
        $data->miniappid = $this->get_new_parentid('miniapp');
        $data->userid = $this->get_mappingid('user', $data->userid, 0);
        $data->seq = $this->get_seq($data->seq, $this->boardseqs[$data->boardid]);
        $data->data = $this->remove_placeholders($data->data ?? null);
        $data = $this->backend->clean_restored_record('miniapp_itemlog', $data);
        if (!$data) {
            return;
        }

        $DB->insert_record('miniapp_itemlog', $data);
    }

    /**
     * JSON of user data without the placeholder of the files of the activity, which call_backend takes out of what an
     * app sends
     *
     * The placeholder of stored values stays, see \mod_miniapp\files::remove_placeholders(). The JSON is encoded again
     * only when it had a placeholder.
     *
     * @param string|null $json as the backup has it
     * @return string|null
     */
    protected function remove_placeholders(?string $json): ?string {
        $data = json_decode((string)$json);
        $clean = \mod_miniapp\files::remove_placeholders($data, true);
        return $clean == $data ? $json : json_encode($clean);
    }

    /**
     * A sequence number of a board or of what it holds, from 0 to the board's
     *
     * @param mixed $seq as the backup has it
     * @param int $boardseq the sequence number of the board
     * @return int
     */
    protected function get_seq(mixed $seq, int $boardseq): int {
        return max(0, min((int)$seq, $boardseq));
    }

    /**
     * Actions to be executed after the restore is completed
     */
    protected function after_execute() {
        // Add miniapp related files, no need to match by itemname (just internally handled context).
        foreach (\mod_miniapp\constants::ACTIVITY_FILEAREAS as $filearea) {
            $this->add_related_files('mod_miniapp', $filearea, null);
        }
        // The files of the app have the ids of the records of their tables, mapped under the names of the tables.
        foreach (\mod_miniapp\constants::APP_FILEAREAS as $filearea => $table) {
            $this->add_related_files('mod_miniapp', $filearea, $table);
        }
    }
}
