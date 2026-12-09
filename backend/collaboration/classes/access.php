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

use mod_miniapp\submissions;

/**
 * What the current user can do on the board of one group
 *
 * The lock of the board is not checked here: a change reads it from its own copy of the board's row, so a lock that
 * commits meanwhile stops the next write.
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access {
    /** @var bool|null whether the user is a participant on this board, once known */
    protected ?bool $participant = null;

    /** @var bool|null whether the user may act on this board beyond reading it, once known */
    protected ?bool $member = null;

    /**
     * Checks that the current user can open the board
     *
     * Without a group mode, the activity has only the board of group 0. With a group mode, the user can open the
     * boards of the groups that groups_get_activity_allowed_groups() gives: their own groups in the activity's
     * grouping, or all its groups with visible groups or moodle/site:accessallgroups.
     *
     * @param \cm_info $cm
     * @param int $groupid the group of the page
     * @throws \moodle_exception noboardaccess if the user cannot open the board
     */
    public function __construct(
        /** @var \cm_info course module of the activity */
        public readonly \cm_info $cm,
        /** @var int group of the board */
        public readonly int $groupid,
    ) {
        if (groups_get_activity_groupmode($cm)) {
            $allowed = $groupid > 0 && array_key_exists($groupid, groups_get_activity_allowed_groups($cm));
        } else {
            $allowed = $groupid === 0;
        }
        if (!$allowed) {
            throw new \moodle_exception('noboardaccess', 'miniappbackend_collaboration');
        }
    }

    /**
     * Whether the page of this group has a board: not for "All participants" or a user in no group under a group mode
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @return bool
     */
    public static function has_board(\cm_info $cm, int $groupid): bool {
        return groups_get_activity_groupmode($cm) ? $groupid > 0 : $groupid === 0;
    }

    /**
     * Whether the current user is a participant in no group of the activity, under a group mode
     *
     * Groups without participation do not count, as in groups_get_activity_allowed_groups().
     *
     * @param \cm_info $cm
     * @return bool
     */
    public static function is_without_group(\cm_info $cm): bool {
        global $USER;
        return groups_get_activity_groupmode($cm) && submissions::can_submit($cm)
            && !groups_get_all_groups($cm->course, $USER->id, $cm->groupingid, 'g.id', false, true);
    }

    /**
     * Whether the user writes here as a participant: counted and graded, and a member of the board's group
     *
     * @return bool
     */
    public function is_participant(): bool {
        if ($this->participant === null) {
            $this->participant = submissions::can_submit($this->cm)
                && ($this->groupid === 0 || groups_is_member($this->groupid));
        }
        return $this->participant;
    }

    /**
     * Whether the user may act on this board beyond reading it: a member of its group, or with
     * moodle/site:accessallgroups; with visible groups, the boards of other groups are read-only
     *
     * @return bool
     */
    public function is_member(): bool {
        if ($this->member === null) {
            $this->member = $this->groupid === 0 || groups_is_member($this->groupid)
                || has_capability('moodle/site:accessallgroups', $this->cm->context);
        }
        return $this->member;
    }

    /**
     * Whether the user writes here as a contributor: not counted or graded
     *
     * @return bool
     */
    public function is_contributor(): bool {
        return $this->is_member() && has_capability('mod/miniapp:contribute', $this->cm->context);
    }

    /**
     * Whether the "write" rule of a collection lets the user create and change items here
     *
     * @param \stdClass $collection
     * @return bool
     */
    public function can_write(\stdClass $collection): bool {
        return (in_array(config::WRITE_PARTICIPANTS, $collection->write, true) && $this->is_participant())
            || (in_array(config::WRITE_CONTRIBUTORS, $collection->write, true) && $this->is_contributor());
    }

    /**
     * Whether the user can hide items of other users and show them again
     *
     * @return bool
     */
    public function can_hide(): bool {
        return $this->is_member() && has_capability('mod/miniapp:hidesubmissions', $this->cm->context);
    }

    /**
     * Whether the user can lock and unlock the board
     *
     * @return bool
     */
    public function can_lock(): bool {
        return $this->is_member() && has_capability('mod/miniapp:locksubmissions', $this->cm->context);
    }

    /**
     * Whether the user can clear a collection on the board, which deletes its items
     *
     * @return bool
     */
    public function can_clear(): bool {
        return $this->is_member() && has_capability('moodle/course:reset', $this->cm->context);
    }

    /**
     * Whether the user reads everything: every field, the full log and the deleted and hidden items
     *
     * @return bool
     */
    public function can_view_all(): bool {
        return has_capability('mod/miniapp:viewsubmissions', $this->cm->context);
    }
}
