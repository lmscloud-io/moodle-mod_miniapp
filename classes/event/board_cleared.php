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
 * A user cleared a collection on a board of a mini app, deleting its items
 *
 * The data "other" has groupid (the board's group, 0 without groups) and the collection that was cleared.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class board_cleared extends \core\event\base {
    /**
     * Init method
     */
    protected function init() {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'miniapp_board';
    }

    /**
     * Creates an instance of the event
     *
     * @param \cm_info $cm
     * @param \stdClass $board record from the miniapp_board table
     * @param array $other more data, such as the collection
     * @return board_cleared
     */
    public static function create_from_board(\cm_info $cm, \stdClass $board, array $other = []): board_cleared {
        /** @var board_cleared $event */
        $event = self::create([
            'objectid' => $board->id,
            'context' => $cm->context,
            'other' => ['groupid' => (int)$board->groupid] + $other,
        ]);
        return $event;
    }

    /**
     * Returns localised general event name
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventboardcleared', 'mod_miniapp');
    }

    /**
     * Returns non-localised event description
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' cleared a collection on the board of the group with id " .
            "'{$this->other['groupid']}' in the mini app with course module id '{$this->contextinstanceid}'.";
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
     * Mapping of the object id for restore
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'miniapp_board', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Mapping of the data "other" for restore
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['groupid' => ['db' => 'groups', 'restore' => 'group']];
    }

    /**
     * Validates the custom data
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['groupid'])) {
            throw new \coding_exception('The \'groupid\' value must be set in other.');
        }
    }
}
