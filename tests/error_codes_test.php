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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\error_codes::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\api_exception::class)]
/**
 * Tests for the codes of the errors that an app gets
 *
 * @covers     \mod_miniapp\error_codes
 * @covers     \mod_miniapp\api_exception
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class error_codes_test extends \basic_testcase {
    /**
     * An error in English has its own code, a translated error the code of its error code, and any other error "error"
     */
    public function test_get(): void {
        $this->assertSame(error_codes::APPERROR, error_codes::get(new api_exception('Wrong data.')));
        $this->assertSame(error_codes::LATER, error_codes::get(new api_exception('Busy.', error_codes::LATER)));
        $this->assertSame(error_codes::CLOSED, error_codes::get(new \moodle_exception('activityclosed', 'mod_miniapp')));
        $this->assertSame(error_codes::NOTALLOWED, error_codes::get(new \moodle_exception('groupnotamember', 'group')));
        $this->assertSame(error_codes::SESSION, error_codes::get(new \moodle_exception('invalidsesskey')));
        $this->assertSame(error_codes::ERROR, error_codes::get(new \moodle_exception('nosuchcode', 'mod_miniapp')));
        $this->assertSame(error_codes::ERROR, error_codes::get(new \coding_exception('Bug')));
        $this->assertSame(error_codes::ERROR, error_codes::get(new \Exception('Database')));
    }

    /**
     * The message of an error in English is the text as it is, and an invalid value names its field
     */
    public function test_message(): void {
        $e = new api_exception('Wrong data.');
        $this->assertSame('Wrong data.', $e->getMessage());
        $this->assertSame('apierror', $e->errorcode);
        $this->assertSame('width: ' . get_string('validateerror', 'admin'), api_exception::invalid_value('width')->getMessage());
    }
}
