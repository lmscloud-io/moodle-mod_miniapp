<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_miniapp\external;

use core_external\external_api;
use mod_miniapp\grades;
use mod_miniapp\submissions;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\external\import_submissions::class)]
/**
 * Tests for the web service function mod_miniapp_import_submissions
 *
 * @covers     \mod_miniapp\external\import_submissions
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class import_submissions_test extends \advanced_testcase {
    /**
     * Calls the function as the current user
     *
     * @param array $args
     * @return array the response of call_external_function()
     */
    private static function call(array $args): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function('mod_miniapp_import_submissions', $args);
    }

    /**
     * The description of the data of an entry gives the format of each backend that accepts the import
     */
    public function test_data_description(): void {
        $description = import_submissions::execute_parameters()->keys['entries']->content->keys['data']->desc;
        foreach (['collaboration', 'questionnaire'] as $name) {
            $classname = "\\miniappbackend_{$name}\\backend";
            $this->assertStringContainsString("\n- {$name}: " . $classname::get_import_format(), $description);
        }
    }

    /**
     * A manager imports an attempt and grades; a grade field left out keeps its value, and null clears it; a teacher
     * cannot import
     */
    public function test_execute(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'grade' => 10,
            'backend' => 'questionnaire', 'backendconfig' => '{"questions": [{"id": "q", "type": "text"}]}']);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'manager'));

        $response = self::call(['cmid' => $cm->id,
            'entries' => [['userid' => $student->id, 'data' => '{"answers": {"q": "On paper"}}']],
            'grades' => [['userid' => $student->id, 'grade' => 6, 'comment' => 'Good']]]);
        $this->assertFalse($response['error']);
        $this->assertSame(['entries' => 1, 'grades' => 1], $response['data']);
        $this->assertNotNull(submissions::get_attempt($cm, $student->id, 1));

        $response = self::call(['cmid' => $cm->id, 'grades' => [['userid' => $student->id, 'grade' => null]]]);
        $this->assertFalse($response['error']);
        $record = grades::get($miniapp->id)[$student->id];
        $this->assertNull($record->grade);
        $this->assertSame('Good', $record->feedback);

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $response = self::call(['cmid' => $cm->id, 'grades' => [['userid' => $student->id, 'comment' => 'x']]]);
        $this->assertTrue($response['error']);
        $this->assertSame('nopermissions', $response['exception']->errorcode);
    }
}
