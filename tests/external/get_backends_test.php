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

namespace mod_miniapp\external;

use core_external\external_api;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\external\get_backends::class)]
/**
 * Tests for the web service function mod_miniapp_get_backends
 *
 * @covers     \mod_miniapp\external\get_backends
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_backends_test extends \advanced_testcase {
    /**
     * Calls the function as the current user
     *
     * @return array the response of call_external_function()
     */
    private static function call(): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function('mod_miniapp_get_backends', []);
    }

    /**
     * The installed backends are returned with their instructions to a teacher
     */
    public function test_execute(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));

        $response = self::call();
        $this->assertFalse($response['error']);
        $backends = array_column($response['data']['backends'], null, 'name');
        $this->assertSame('Questionnaire', $backends['questionnaire']['displayname']);
        $this->assertSame(
            \miniappbackend_questionnaire\backend::get_instructions(),
            $backends['questionnaire']['instructions']
        );
    }

    /**
     * Only users who can add or manage activities in some course get the backends, and site administrators
     */
    public function test_capability(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $response = self::call();
        $this->assertTrue($response['error']);
        $this->assertSame('nopermissions', $response['exception']->errorcode);

        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertTrue(self::call()['error']);

        $this->setAdminUser();
        $this->assertFalse(self::call()['error']);
    }

    /**
     * Nobody gets the backends while Mini app is disabled on the site
     */
    public function test_disabled(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        \core\plugininfo\mod::enable_plugin('miniapp', 0);
        $response = self::call();
        $this->assertTrue($response['error']);
        $this->assertSame('plugin_disabled', $response['exception']->errorcode);
        $this->assertSame('Mini app disabled.', $response['exception']->message);
    }
}
