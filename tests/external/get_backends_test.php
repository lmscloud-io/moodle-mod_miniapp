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
     * The installed backends are returned with their instructions
     */
    public function test_execute(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());

        $_POST['sesskey'] = sesskey();
        $response = external_api::call_external_function('mod_miniapp_get_backends', []);
        $this->assertFalse($response['error']);
        $backends = array_column($response['data']['backends'], null, 'name');
        $this->assertSame('Questionnaire', $backends['questionnaire']['displayname']);
        $this->assertSame(
            \miniappbackend_questionnaire\backend::get_instructions(),
            $backends['questionnaire']['instructions']
        );
    }
}
