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

namespace mod_miniapp;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp_mod_form::class)]
/**
 * Tests for the settings form of Mini app
 *
 * @covers     \mod_miniapp_mod_form
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mod_form_test extends \advanced_testcase {
    /**
     * Once the activity has user data, the backend is frozen with a note, and a submitted change is refused
     */
    public function test_backend_locked(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/miniapp/mod_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enableavailability', 0);
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $mod = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire', 'backendconfig' => '{"questions": []}']);
        $PAGE->set_course($course);
        $form = function (?string $backend) use ($course, $mod): \MoodleQuickForm {
            [$cm, , , $data] = get_moduleinfo_data(get_coursemodule_from_id('miniapp', $mod->cmid), $course);
            if ($backend !== null) {
                \mod_miniapp_mod_form::mock_submit(['backend' => $backend]);
            }
            $form = new \mod_miniapp_mod_form($data, $data->section, $cm, $course);
            $form->set_data($data);
            $form->is_validated();
            $_POST = [];
            return (new \ReflectionProperty($form, '_form'))->getValue($form);
        };

        $mform = $form(null);
        $this->assertFalse($mform->getElement('backend')->isFrozen());
        $this->assertFalse($mform->elementExists('backendlocked'));
        $this->assertNull($form('')->getElementError('backend'));

        submissions::start(get_fast_modinfo($course)->get_cm($mod->cmid), $student->id);
        $mform = $form(null);
        $this->assertTrue($mform->getElement('backend')->isFrozen());
        $this->assertTrue($mform->elementExists('backendlocked'));
        $this->assertSame(get_string('backendlocked', 'miniapp'), $form('')->getElementError('backend'));
        $this->assertNull($form('questionnaire')->getElementError('backend'));
    }

    /**
     * The closing time must be after the opening time; either can be left out
     */
    public function test_dates(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/miniapp/mod_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enableavailability', 0);
        $course = $this->getDataGenerator()->create_course();
        $mod = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $PAGE->set_course($course);
        [$cm, , , $data] = get_moduleinfo_data(get_coursemodule_from_id('miniapp', $mod->cmid), $course);
        $form = new \mod_miniapp_mod_form($data, $data->section, $cm, $course);
        $errors = fn(int $timeopen, int $timeclose) => $form->validation(
            ['timeopen' => $timeopen, 'timeclose' => $timeclose, 'width' => '100%', 'height' => 'auto'] + (array)$data,
            []
        );
        $this->assertSame(get_string('closebeforeopen', 'miniapp'), $errors(2000, 1000)['timeclose']);
        $this->assertSame(get_string('closebeforeopen', 'miniapp'), $errors(2000, 2000)['timeclose']);
        foreach ([[1000, 2000], [0, 1000], [2000, 0], [0, 0]] as [$timeopen, $timeclose]) {
            $this->assertArrayNotHasKey('timeclose', $errors($timeopen, $timeclose));
        }
    }
}
