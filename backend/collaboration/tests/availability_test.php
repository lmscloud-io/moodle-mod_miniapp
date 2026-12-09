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

use core_external\external_api;
use mod_miniapp\constants;
use mod_miniapp\output\view;
use mod_miniapp\skill;

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
/**
 * Tests for the availability of the collaboration backend, which needs tool_realtime
 *
 * @covers     \miniappbackend_collaboration\backend
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class availability_test extends \advanced_testcase {
    /** @var string A valid configuration */
    const CONFIG = '{"collections": [{"id": "messages", "fields": {"text": {"type": "text"}}, "visible": ["text"]}]}';

    /**
     * Skips the tests on a site without tool_realtime 2026120900 or later
     */
    protected function setUp(): void {
        parent::setUp();
        $info = \core_plugin_manager::instance()->get_plugin_info('tool_realtime');
        if (!$info || $info->versiondb < 2026120900) {
            $this->markTestSkipped('The collaboration backend needs tool_realtime 2026120900 or later.');
        }
    }

    /**
     * Calls a web service as the current user
     *
     * @param string $name Function name
     * @param array $args
     * @return array the response of call_external_function()
     */
    private static function call(string $name, array $args): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function($name, $args);
    }

    /**
     * The backends that the form of an activity offers
     *
     * @param \stdClass $course
     * @param int $cmid
     * @return string[]
     */
    private static function get_form_backends(\stdClass $course, int $cmid): array {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/miniapp/mod_form.php');
        $PAGE = new \moodle_page();
        $PAGE->set_course($course);
        [$cm, , , $data] = get_moduleinfo_data(get_coursemodule_from_id('miniapp', $cmid), $course);
        $form = new \mod_miniapp_mod_form($data, $data->section, $cm, $course);
        $mform = (new \ReflectionProperty($form, '_form'))->getValue($form);
        return array_map(fn($option) => $option['attr']['value'], $mform->getElement('backend')->_options);
    }

    /**
     * The notice above the frame for the current user, and whether the page shows it
     *
     * @param \stdClass $miniapp
     * @return string
     */
    private static function get_notice(\stdClass $miniapp): string {
        global $DB, $PAGE;
        $PAGE = new \moodle_page();
        $cm = get_fast_modinfo($miniapp->course)->get_cm($miniapp->cmid);
        $PAGE->set_url($cm->url);
        $PAGE->set_cm($cm);
        $record = $DB->get_record('miniapp', ['id' => $miniapp->id]);
        $data = (new view($record, $cm, constants::VIEW_STUDENT, false))->export_for_template($PAGE->get_renderer('core'));
        $notice = $data['unavailable'];
        $html = $PAGE->get_renderer('core')->render(new view($record, $cm, constants::VIEW_STUDENT, false));
        self::assertSame($notice !== '', str_contains($html, 'alert-warning'));
        if ($notice !== '') {
            self::assertStringContainsString(s($notice), $html);
        }
        return $notice;
    }

    /**
     * Without a plugin of tool_realtime, the backend is offered nowhere, and an activity that has it keeps working
     */
    public function test_disabled(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled', '', 'tool_realtime');
        $reason = get_string('realtimedisabled', 'miniappbackend_collaboration');
        $this->assertSame($reason, backend::get_unavailable_reason());
        $this->assertArrayHasKey('collaboration', \mod_miniapp\backend::get_installed_backends());
        $this->assertArrayNotHasKey('collaboration', \mod_miniapp\backend::get_available_backends());

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $questionnaire = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'content' => '<p>App</p>', 'backend' => 'questionnaire', 'backendconfig' => '{"questions": []}']);
        $collaboration = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'content' => '<p>App</p>', 'backend' => 'collaboration', 'backendconfig' => self::CONFIG]);

        $this->setUser($teacher);
        $this->assertStringNotContainsString('### Collaboration', skill::get_markdown());
        $response = self::call('mod_miniapp_get_backends', []);
        $this->assertFalse($response['error']);
        $this->assertNotContains('collaboration', array_column($response['data']['backends'], 'name'));
        $this->assertContains('questionnaire', array_column($response['data']['backends'], 'name'));

        // A new choice of the backend is refused with the reason; the activity that has it can change its configuration.
        $response = self::call('mod_miniapp_update_module', ['cmid' => $questionnaire->cmid, 'backend' => 'collaboration',
            'backendconfig' => self::CONFIG]);
        $this->assertTrue($response['error']);
        $this->assertSame('backendnotavailable', $response['exception']->errorcode);
        $this->assertSame(get_string('backendnotavailable', 'mod_miniapp', $reason), $response['exception']->message);
        $this->assertSame('questionnaire', $DB->get_field('miniapp', 'backend', ['id' => $questionnaire->id]));
        $newconfig = str_replace('"text"]', '"text", "author"]', self::CONFIG);
        $response = self::call('mod_miniapp_update_module', ['cmid' => $collaboration->cmid, 'backend' => 'collaboration',
            'backendconfig' => $newconfig]);
        $this->assertFalse($response['error']);
        $this->assertSame($newconfig, $DB->get_field('miniapp', 'backendconfig', ['id' => $collaboration->id]));

        $this->setAdminUser();
        $this->assertNotContains('collaboration', self::get_form_backends($course, $questionnaire->cmid));
        $this->assertContains('collaboration', self::get_form_backends($course, $collaboration->cmid));

        // The page renders; only the users who can edit the activity read why the backend is not available.
        $this->setUser($teacher);
        $this->assertSame(get_string('backendnotavailablenotice', 'mod_miniapp', $reason), self::get_notice($collaboration));
        $this->assertSame('', self::get_notice($questionnaire));
        $this->setUser($student);
        $this->assertSame('', self::get_notice($collaboration));
    }

    /**
     * With a plugin of tool_realtime, the backend is offered everywhere
     */
    public function test_enabled(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enabled', 'phppoll', 'tool_realtime');
        $this->assertNull(backend::get_unavailable_reason());
        $this->assertArrayHasKey('collaboration', \mod_miniapp\backend::get_available_backends());

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $questionnaire = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'content' => '<p>App</p>', 'backend' => 'questionnaire', 'backendconfig' => '{"questions": []}']);

        $this->setUser($teacher);
        $this->assertStringContainsString('### Collaboration', skill::get_markdown());
        $response = self::call('mod_miniapp_get_backends', []);
        $this->assertContains('collaboration', array_column($response['data']['backends'], 'name'));

        $this->setAdminUser();
        $this->assertContains('collaboration', self::get_form_backends($course, $questionnaire->cmid));

        $this->setUser($teacher);
        $response = self::call('mod_miniapp_update_module', ['cmid' => $questionnaire->cmid, 'backend' => 'collaboration',
            'backendconfig' => self::CONFIG]);
        $this->assertFalse($response['error']);
        $this->assertSame('collaboration', $DB->get_field('miniapp', 'backend', ['id' => $questionnaire->id]));
        $this->assertSame('', self::get_notice($questionnaire));
    }

    /**
     * An older tool_realtime is as good as none; the check reads the version from the config
     */
    public function test_old_realtime(): void {
        $this->resetAfterTest();
        set_config('enabled', 'phppoll', 'tool_realtime');
        $this->assertNull(backend::get_unavailable_reason());
        set_config('version', 2026120800, 'tool_realtime');
        $this->assertSame(
            get_string('realtimemissing', 'miniappbackend_collaboration', 2026120900),
            backend::get_unavailable_reason()
        );
        unset_config('version', 'tool_realtime');
        $this->assertSame(
            get_string('realtimemissing', 'miniappbackend_collaboration', 2026120900),
            backend::get_unavailable_reason()
        );
    }
}
