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
 * A teacher imported a submission in a mini app
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submission_imported extends \core\event\base {
    /**
     * Init method
     */
    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'miniapp_submission';
    }

    /**
     * Creates an instance of the event
     *
     * @param \stdClass $submission record from the miniapp_submission table
     * @param \cm_info $cm
     * @return submission_imported
     */
    public static function create_from_submission(\stdClass $submission, \cm_info $cm): submission_imported {
        /** @var submission_imported $event */
        $event = self::create([
            'objectid' => $submission->id,
            'relateduserid' => $submission->userid,
            'context' => $cm->context,
            'other' => ['attempt' => (int)$submission->attempt],
        ]);
        $event->add_record_snapshot('miniapp_submission', $submission);
        return $event;
    }

    /**
     * Returns localised general event name
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventsubmissionimported', 'mod_miniapp');
    }

    /**
     * Returns non-localised event description
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' imported the submission with the attempt number " .
            "{$this->other['attempt']} of the user with id '{$this->relateduserid}' in the mini app with course module id " .
            "'{$this->contextinstanceid}'.";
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
        return ['db' => 'miniapp_submission', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Validates the custom data
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        if (!isset($this->other['attempt'])) {
            throw new \coding_exception('The \'attempt\' value must be set in other.');
        }
    }
}
