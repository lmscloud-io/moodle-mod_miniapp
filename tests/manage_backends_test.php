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

use core_external\external_api;
use mod_miniapp\output\view;
use mod_miniapp\plugininfo\miniappbackend;
use mod_miniapp\table\backend_management_table;

#[\PHPUnit\Framework\Attributes\CoversClass(miniappbackend::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(backend_management_table::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(backend::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(view::class)]
/**
 * Tests for the page "Manage mini app backend plugins" and for the activities whose backend is disabled or not installed
 *
 * @covers     \mod_miniapp\plugininfo\miniappbackend
 * @covers     \mod_miniapp\table\backend_management_table
 * @covers     \mod_miniapp\backend
 * @covers     \mod_miniapp\output\view
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class manage_backends_test extends \advanced_testcase {
    /**
     * Calls a web service
     *
     * @param string $function
     * @param array $args
     * @return array the response, with error and data or exception
     */
    private static function call(string $function, array $args): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function($function, $args);
    }

    /**
     * Every backend is enabled until an administrator disables it; a disabled backend is offered nowhere
     */
    public function test_enable_and_disable(): void {
        $this->resetAfterTest();
        $this->assertSame(['questionnaire' => 'questionnaire'], array_intersect_key(
            miniappbackend::get_enabled_plugins(),
            ['questionnaire' => 1]
        ));
        $this->assertTrue(miniappbackend::enable_plugin('questionnaire', 0));
        $this->assertFalse(miniappbackend::enable_plugin('questionnaire', 0));
        $this->assertArrayNotHasKey('questionnaire', miniappbackend::get_enabled_plugins());
        $this->assertArrayHasKey('questionnaire', backend::get_installed_backends());
        $this->assertArrayNotHasKey('questionnaire', backend::get_available_backends());
        $this->assertNotContains('questionnaire', array_column(backend::get_installed_backends_instructions(), 'name'));

        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $this->assertStringNotContainsString(
            '### ' . get_string('pluginname', 'miniappbackend_questionnaire'),
            skill::get_markdown()
        );
        $response = self::call('mod_miniapp_get_backends', []);
        $this->assertNotContains('questionnaire', array_column($response['data']['backends'], 'name'));

        $this->assertTrue(miniappbackend::enable_plugin('questionnaire', 1));
        $this->assertArrayHasKey('questionnaire', backend::get_available_backends());
    }

    /**
     * The web services refuse a disabled backend for a new activity or a change of the backend, and keep it for an
     * activity that has it
     */
    public function test_web_services(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire', 'backendconfig' => '{"questions": []}']);
        $other = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        miniappbackend::enable_plugin('questionnaire', 0);

        $result = self::call('mod_miniapp_create_modules', ['courseid' => $course->id,
            'modules' => [['name' => 'Quiz', 'backend' => 'questionnaire', 'backendconfig' => '{"questions": []}']]]);
        $this->assertSame([], $result['data']['modules']);
        $this->assertSame(
            ['The backend "questionnaire" is disabled on this site.'],
            array_column($result['data']['warnings'], 'message')
        );

        $response = self::call('mod_miniapp_update_module', ['cmid' => $other->cmid, 'backend' => 'questionnaire']);
        $this->assertSame('The backend "questionnaire" is disabled on this site.', $response['exception']->message);

        $response = self::call('mod_miniapp_update_module', ['cmid' => $miniapp->cmid, 'backend' => 'questionnaire',
            'name' => 'Renamed']);
        $this->assertFalse($response['error']);
        $this->assertSame('Renamed', $DB->get_field('miniapp', 'name', ['id' => $miniapp->id]));
    }

    /**
     * An activity whose backend is disabled or not installed shows an error in place of the app and refuses its calls;
     * an activity without a backend works
     */
    public function test_activity_does_not_work(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>',
            'backend' => 'questionnaire', 'backendconfig' => '{"questions": []}']);
        $render = function () use ($course, $miniapp, $DB, &$PAGE): string {
            $PAGE = new \moodle_page();
            $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
            $PAGE->set_url($cm->url);
            $PAGE->set_cm($cm);
            $record = $DB->get_record('miniapp', ['id' => $miniapp->id]);
            return $PAGE->get_renderer('core')->render(new view($record, $cm, constants::VIEW_STUDENT, false));
        };
        $call = fn() => self::call('mod_miniapp_call_backend', ['cmid' => $miniapp->cmid, 'view' => 'student',
            'calls' => [['action' => 'start', 'data' => 'null']]]);
        $this->setUser($student);
        $this->assertStringContainsString('mod_miniapp-frame', $render());
        $this->assertFalse($call()['error']);

        miniappbackend::enable_plugin('questionnaire', 0);
        $html = $render();
        $this->assertStringNotContainsString('mod_miniapp-frame', $html);
        $this->assertStringContainsString(s(get_string(
            'activitybackendunavailable',
            'mod_miniapp',
            get_string('pluginname', 'miniappbackend_questionnaire')
        )), $html);
        $this->assertSame('activitybackendunavailable', $call()['exception']->errorcode);

        $DB->set_field('miniapp', 'backend', 'nosuchbackend', ['id' => $miniapp->id]);
        $this->assertStringContainsString(s(get_string('activitybackendunavailable', 'mod_miniapp', 'nosuchbackend')), $render());
        $this->assertSame('activitybackendunavailable', $call()['exception']->errorcode);

        $DB->set_field('miniapp', 'backend', '', ['id' => $miniapp->id]);
        backend::check_enabled($DB->get_record('miniapp', ['id' => $miniapp->id]));
        $this->assertStringContainsString('mod_miniapp-frame', $render());
    }

    /**
     * The page lists the backends with their state and their warnings
     */
    public function test_table(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url(miniappbackend::get_manage_url());
        miniappbackend::enable_plugin('questionnaire', 0);
        $html = (new backend_management_table())->get_content();
        $this->assertStringContainsString(get_string('pluginname', 'miniappbackend_questionnaire'), $html);
        $this->assertStringContainsString(get_string('warning'), $html);
        $this->assertStringContainsString('data-plugin="miniappbackend_questionnaire"', $html);
        $this->assertSame(
            '/admin/settings.php?section=miniappbackendplugins',
            miniappbackend::get_manage_url()->out_as_local_url(false)
        );
        $this->assertNotNull(\core_plugin_manager::instance()->get_plugin_info('mod_miniapp')->get_settings_url());
    }
}
