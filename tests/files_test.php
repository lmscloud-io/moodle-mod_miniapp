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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\files::class)]
/**
 * Tests for the files that the content of a mini app can use
 *
 * @covers     \mod_miniapp\files
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class files_test extends \advanced_testcase {
    /**
     * The placeholder becomes the URL of file.php with the key of the current user for this activity, which expires
     */
    public function test_rewrite_urls(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $this->setUser($user);

        $this->assertSame('<p>No files</p>', files::rewrite_urls('<p>No files</p>', $cm));
        $this->assertFalse($DB->record_exists('user_private_key', []));

        $content = files::rewrite_urls('<img src="@@PLUGINFILE@@/img/cat.png">', $cm);
        $key = $DB->get_record('user_private_key', [], '*', MUST_EXIST);
        $this->assertSame(
            [constants::FILES_KEY_SCRIPT, (int)$user->id, (int)$cm->id, (intdiv(time(), DAYSECS) + 2) * DAYSECS],
            [$key->script, (int)$key->userid, (int)$key->instance, (int)$key->validuntil]
        );
        $url = "{$CFG->wwwroot}/mod/miniapp/file.php/{$cm->id}/{$key->value}/files/img/cat.png";
        $this->assertSame('<img src="' . $url . '">', $content);

        // The files of the app have the same key, and it is deleted with the activity.
        files::rewrite_urls('@@PLUGINFILE@@/a.png', $cm);
        $this->assertSame($key->value, app_files::get_key($cm));
        $this->assertSame(1, $DB->count_records('user_private_key', []));
        miniapp_delete_instance($miniapp->id);
        $this->assertFalse($DB->record_exists('user_private_key', []));
    }

    /**
     * The placeholder is replaced in every string of the data, with one key for all of them
     */
    public function test_rewrite_urls_in_data(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);

        $data = ['questions' => [['id' => 'q1', 'image' => '@@PLUGINFILE@@/q1.png', 'max' => 5]], 'none' => null];
        $plain = ['a' => 'No files', 'b' => [1, true]];
        $this->assertSame($plain, files::rewrite_urls_in_data($plain, $cm));
        $this->assertNull(files::rewrite_urls_in_data(null, $cm));
        $this->assertFalse($DB->record_exists('user_private_key', []));

        $result = files::rewrite_urls_in_data($data + ['sound' => '@@PLUGINFILE@@/a.mp3'], $cm);
        $key = $DB->get_field('user_private_key', 'value', ['script' => constants::FILES_KEY_SCRIPT], MUST_EXIST);
        $url = "{$CFG->wwwroot}/mod/miniapp/file.php/{$cm->id}/{$key}/files";
        $this->assertSame(['questions' => [['id' => 'q1', 'image' => $url . '/q1.png', 'max' => 5]], 'none' => null,
            'sound' => $url . '/a.mp3'], $result);
    }

    /**
     * A key logs in its user, the guest included where the course allows guests, and file.php then needs access to the
     * activity
     */
    public function test_require_key_login(): void {
        global $DB, $PAGE, $USER;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_and_enrol($course, 'student');
        $suspended = $generator->create_and_enrol($course, 'student');
        $DB->set_field('user', 'suspended', 1, ['id' => $suspended->id]);
        $cmid = $generator->create_module('miniapp', ['course' => $course->id])->cmid;
        $guestid = guest_user()->id;
        $login = function (string $key) use ($cmid): ?string {
            global $PAGE;
            $PAGE = new \moodle_page();
            $this->setUser(null);
            try {
                $this->assertEquals($cmid, files::require_key_login($cmid, $key)->id);
                return null;
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        };
        $key = fn(\stdClass|int $user, string $script = constants::FILES_KEY_SCRIPT) =>
            create_user_key($script, is_object($user) ? $user->id : $user, $cmid, null, time() + DAYSECS);

        $this->assertNull($login($key($student)));
        $this->assertEquals($student->id, $USER->id);
        $this->assertSame('suspended', $login($key($suspended)));
        // A key of another script is not valid.
        $this->assertSame('invalidkey', $login($key($student, 'mod_miniapp')));

        // The guest needs a course that allows guests.
        $guestkey = $key($guestid);
        $this->assertSame('requireloginerror', $login($guestkey));
        $DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['courseid' => $course->id, 'enrol' => 'guest']);
        $this->assertNull($login($guestkey));
        $this->assertTrue(isguestuser());
    }
}
