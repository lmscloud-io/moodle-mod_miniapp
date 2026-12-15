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
use mod_miniapp\submissions;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\external\create_modules::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\external\pre_update::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\external\update_module::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\external\edit_content::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\external\helper::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\files::class)]
/**
 * Tests for the web service functions that create, read and change Mini app activities
 *
 * @covers     \mod_miniapp\external\create_modules
 * @covers     \mod_miniapp\external\pre_update
 * @covers     \mod_miniapp\external\update_module
 * @covers     \mod_miniapp\external\edit_content
 * @covers     \mod_miniapp\external\helper
 * @covers     \mod_miniapp\files
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class modules_test extends \advanced_testcase {
    /**
     * Call a function the way a web service client does, through validation of parameters and results
     *
     * @param string $name Function name
     * @param array $args
     * @return mixed The cleaned result
     */
    private static function call(string $name, array $args): mixed {
        $_POST['sesskey'] = sesskey();
        $response = external_api::call_external_function($name, $args);
        if ($response['error']) {
            throw new \moodle_exception('error', 'error', '', null, json_encode($response['exception']));
        }
        return $response['data'];
    }

    /**
     * What tells the error of a call apart: its error code, or the message of an error in English
     *
     * @param \moodle_exception $e The exception that call() threw
     * @return string
     */
    private static function error_of(\moodle_exception $e): string {
        $exception = json_decode($e->debuginfo);
        return $exception->errorcode === 'apierror' ? $exception->message : $exception->errorcode;
    }

    /**
     * What tells the warnings of a call apart: their codes, or the messages of the warnings in English
     *
     * @param array $warnings
     * @return string[]
     */
    private static function warnings_of(array $warnings): array {
        return array_map(fn($w) => $w['warningcode'] === 'apierror' ? $w['message'] : $w['warningcode'], $warnings);
    }

    /**
     * Fetch the grade item of a mini app
     *
     * @param int $miniappid
     * @param int $courseid
     * @return \grade_item|false
     */
    private static function get_grade_item(int $miniappid, int $courseid) {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        return \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'miniapp', 'iteminstance' => $miniappid,
            'itemnumber' => 0, 'courseid' => $courseid]);
    }

    /**
     * The icon comes from a draft area with one SVG file, which replaces the icon; an empty draft area removes it
     */
    public function test_icon(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8"/></svg>';

        $result = self::call('mod_miniapp_create_modules', [
            'courseid' => $course->id,
            'modules' => [
                ['name' => 'Game', 'icondraftitemid' => self::create_draft_area(['star.svg' => $svg])],
                ['name' => 'Bad icon', 'icondraftitemid' => self::create_draft_area(['star.png' => 'png'])],
            ],
        ]);
        $this->assertCount(1, $result['modules']);
        $this->assertSame(1, $result['warnings'][0]['itemid']);
        $this->assertSame(['The icon must be one SVG file.'], self::warnings_of($result['warnings']));
        $cmid = $result['modules'][0]['cmid'];
        $expected = ['filename' => 'star.svg', 'size' => strlen($svg), 'mimetype' => 'image/svg+xml'];
        $this->assertSame($expected, self::call('mod_miniapp_pre_update', ['cmid' => $cmid])['icon']);

        // A new icon replaces the old one; a wrong one is refused and changes nothing.
        $moon = self::create_draft_area(['moon.svg' => $svg]);
        self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'icondraftitemid' => $moon]);
        $this->assertSame('moon.svg', self::call('mod_miniapp_pre_update', ['cmid' => $cmid])['icon']['filename']);
        $twoicons = self::create_draft_area(['a.svg' => $svg, 'b.svg' => $svg]);
        foreach ([self::create_draft_area(['moon.png' => 'png']), $twoicons] as $draftitemid) {
            try {
                self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'icondraftitemid' => $draftitemid]);
                $this->fail('A wrong icon must be refused');
            } catch (\moodle_exception $e) {
                $this->assertSame('The icon must be one SVG file.', self::error_of($e));
            }
        }
        $this->assertSame('moon.svg', self::call('mod_miniapp_pre_update', ['cmid' => $cmid])['icon']['filename']);

        // An empty draft area removes the icon.
        self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'icondraftitemid' => self::create_draft_area([])]);
        $this->assertArrayNotHasKey('icon', self::call('mod_miniapp_pre_update', ['cmid' => $cmid]));
    }

    /**
     * Several activities are created in one call; the ones that fail are reported without stopping the others
     */
    public function test_create_modules(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2, 'groupmode' => SEPARATEGROUPS]);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));

        $result = self::call('mod_miniapp_create_modules', [
            'courseid' => $course->id,
            'modules' => [
                ['name' => 'Poll', 'section' => 1, 'content' => '<p>Vote</p>', 'teachercontent' => '<p>Results</p>',
                    'backend' => 'questionnaire', 'backendconfig' => '{"maxattempts": 2}', 'width' => '800px', 'height' => '80vh',
                    'grade' => 10, 'gradepass' => 6, 'groupmode' => VISIBLEGROUPS, 'showdescription' => true,
                    'timeopen' => 100000, 'timeclose' => 200000],
                ['name' => 'Bad width', 'width' => '100'],
                ['name' => 'Bad config', 'backendconfig' => '{a: 1}'],
                ['name' => 'Missing backend', 'backend' => 'nosuchbackend'],
                ['name' => 'Bad passing grade', 'grade' => 10, 'gradepass' => 11],
                ['name' => 'Bad dates', 'timeopen' => 200000, 'timeclose' => 100000],
                ['name' => 'Defaults'],
            ],
        ]);

        $this->assertSame([0, 6], array_column($result['modules'], 'index'));
        $this->assertSame([1, 2, 3, 4, 5], array_column($result['warnings'], 'itemid'));
        $expected = [
            'width: ' . get_string('validateerror', 'admin'),
            'The configuration is not valid JSON: Syntax error',
            'The backend "nosuchbackend" is not installed.',
            'The passing grade must be between 0 and the maximum grade.',
            'closebeforeopen',
        ];
        $this->assertSame($expected, self::warnings_of($result['warnings']));

        $poll = $DB->get_record('miniapp', ['id' => $result['modules'][0]['miniappid']]);
        $this->assertSame('<p>Vote</p>', $poll->content);
        $this->assertSame('<p>Results</p>', $poll->teachercontent);
        $this->assertSame('questionnaire', $poll->backend);
        $this->assertSame('{"maxattempts": 2}', $poll->backendconfig);
        $this->assertSame(['width' => '800px', 'height' => '80vh'], json_decode($poll->displayconfig, true));
        $this->assertEquals(10, $poll->grade);
        $this->assertEquals([100000, 200000], [$poll->timeopen, $poll->timeclose]);
        $this->assertEquals(6, self::get_grade_item($poll->id, $course->id)->gradepass);
        $groupmode = $DB->get_field('course_modules', 'groupmode', ['id' => $result['modules'][0]['cmid']]);
        $this->assertEquals(VISIBLEGROUPS, $groupmode);
        $this->assertEquals(1, $DB->get_field('course_modules', 'showdescription', ['id' => $result['modules'][0]['cmid']]));

        $defaults = $DB->get_record('miniapp', ['id' => $result['modules'][1]['miniappid']]);
        $this->assertSame('', $defaults->backend);
        $this->assertEquals(0, $defaults->grade);
        $this->assertEquals([0, 0], [$defaults->timeopen, $defaults->timeclose]);
        $this->assertSame(['width' => '100%', 'height' => 'auto'], json_decode($defaults->displayconfig, true));
        $groupmode = $DB->get_field('course_modules', 'groupmode', ['id' => $result['modules'][1]['cmid']]);
        $this->assertEquals(SEPARATEGROUPS, $groupmode);
        $this->assertEquals(0, $DB->get_field('course_modules', 'showdescription', ['id' => $result['modules'][1]['cmid']]));
    }

    /**
     * Only the fields given change, and the values read with pre_update can be sent back unchanged
     */
    public function test_pre_update_and_update_module(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));

        $result = self::call('mod_miniapp_create_modules', [
            'courseid' => $course->id,
            'modules' => [['name' => 'Game', 'content' => '<p>Play</p>', 'width' => '90vw', 'height' => '500px',
                'backend' => 'questionnaire', 'backendconfig' => '{"questions": []}', 'grade' => 20, 'gradepass' => 10,
                'studentviewlabel' => 'Try it']],
        ]);
        $cmid = $result['modules'][0]['cmid'];
        $miniappid = $result['modules'][0]['miniappid'];

        $settings = self::call('mod_miniapp_pre_update', ['cmid' => $cmid]);
        $this->assertArrayNotHasKey('content', $settings);
        $this->assertSame('90vw', $settings['width']);
        $this->assertSame('500px', $settings['height']);
        $this->assertSame('Try it', $settings['studentviewlabel']);
        $this->assertSame('', $settings['teacherviewlabel']);
        $this->assertArrayNotHasKey('icon', $settings);
        $this->assertSame('questionnaire', $settings['backend']);
        $this->assertEquals(10, $settings['gradepass']);
        $this->assertFalse($settings['showdescription']);

        self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'content' => '<p>Play again</p>']);
        $miniapp = $DB->get_record('miniapp', ['id' => $miniappid]);
        $this->assertSame('<p>Play again</p>', $miniapp->content);
        $expected = ['width' => '90vw', 'height' => '500px', 'studentviewlabel' => 'Try it'];
        $this->assertSame($expected, json_decode($miniapp->displayconfig, true));
        $this->assertSame('questionnaire', $miniapp->backend);
        $this->assertEquals(10, self::get_grade_item($miniappid, $course->id)->gradepass);

        $settings = self::call('mod_miniapp_pre_update', ['cmid' => $cmid, 'includehtml' => true]);
        $this->assertSame('<p>Play again</p>', $settings['content']);
        unset($settings['miniappid'], $settings['courseid'], $settings['files']);
        self::call('mod_miniapp_update_module', $settings);
        $after = $DB->get_record('miniapp', ['id' => $miniappid]);
        unset($miniapp->timemodified, $after->timemodified);
        $this->assertEquals($miniapp, $after);

        self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'height' => '70vh', 'gradepass' => 15,
            'studentviewlabel' => '', 'teacherviewlabel' => 'Results', 'showdescription' => true]);
        $miniapp = $DB->get_record('miniapp', ['id' => $miniappid]);
        $expected = ['width' => '90vw', 'height' => '70vh', 'teacherviewlabel' => 'Results'];
        $this->assertSame($expected, json_decode($miniapp->displayconfig, true));
        $this->assertEquals(15, self::get_grade_item($miniappid, $course->id)->gradepass);
        $this->assertEquals(1, $DB->get_field('course_modules', 'showdescription', ['id' => $cmid]));
        $this->assertTrue(self::call('mod_miniapp_pre_update', ['cmid' => $cmid])['showdescription']);

        self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'timeclose' => 300000]);
        $settings = self::call('mod_miniapp_pre_update', ['cmid' => $cmid]);
        $this->assertSame([0, 300000], [$settings['timeopen'], $settings['timeclose']]);
    }

    /**
     * A change is checked against the stored values of the fields that are not given
     */
    public function test_update_module_validation(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));

        $result = self::call('mod_miniapp_create_modules', [
            'courseid' => $course->id,
            'modules' => [['name' => 'Game', 'grade' => 20]],
        ]);
        $cmid = $result['modules'][0]['cmid'];

        $changes = [
            'The passing grade must be between 0 and the maximum grade.' => ['gradepass' => 25],
            'height: ' . get_string('validateerror', 'admin') => ['height' => '50%'],
            'The configuration is not valid JSON: Syntax error' => ['backendconfig' => 'not json'],
            'closebeforeopen' => ['timeopen' => 2000, 'timeclose' => 1000],
        ];
        foreach ($changes as $error => $change) {
            try {
                self::call('mod_miniapp_update_module', ['cmid' => $cmid] + $change);
                $this->fail('Invalid change must be refused: ' . json_encode($change));
            } catch (\moodle_exception $e) {
                $this->assertSame($error, self::error_of($e));
            }
        }

        // The opening time is checked against the stored closing time.
        self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'timeclose' => 1000]);
        try {
            self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'timeopen' => 2000]);
            $this->fail('The opening time must be before the closing time');
        } catch (\moodle_exception $e) {
            $this->assertSame('closebeforeopen', json_decode($e->debuginfo)->errorcode);
        }

        // Once the activity has user data, the backend cannot change, and the same backend can be given.
        $cm = get_fast_modinfo($course)->get_cm($cmid);
        submissions::start($cm, $this->getDataGenerator()->create_and_enrol($course, 'student')->id);
        try {
            self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'backend' => 'questionnaire']);
            $this->fail('The backend of an activity with user data must not change');
        } catch (\moodle_exception $e) {
            $this->assertSame('backendlocked', json_decode($e->debuginfo)->errorcode);
        }
        self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'backend' => '', 'name' => 'Renamed']);
        $this->assertSame('Renamed', get_fast_modinfo($course)->get_cm($cmid)->name);
    }

    /**
     * Create a draft area of the current user with the given files
     *
     * @param array $files path => content
     * @return int draft item id
     */
    private static function create_draft_area(array $files): int {
        global $USER;
        $draftitemid = file_get_unused_draft_itemid();
        foreach ($files as $path => $content) {
            get_file_storage()->create_file_from_string([
                'contextid' => \context_user::instance($USER->id)->id,
                'component' => 'user',
                'filearea' => 'draft',
                'itemid' => $draftitemid,
                'filepath' => dirname('/' . $path) === '/' ? '/' : dirname('/' . $path) . '/',
                'filename' => basename($path),
            ], $content);
        }
        return $draftitemid;
    }

    /**
     * Files are added with the new activity, then added, replaced and deleted without touching the others
     */
    public function test_files(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));

        $result = self::call('mod_miniapp_create_modules', [
            'courseid' => $course->id,
            'modules' => [['name' => 'Game', 'content' => '<img src="@@PLUGINFILE@@/img/cat.png">',
                'filesdraftitemid' => self::create_draft_area(['img/cat.png' => 'cat', 'words.json' => '[]'])]],
        ]);
        $cmid = $result['modules'][0]['cmid'];
        $files = self::call('mod_miniapp_pre_update', ['cmid' => $cmid])['files'];
        $this->assertSame(['words.json', 'img/cat.png'], array_column($files, 'path'));
        $this->assertSame([2, 3], array_column($files, 'size'));
        $this->assertSame('application/json', $files[0]['mimetype']);

        self::call('mod_miniapp_update_module', [
            'cmid' => $cmid,
            'filesdraftitemid' => self::create_draft_area(['words.json' => '["a"]', 'img/dog.png' => 'dog']),
            'deletefiles' => ['img/cat.png'],
        ]);
        $files = self::call('mod_miniapp_pre_update', ['cmid' => $cmid])['files'];
        $this->assertSame(['words.json', 'img/dog.png'], array_column($files, 'path'));
        $this->assertSame([5, 3], array_column($files, 'size'));

        // A missing file to delete is refused before the settings or the files change.
        try {
            self::call('mod_miniapp_update_module', ['cmid' => $cmid, 'name' => 'Not saved',
                'deletefiles' => ['words.json', 'img/cat.png']]);
            $this->fail('Deleting a missing file must be refused');
        } catch (\moodle_exception $e) {
            $this->assertSame('filenotfound', json_decode($e->debuginfo)->errorcode);
        }
        $result = self::call('mod_miniapp_pre_update', ['cmid' => $cmid]);
        $this->assertSame(['words.json', 'img/dog.png'], array_column($result['files'], 'path'));
        $this->assertNotSame('Not saved', $result['name']);
    }

    /**
     * Pieces of the HTML are replaced in order, with either line ending, and nothing is saved when one of them cannot be applied
     */
    public function test_edit_content(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));

        $result = self::call('mod_miniapp_create_modules', [
            'courseid' => $course->id,
            'modules' => [['name' => 'Game', 'content' => '<p class="a">One</p><p class="b">Two</p>',
                'teachercontent' => '<p>Key</p>', 'height' => '500px']],
        ]);
        $cmid = $result['modules'][0]['cmid'];
        $miniappid = $result['modules'][0]['miniappid'];

        self::call('mod_miniapp_edit_content', ['cmid' => $cmid, 'edits' => [
            ['oldtext' => 'One', 'newtext' => 'First'],
            ['oldtext' => '<p class="b">Two</p>', 'newtext' => ''],
            ['oldtext' => 'First', 'newtext' => 'Only'],
        ]]);
        self::call('mod_miniapp_edit_content', ['cmid' => $cmid, 'field' => 'teachercontent', 'edits' => [
            ['oldtext' => 'Key', 'newtext' => 'Answer key'],
        ]]);
        $miniapp = $DB->get_record('miniapp', ['id' => $miniappid]);
        $this->assertSame('<p class="a">Only</p>', $miniapp->content);
        $this->assertSame('<p>Answer key</p>', $miniapp->teachercontent);
        $this->assertSame(['width' => '100%', 'height' => '500px'], json_decode($miniapp->displayconfig, true));

        $failures = [
            'Edit 2: the old text was not found' => [['oldtext' => 'Only', 'newtext' => 'X'],
                ['oldtext' => 'Missing', 'newtext' => 'Y']],
            'Edit 1: the old text occurs 2 times' => [['oldtext' => 'p', 'newtext' => 'div']],
        ];
        foreach ($failures as $error => $edits) {
            try {
                self::call('mod_miniapp_edit_content', ['cmid' => $cmid, 'edits' => $edits]);
                $this->fail('The edits must be refused: ' . json_encode($edits));
            } catch (\moodle_exception $e) {
                $this->assertStringStartsWith($error, self::error_of($e));
            }
        }
        $this->assertSame('<p class="a">Only</p>', $DB->get_field('miniapp', 'content', ['id' => $miniappid]));

        // A document stored with carriage returns, as a browser sends it, takes edits with either line ending.
        $DB->set_field('miniapp', 'content', "<p class=\"a\">Only</p>\r\n<p>Last</p>", ['id' => $miniappid]);
        self::call('mod_miniapp_edit_content', ['cmid' => $cmid, 'edits' => [
            ['oldtext' => "</p>\n<p>Last", 'newtext' => "</p>\n<p>End"],
            ['oldtext' => "Only</p>\r\n", 'newtext' => "First</p>\r\n"],
        ]]);
        $this->assertSame("<p class=\"a\">First</p>\n<p>End</p>", $DB->get_field('miniapp', 'content', ['id' => $miniappid]));
    }
}
