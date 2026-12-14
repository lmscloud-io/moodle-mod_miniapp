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
 * A teacher imported an item on a board of a mini app
 *
 * The data "other" has groupid (the board's group, 0 without groups) and may say more, such as the collection of
 * the collaboration backend.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class item_imported extends \core\event\base {
    /**
     * Init method
     */
    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'miniapp_item';
    }

    /**
     * Creates an instance of the event
     *
     * @param \cm_info $cm
     * @param int $itemid the id in the table miniapp_item
     * @param int $groupid the group of the board, 0 without groups
     * @param int $userid the user who the item belongs to
     * @param array $other more data, such as the collection
     * @return item_imported
     */
    public static function create_from_item(
        \cm_info $cm,
        int $itemid,
        int $groupid,
        int $userid,
        array $other = []
    ): item_imported {
        /** @var item_imported $event */
        $event = self::create([
            'objectid' => $itemid,
            'relateduserid' => $userid,
            'context' => $cm->context,
            'other' => ['groupid' => $groupid] + $other,
        ]);
        return $event;
    }

    /**
     * Returns localised general event name
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventitemimported', 'mod_miniapp');
    }

    /**
     * Returns non-localised event description
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' imported the item with id '{$this->objectid}' of the user with id " .
            "'{$this->relateduserid}' on the board of the group with id '{$this->other['groupid']}' in the mini app " .
            "with course module id '{$this->contextinstanceid}'.";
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
        return ['db' => 'miniapp_item', 'restore' => \core\event\base::NOT_MAPPED];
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
        if (!isset($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        if (!isset($this->other['groupid'])) {
            throw new \coding_exception('The \'groupid\' value must be set in other.');
        }
    }
}
