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

namespace mod_miniapp\event;

/**
 * A moderator showed hidden items of a mini app again
 *
 * The data "other" has groupid (the board's group, 0 without groups) and count, and may say more, such as the
 * collection and the item of the collaboration backend.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class items_shown extends \core\event\base {
    /**
     * Init method
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Creates an instance of the event
     *
     * @param \cm_info $cm
     * @param int $groupid the group of the board, 0 without groups
     * @param int $count how many items
     * @param int $authorid the author of the items, 0 when not one user
     * @param array $other more data, such as collection and itemid
     * @return items_shown
     */
    public static function create_from_cm(\cm_info $cm, int $groupid, int $count, int $authorid, array $other = []): items_shown {
        $data = ['context' => $cm->context, 'other' => ['groupid' => $groupid, 'count' => $count] + $other];
        if ($authorid) {
            $data['relateduserid'] = $authorid;
        }
        /** @var items_shown $event */
        $event = self::create($data);
        return $event;
    }

    /**
     * Returns localised general event name
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventitemsshown', 'mod_miniapp');
    }

    /**
     * Returns non-localised event description
     *
     * @return string
     */
    public function get_description() {
        $author = isset($this->relateduserid) ? " of the user with id '{$this->relateduserid}'" : '';
        return "The user with id '{$this->userid}' showed again {$this->other['count']} items$author on the board of the group " .
            "with id '{$this->other['groupid']}' in the mini app with course module id '{$this->contextinstanceid}'.";
    }

    /**
     * Returns relevant URL
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/miniapp/view.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Mapping of the data "other" for restore
     *
     * @return array
     */
    public static function get_other_mapping() {
        return [
            'groupid' => ['db' => 'groups', 'restore' => 'group'],
            'itemid' => ['db' => 'miniapp_item', 'restore' => \core\event\base::NOT_MAPPED],
        ];
    }

    /**
     * Validates the custom data
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['groupid']) || !isset($this->other['count'])) {
            throw new \coding_exception('The \'groupid\' and \'count\' values must be set in other.');
        }
    }
}
