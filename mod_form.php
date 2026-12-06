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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

/**
 * Form for adding and editing Mini app instances
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_miniapp_mod_form extends moodleform_mod {
    /**
     * Defines forms elements
     */
    public function definition() {
        global $CFG;

        $mform = $this->_form;

        // General fieldset.
        $mform->addElement('header', 'general', get_string('general', 'form'));

        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        $mform->setType('name', empty($CFG->formatstringstriptags) ? PARAM_CLEANHTML : PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        if (!empty($this->_features->introeditor)) {
            // Description element that is usually added to the General fieldset.
            $this->standard_intro_elements();
        }

        // Content fieldset.
        $mform->addElement('header', 'contentsection', get_string('content'));
        $mform->setExpanded('contentsection');

        $textareaattributes = ['rows' => 5, 'cols' => 80, 'spellcheck' => 'false'];

        $mform->addElement('textarea', 'content', get_string('content', 'miniapp'), $textareaattributes);
        $mform->setType('content', PARAM_RAW);
        $mform->addHelpButton('content', 'content', 'miniapp');

        $mform->addElement('textarea', 'teachercontent', get_string('teachercontent', 'miniapp'), $textareaattributes);
        $mform->setType('teachercontent', PARAM_RAW);
        $mform->addHelpButton('teachercontent', 'teachercontent', 'miniapp');

        // Appearance fieldset.
        $mform->addElement('header', 'appearancesection', get_string('appearance'));

        $mform->addElement('text', 'width', get_string('width', 'miniapp'), ['size' => 10]);
        $mform->setType('width', PARAM_RAW_TRIMMED);
        $mform->setDefault('width', \mod_miniapp\constants::DEFAULT_WIDTH);
        $mform->addRule('width', null, 'required', null, 'client');
        $mform->addHelpButton('width', 'width', 'miniapp');

        $mform->addElement('text', 'height', get_string('height', 'miniapp'), ['size' => 10]);
        $mform->setType('height', PARAM_RAW_TRIMMED);
        $mform->setDefault('height', \mod_miniapp\constants::DEFAULT_HEIGHT);
        $mform->addRule('height', null, 'required', null, 'client');
        $mform->addHelpButton('height', 'height', 'miniapp');

        // Other standard elements that are displayed in their own fieldsets.
        $this->standard_grading_coursemodule_elements();
        $this->standard_coursemodule_elements();

        $this->add_action_buttons();
    }

    /**
     * Unpacks the display configuration into the form fields
     *
     * @param array $defaultvalues
     */
    public function data_preprocessing(&$defaultvalues) {
        parent::data_preprocessing($defaultvalues);

        $displayconfig = json_decode($defaultvalues['displayconfig'] ?? '', true) ?: [];
        foreach (['width', 'height'] as $key) {
            if (isset($displayconfig[$key])) {
                $defaultvalues[$key] = $displayconfig[$key];
            }
        }
    }

    /**
     * Validates the form data
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        if (!preg_match(\mod_miniapp\constants::WIDTH_REGEX, trim($data['width'] ?? ''))) {
            $errors['width'] = get_string('invalidwidth', 'miniapp');
        }
        if (!preg_match(\mod_miniapp\constants::HEIGHT_REGEX, trim($data['height'] ?? ''))) {
            $errors['height'] = get_string('invalidheight', 'miniapp');
        }

        return $errors;
    }
}
