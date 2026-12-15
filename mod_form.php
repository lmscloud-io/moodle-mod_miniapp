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

use mod_miniapp\form\code_textarea;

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
        global $CFG, $OUTPUT;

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

        $skillurl = new moodle_url('/mod/miniapp/skill.php');
        $warning = html_writer::tag('p', get_string('aiwarning', 'miniapp', $skillurl->out()))
            . html_writer::tag('p', get_string('aiwarningresult', 'miniapp'), ['class' => 'mb-0']);
        $mform->addElement('html', $OUTPUT->notification($warning, 'warning', false));

        $textareaattributes = ['rows' => 5, 'cols' => 80, 'spellcheck' => 'false'];

        $mform->addElement(new code_textarea(
            'content',
            get_string('content', 'miniapp'),
            $textareaattributes,
            ['.html', '.htm', '.txt'],
            'codehint_html'
        ));
        $mform->setType('content', PARAM_RAW);
        $mform->addHelpButton('content', 'content', 'miniapp');

        $mform->addElement(new code_textarea(
            'teachercontent',
            get_string('teachercontent', 'miniapp'),
            $textareaattributes,
            ['.html', '.htm', '.txt'],
            'codehint_html'
        ));
        $mform->setType('teachercontent', PARAM_RAW);
        $mform->addHelpButton('teachercontent', 'teachercontent', 'miniapp');

        $mform->addElement(
            'filemanager',
            'files',
            get_string('files', 'miniapp'),
            null,
            ['maxbytes' => $this->get_course()->maxbytes] + \mod_miniapp\files::OPTIONS
        );
        $mform->addHelpButton('files', 'files', 'miniapp');

        // Backend fieldset.
        $mform->addElement('header', 'backendsection', get_string('backend', 'miniapp'));

        // An unavailable backend is offered only to the activity that uses it.
        $current = (string)($this->current->backend ?? '');
        $available = \mod_miniapp\backend::get_available_backends();
        $backends = ['' => get_string('nobackend', 'miniapp')] + array_filter(
            \mod_miniapp\backend::get_installed_backends(),
            fn(string $name) => $name === $current || array_key_exists($name, $available),
            ARRAY_FILTER_USE_KEY
        );
        $mform->addElement('select', 'backend', get_string('backend', 'miniapp'), $backends);
        $mform->setType('backend', PARAM_PLUGIN);
        $mform->addHelpButton('backend', 'backend', 'miniapp');

        $mform->addElement(new code_textarea(
            'backendconfig',
            get_string('backendconfig', 'miniapp'),
            $textareaattributes,
            ['.json', '.txt'],
            'codehint_json'
        ));
        $mform->setType('backendconfig', PARAM_RAW);
        $mform->addHelpButton('backendconfig', 'backendconfig', 'miniapp');

        // Availability fieldset.
        $mform->addElement('header', 'availabilitysection', get_string('availability'));
        foreach (['timeopen', 'timeclose'] as $field) {
            $mform->addElement('date_time_selector', $field, get_string($field, 'miniapp'), ['optional' => true]);
            $mform->addHelpButton($field, $field, 'miniapp');
        }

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

        foreach (['studentviewlabel', 'teacherviewlabel'] as $field) {
            $mform->addElement('text', $field, get_string($field, 'miniapp'), ['size' => 30]);
            $mform->setType($field, PARAM_TEXT);
            $mform->addRule($field, get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
            $mform->addHelpButton($field, $field, 'miniapp');
        }

        $mform->addElement(
            'filemanager',
            'icon',
            get_string('icon', 'miniapp'),
            null,
            ['maxbytes' => $this->get_course()->maxbytes] + \mod_miniapp\files::ICON_OPTIONS
        );
        $mform->addHelpButton('icon', 'icon', 'miniapp');

        // Other standard elements that are displayed in their own fieldsets.
        $this->standard_grading_coursemodule_elements();
        $mform->setDefault('grade', 0);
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

        if ($this->current->instance) {
            $draftitemid = file_get_submitted_draft_itemid('files');
            file_prepare_draft_area(
                $draftitemid,
                $this->context->id,
                'mod_miniapp',
                \mod_miniapp\constants::FILEAREA,
                0,
                \mod_miniapp\files::OPTIONS
            );
            $defaultvalues['files'] = $draftitemid;

            $draftitemid = file_get_submitted_draft_itemid('icon');
            file_prepare_draft_area(
                $draftitemid,
                $this->context->id,
                'mod_miniapp',
                \mod_miniapp\constants::ICON_FILEAREA,
                0,
                \mod_miniapp\files::ICON_OPTIONS
            );
            $defaultvalues['icon'] = $draftitemid;
        }

        $displayconfig = json_decode($defaultvalues['displayconfig'] ?? '', true) ?: [];
        foreach (['width', 'height', 'studentviewlabel', 'teacherviewlabel'] as $key) {
            if (isset($displayconfig[$key])) {
                $defaultvalues[$key] = $displayconfig[$key];
            }
        }
    }

    /**
     * Sets the custom completion rule to 0 when it is not selected
     *
     * @param stdClass $data
     */
    public function data_postprocessing($data) {
        parent::data_postprocessing($data);
        if (!empty($data->completionunlocked)) {
            $suffix = $this->get_suffix();
            if (empty($data->{'completionsubmit' . $suffix})) {
                $data->{'completionsubmit' . $suffix} = 0;
            }
        }
    }

    /**
     * Adds the custom completion rules to the form
     *
     * @return array names of the added elements
     */
    public function add_completion_rules() {
        $mform = $this->_form;

        $completionsubmitel = 'completionsubmit' . $this->get_suffix();
        $mform->addElement('checkbox', $completionsubmitel, '', get_string('completionsubmit', 'miniapp'));
        return [$completionsubmitel];
    }

    /**
     * Checks if any custom completion rule is enabled
     *
     * @param array $data
     * @return bool
     */
    public function completion_rule_enabled($data) {
        return !empty($data['completionsubmit' . $this->get_suffix()]);
    }

    /**
     * Freezes the backend of an activity with user data, which only this backend understands
     */
    public function definition_after_data() {
        parent::definition_after_data();
        if ($this->is_backend_locked()) {
            $mform = $this->_form;
            $mform->hardFreeze('backend');
            $note = $mform->createElement('static', 'backendlocked', '', get_string('backendlocked', 'miniapp'));
            $mform->insertElementBefore($note, 'backendconfig');
        }
    }

    /**
     * Whether the activity has user data, so its backend cannot change
     *
     * @return bool
     */
    protected function is_backend_locked(): bool {
        return !empty($this->current->instance) && \mod_miniapp\user_data::exists((int)$this->current->instance);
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
        if (!empty($data['timeopen']) && !empty($data['timeclose']) && $data['timeclose'] <= $data['timeopen']) {
            $errors['timeclose'] = get_string('closebeforeopen', 'miniapp');
        }

        // The frozen select sends nothing, unless the activity got user data after the form was displayed.
        $submitted = $this->_form->getSubmitValue('backend');
        if ($submitted !== null && $submitted !== (string)($this->current->backend ?? '') && $this->is_backend_locked()) {
            $errors['backend'] = get_string('backendlocked', 'miniapp');
        }

        $backend = \mod_miniapp\backend::create((object)$data);
        if ($error = $backend->validate_config((string)($data['backendconfig'] ?? ''), (int)($this->current->instance ?? 0))) {
            $errors['backendconfig'] = $error;
        }

        return $errors;
    }
}
