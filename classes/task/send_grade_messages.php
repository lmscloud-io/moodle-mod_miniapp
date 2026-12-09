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

namespace mod_miniapp\task;

use mod_miniapp\grades;
use mod_miniapp\submissions;

/**
 * Sends the notifications of the grades that teachers released or changed in one save
 *
 * A user whose grade is no longer released when the task runs, or is overridden, locked or hidden in the gradebook,
 * gets no notification.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_grade_messages extends \core\task\adhoc_task {
    /**
     * Queues the notifications of users
     *
     * @param \cm_info $cm
     * @param int[] $userids
     */
    public static function queue(\cm_info $cm, array $userids): void {
        $task = new self();
        $task->set_component('mod_miniapp');
        $task->set_custom_data(['cmid' => $cm->id, 'userids' => array_values($userids)]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Sends the notifications to the users whose grades are released
     */
    public function execute() {
        global $DB;
        $data = $this->get_custom_data();
        $cm = get_coursemodule_from_id('miniapp', $data->cmid);
        if (!$cm) {
            return;
        }
        $cm = get_fast_modinfo($cm->course)->get_cm($cm->id);
        $userids = array_map('intval', $data->userids);
        $gradebook = grades::get_gradebook($DB->get_record('miniapp', ['id' => $cm->instance], '*', MUST_EXIST), $userids);
        foreach (grades::get($cm->instance, $userids) as $userid => $record) {
            $state = $gradebook[$userid] ?? [];
            if (!empty($record->released) && empty($state['overridden']) && empty($state['hidden'])) {
                submissions::send_graded_message($cm, $userid, 'messagegradeupdated');
            }
        }
    }
}
