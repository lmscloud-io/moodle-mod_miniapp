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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\external\call_backend::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\backend::class)]
/**
 * Tests for the web service function mod_miniapp_call_backend
 *
 * @covers     \mod_miniapp\external\call_backend
 * @covers     \mod_miniapp\backend
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class call_backend_test extends \advanced_testcase {
    /**
     * Call the function the way the page does, through validation of parameters and results
     *
     * @param array $args
     * @return array The cleaned result, or the exception as an array with errorcode
     */
    private static function call(array $args): array {
        $_POST['sesskey'] = sesskey();
        $response = external_api::call_external_function('mod_miniapp_call_backend', $args, true);
        return $response['error'] ? (array)$response['exception'] : $response['data'];
    }

    /**
     * Every call gets its own result, however many calls there are
     */
    public function test_results(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $none = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $questionnaire = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire']);
        $calls = array_fill(0, 50, ['action' => 'ping', 'data' => json_encode(['text' => str_repeat('x', 100000)])]);

        $result = self::call(['cmid' => $none->cmid, 'view' => 'student', 'calls' => $calls]);
        $error = 'This mini app has no backend to receive the data.';
        $this->assertSame(array_fill(0, 50, $error), array_column($result['results'], 'error'));
        $this->assertSame(array_fill(0, 50, ''), array_column($result['results'], 'result'));
        $this->assertSame(array_fill(0, 50, 'apperror'), array_column($result['results'], 'code'));

        $result = self::call(['cmid' => $questionnaire->cmid, 'view' => 'student', 'calls' => array_slice($calls, 0, 1)]);
        $this->assertSame(['The backend does not support the action "ping".'], array_column($result['results'], 'error'));
    }

    /**
     * A placeholder in a value that an app sends is removed, so that no reader gets their key in a URL of another site
     */
    public function test_placeholders_removed(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $config = '{"collections": [{"id": "notes", "fields": {"t": {"type": "html"}}, "visible": ["t"]}]}';
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'collaboration', 'backendconfig' => $config]);
        $value = '<img src="https://other.example/?@@FILEURL@@&amp;f=@@PLUGINFILE@@&amp;g=&#64;&#64;FILEURL&#64;&#64;">';
        $calls = [['action' => 'write', 'data' => json_encode(['collection' => 'notes', 'values' => ['t' => $value]])]];

        $result = self::call(['cmid' => $miniapp->cmid, 'view' => 'student', 'calls' => $calls]);
        $this->assertSame('', $result['results'][0]['error']);
        $this->assertSame('', $result['results'][0]['code']);
        $this->assertStringNotContainsString('file.php', $result['results'][0]['result']);
        $this->assertStringNotContainsString('@@', $DB->get_field('miniapp_item', 'data', ['miniappid' => $miniapp->id]));
    }

    /**
     * An error message reaches the app as it is, even when it has a "<", as a translation or a question id can
     */
    public function test_error_message_with_tags(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire']);
        $call = ['action' => 'save', 'data' => json_encode(['answers' => ['<b>q</b>' => 'a'], 'finish' => false])];

        $result = self::call(['cmid' => $miniapp->cmid, 'view' => 'student', 'calls' => [$call]]);
        $this->assertSame(['There is no question with the id "<b>q</b>".'], array_column($result['results'], 'error'));
    }

    /**
     * The group of the page is 0 without a group mode, and a group that the user can see in the activity with one
     */
    public function test_groupid(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_and_enrol($course, 'student');
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student->id]);
        $nogroups = $generator->create_module('miniapp', ['course' => $course->id]);
        $separate = $generator->create_module('miniapp', ['course' => $course->id, 'groupmode' => SEPARATEGROUPS]);
        $visible = $generator->create_module('miniapp', ['course' => $course->id, 'groupmode' => VISIBLEGROUPS]);
        $this->setUser($student);
        $call = ['action' => 'ping', 'data' => 'null'];
        $passed = [['result' => '', 'error' => 'This mini app has no backend to receive the data.', 'code' => 'apperror']];
        $request = fn(\stdClass $instance, ?int $groupid) => self::call(['cmid' => $instance->cmid, 'view' => 'student',
            'calls' => [$call]] + ($groupid === null ? [] : ['groupid' => $groupid]));

        $this->assertSame($passed, $request($nogroups, null)['results']);
        $this->assertSame($passed, $request($nogroups, 0)['results']);
        $this->assertSame('groupnotamember', $request($nogroups, $group1->id)['errorcode']);
        $this->assertSame($passed, $request($separate, 0)['results']);
        $this->assertSame($passed, $request($separate, $group1->id)['results']);
        $this->assertSame('groupnotamember', $request($separate, $group2->id)['errorcode']);
        $this->assertSame('groupnotamember', $request($separate, -1)['errorcode']);
        $this->assertSame($passed, $request($visible, $group2->id)['results']);
    }

    /**
     * The request is refused for the teacher view without the capability, an unknown view and data that is not JSON
     */
    public function test_refused(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $call = ['action' => 'ping', 'data' => 'null'];

        $result = self::call(['cmid' => $miniapp->cmid, 'view' => 'teacher', 'calls' => [$call]]);
        $this->assertSame('nopermissions', $result['errorcode']);
        $result = self::call(['cmid' => $miniapp->cmid, 'view' => 'other', 'calls' => [$call]]);
        $this->assertSame(
            ['apierror', 'view: ' . get_string('validateerror', 'admin')],
            [$result['errorcode'], $result['message']]
        );
        $result = self::call(['cmid' => $miniapp->cmid, 'view' => 'student',
            'calls' => [$call, ['action' => 'ping', 'data' => 'not json']]]);
        $this->assertSame(
            ['apierror', 'data: ' . get_string('validateerror', 'admin')],
            [$result['errorcode'], $result['message']]
        );
    }
}
