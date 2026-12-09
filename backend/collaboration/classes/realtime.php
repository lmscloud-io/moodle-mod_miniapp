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

/**
 * The channels of tool_realtime that tell the pages that a board changed
 *
 * One channel for each board. Use it only when the backend is available, see backend::get_unavailable_reason().
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class realtime {
    /** @var string Component of the channels */
    public const COMPONENT = 'miniappbackend_collaboration';

    /** @var string Area of the channels */
    public const AREA = 'board';

    /**
     * The channel of a board
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @return \tool_realtime\channel
     */
    public function channel(\cm_info $cm, int $groupid): \tool_realtime\channel {
        return new \tool_realtime\channel($cm->context, self::COMPONENT, self::AREA, $groupid);
    }

    /**
     * Subscribes the page that is being rendered to the changes of a board
     *
     * @param \cm_info $cm
     * @param int $groupid
     */
    public function subscribe(\cm_info $cm, int $groupid): void {
        $this->channel($cm, $groupid)->subscribe();
    }

    /**
     * Tells the pages of a board that it changed, after the commit
     *
     * A failure, such as a server of tool_realtime that is down, does not fail the change: the next ping carries a
     * later number and brings the pages up to date.
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param int $seq the board's number after the change
     */
    public function notify(\cm_info $cm, int $groupid, int $seq): void {
        try {
            $this->channel($cm, $groupid)->notify(['seq' => $seq]);
        } catch (\Throwable $e) {
            debugging('The pages of the board were not told about its change: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
