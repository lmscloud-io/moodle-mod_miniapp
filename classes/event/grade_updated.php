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
 * A grader changed, released, took back the release of or deleted the grade of a user in a mini app, or its data
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grade_updated extends \core\event\base {
    /**
     * Init method
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'miniapp_grade';
    }

    /**
     * Creates an instance of the event
     *
     * @param \stdClass $grade record from the miniapp_grade table, as it is now or as it was before it was deleted
     * @param \cm_info $cm
     * @param bool $deleted true if the record was deleted
     * @return grade_updated
     */
    public static function create_from_grade(\stdClass $grade, \cm_info $cm, bool $deleted): grade_updated {
        /** @var grade_updated $event */
        $event = self::create([
            'objectid' => $grade->id,
            'relateduserid' => $grade->userid,
            'context' => $cm->context,
            'other' => ['deleted' => $deleted, 'released' => !$deleted && !empty($grade->released)],
        ]);
        $event->add_record_snapshot('miniapp_grade', $grade);
        return $event;
    }

    /**
     * Returns localised general event name
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventgradeupdated', 'mod_miniapp');
    }

    /**
     * Returns non-localised event description
     *
     * @return string
     */
    public function get_description() {
        $user = "The user with id '{$this->userid}'";
        $where = "of the user with id '{$this->relateduserid}' in the mini app with course module id " .
            "'{$this->contextinstanceid}'";
        if ($this->other['deleted']) {
            return "{$user} deleted the grade {$where}.";
        }
        $state = $this->other['released'] ? 'released' : 'not released';
        return "{$user} changed the grade {$where}; the grade is {$state}.";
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
        return ['db' => 'miniapp_grade', 'restore' => 'miniapp_grade'];
    }

    /**
     * Mapping of the other data for restore
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }

    /**
     * Validates the custom data
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        foreach (['deleted', 'released'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
        }
    }
}
