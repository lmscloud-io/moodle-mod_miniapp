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

use mod_miniapp\boards;

/**
 * Purges the items deleted or hidden on the boards more than 30 days ago, with their log and files
 *
 * Until then a moderator can show a hidden item again.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class purge_items extends \core\task\scheduled_task {
    /** @var int How long the deleted and hidden items are kept, in seconds */
    public const KEEP = 30 * DAYSECS;

    /**
     * Name of the task
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskpurgeitems', 'mod_miniapp');
    }

    /**
     * Purges the items
     */
    public function execute() {
        boards::purge(time() - self::KEEP);
    }
}
