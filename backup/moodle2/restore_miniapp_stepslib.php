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

        // Insert the miniapp record.
        $newitemid = $DB->insert_record('miniapp', $data);
        // Immediately after inserting "activity" record, call this.
        $this->apply_activity_instance($newitemid);
    }

    /**
     * Process a miniapp submission restore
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

        $newitemid = $DB->insert_record('miniapp_submission', $data);
        $this->set_mapping('miniapp_submission', $oldid, $newitemid, true);
    }

    /**
     * Process the restore of a grade that a teacher gave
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

        $newitemid = $DB->insert_record('miniapp_grade', $data);
        $this->set_mapping('miniapp_grade', $oldid, $newitemid);
    }

    /**
     * Process the restore of a board; the board of a group that is not restored is left out with its items and log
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

        $newitemid = $DB->insert_record('miniapp_board', $data);
        $this->set_mapping('miniapp_board', $oldid, $newitemid);
    }

    /**
     * Process the restore of an item on a board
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

        $newitemid = $DB->insert_record('miniapp_item', $data);
        $this->set_mapping('miniapp_item', $oldid, $newitemid, true);
    }

    /**
     * Process the restore of an entry in the log of the items on a board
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

        $DB->insert_record('miniapp_itemlog', $data);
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
