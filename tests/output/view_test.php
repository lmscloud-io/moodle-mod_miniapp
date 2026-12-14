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

namespace mod_miniapp\output;

use mod_miniapp\app_files;
use mod_miniapp\backend;
use mod_miniapp\constants;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\output\view::class)]
/**
 * Tests for the page with the app
 *
 * @covers     \mod_miniapp\output\view
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class view_test extends \advanced_testcase {
    /**
     * The frame gets the app and the bridge gets its configuration exactly as they are, entities included, with the
     * base of the URLs of user pictures
     */
    public function test_attributes_keep_entities(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $script = "<script>const quote = '&#39;', dquote = \"&#34;\", amp = '&amp;';</script>";
        $text = 'Say &#34;hi&#34; &amp; &#39;bye&#39;';
        $config = json_encode(['questions' => [['id' => 'q', 'type' => 'text', 'display' => ['text' => $text]]]]);
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'content' => '<p>App</p>' . $script, 'backend' => 'questionnaire', 'backendconfig' => $config]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $record = $DB->get_record('miniapp', ['id' => $miniapp->id]);
        $this->setUser($student);
        $PAGE->set_url($cm->url);
        $PAGE->set_cm($cm);

        $html = $PAGE->get_renderer('core')->render(new view($record, $cm, constants::VIEW_STUDENT, false));

        $doc = new \DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $frame = $doc->getElementsByTagName('iframe')->item(0);
        $this->assertStringEndsWith('<p>App</p>' . $script, $frame->getAttribute('srcdoc'));
        $bridgeconfig = json_decode($frame->getAttribute('data-config'), true);
        $this->assertSame($text, $bridgeconfig['initdata']['questions'][0]['display']['text']);
        $this->assertSame(
            \moodle_url::make_file_url('/mod/miniapp/file.php', '/' . $cm->id . '/' . app_files::get_key($cm) . '/user/')
                ->out(false),
            $bridgeconfig['userpictureurl']
        );
    }

    /**
     * The frame can download files, and the page knows how large a recording may be, or why the user cannot upload;
     * an app without a backend gets no user pictures, and the view creates no file key for it
     */
    public function test_frame_uploads(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $render = function (array $settings) use ($course, $DB, $PAGE): \DOMElement {
            $settings += ['course' => $course->id, 'content' => '<p>App</p>'];
            $instance = $this->getDataGenerator()->create_module('miniapp', $settings);
            $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
            $PAGE->set_url($cm->url);
            $record = $DB->get_record('miniapp', ['id' => $instance->id]);
            $html = $PAGE->get_renderer('core')->render(new view($record, $cm, constants::VIEW_STUDENT, false));
            $doc = new \DOMDocument();
            $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
            return $doc->getElementsByTagName('iframe')->item(0);
        };

        $frame = $render([]);
        $this->assertContains('allow-downloads', explode(' ', $frame->getAttribute('sandbox')));
        $this->assertFalse($frame->hasAttribute('allow'));
        $config = json_decode($frame->getAttribute('data-config'), true);
        $this->assertSame([0, get_string('uploadnotaccepted', 'mod_miniapp')], [$config['uploadlimit'], $config['uploaderror']]);
        $this->assertSame('', $config['userpictureurl']);
        $this->assertFalse($DB->record_exists('user_private_key', ['script' => constants::FILES_KEY_SCRIPT]));

        $backendconfig = json_encode(['questions' => [['id' => 'q', 'type' => 'file', 'accept' => ['*'], 'maxbytes' => 10]]]);
        $frame = $render(['backend' => 'questionnaire', 'backendconfig' => $backendconfig]);
        $config = json_decode($frame->getAttribute('data-config'), true);
        $this->assertSame([10, ''], [$config['uploadlimit'], $config['uploaderror']]);

        $this->setGuestUser();
        $frame = $render(['backend' => 'questionnaire', 'backendconfig' => $backendconfig]);
        $config = json_decode($frame->getAttribute('data-config'), true);
        $this->assertSame([0, get_string('uploadguest', 'mod_miniapp')], [$config['uploadlimit'], $config['uploaderror']]);
    }

    /**
     * The editors of the activity see what the content security policy blocks, unless the site allows external resources
     */
    public function test_show_blocked(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $instance = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>']);
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
        $record = $DB->get_record('miniapp', ['id' => $instance->id]);
        $PAGE->set_url($cm->url);
        $showblocked = function (\stdClass $user) use ($record, $cm, $PAGE): bool {
            $this->setUser($user);
            $html = $PAGE->get_renderer('core')->render(new view($record, $cm, constants::VIEW_STUDENT, false));
            $doc = new \DOMDocument();
            $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
            return json_decode($doc->getElementsByTagName('iframe')->item(0)->getAttribute('data-config'), true)['showblocked'];
        };

        $this->assertTrue($showblocked($teacher));
        $this->assertFalse($showblocked($student));
        set_config('allowexternal', 1, 'mod_miniapp');
        $this->assertFalse($showblocked($teacher));
    }

    /**
     * The page module gets the course module id as a number, the options of the backend, and the transport the group of
     * the page, 0 for the questionnaire also under separate groups
     */
    public function test_page_module_options(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
        $instance = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>',
            'backend' => 'questionnaire']);
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
        $this->setUser($student);
        $PAGE->set_url($cm->url);
        $record = $DB->get_record('miniapp', ['id' => $instance->id]);

        $html = $PAGE->get_renderer('core')->render(new view($record, $cm, constants::VIEW_STUDENT, false));
        $doc = new \DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $config = json_decode($doc->getElementsByTagName('iframe')->item(0)->getAttribute('data-config'), true);
        $this->assertSame((int)$cm->id, $config['cmid']);
        $this->assertSame([], $config['pagemoduleoptions']);
        $this->assertSame(0, $config['groupid']);
        $this->assertNotEquals(0, groups_get_activity_group($cm));
    }

    /**
     * The buttons that switch between the views have the texts of the activity, or the default ones
     */
    public function test_view_buttons(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $instance = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>',
            'teachercontent' => '<p>Teacher</p>', 'studentviewlabel' => 'Play the game', 'teacherviewlabel' => '']);
        $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
        $PAGE->set_url($cm->url);
        $record = $DB->get_record('miniapp', ['id' => $instance->id]);

        $data = (new view($record, $cm, constants::VIEW_TEACHER, true))->export_for_template($PAGE->get_renderer('core'));
        $this->assertSame(['Play the game', 'Teacher view'], array_column($data['views'], 'name'));
    }

    /**
     * A frame with the height "auto" starts at the initial height and the page resizes it; other heights are fixed
     */
    public function test_height(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $auto = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>']);
        $fixed = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>',
            'height' => '70vh']);

        foreach ([[$auto, '600px', true], [$fixed, '70vh', false]] as [$instance, $height, $autoheight]) {
            $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
            $PAGE->set_url($cm->url);
            $record = $DB->get_record('miniapp', ['id' => $instance->id]);
            $data = (new view($record, $cm, constants::VIEW_STUDENT, false))->export_for_template($PAGE->get_renderer('core'));
            $this->assertSame($height, $data['height']);
            $bridgeconfig = json_decode(htmlspecialchars_decode($data['config'], ENT_QUOTES | ENT_HTML401), true);
            $this->assertSame($autoheight, $bridgeconfig['autoheight']);
        }
    }

    /**
     * One line above the frame has the completion of the activity and opens its description and completion requirements
     */
    public function test_about(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        set_config('enablelinearnav', 0, 'format_topics');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1, 'format' => 'topics']);
        $student = $generator->create_and_enrol($course, 'student');
        $manual = $generator->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>',
            'intro' => '<p>Read this first</p>', 'completion' => COMPLETION_TRACKING_MANUAL]);
        $automatic = $generator->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>',
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1, 'backend' => 'questionnaire',
            'backendconfig' => '{"questions": []}']);
        // The generator replaces an empty description with its own text, but not one that is blank HTML.
        $plain = $generator->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>', 'intro' => '<p></p>']);
        $export = function (\stdClass $instance) use ($DB, $PAGE): array {
            $cm = get_fast_modinfo($instance->course)->get_cm($instance->cmid);
            $PAGE->set_url($cm->url);
            $record = $DB->get_record('miniapp', ['id' => $instance->id]);
            return (new view($record, $cm, constants::VIEW_STUDENT, false))->export_for_template($PAGE->get_renderer('core'));
        };
        $this->setUser($student);

        // Manual completion: the button stays in view, the description opens from the line.
        $data = $export($manual);
        $this->assertTrue($data['hasinfo']);
        $this->assertStringContainsString('Read this first', $data['about']);
        $this->assertStringNotContainsString('toggle-manual-completion', $data['about']);
        $this->assertStringContainsString('data-action="toggle-manual-completion"', $data['completion']);

        // Automatic completion: the requirements open from the line, and "Done" stays in view once complete.
        $data = $export($automatic);
        $this->assertStringContainsString(get_string('completiondetail:submit', 'mod_miniapp'), $data['about']);
        $this->assertStringNotContainsString(get_string('done', 'core_completion'), $data['completion']);
        $cm = get_fast_modinfo($course)->get_cm($automatic->cmid);
        \mod_miniapp\submissions::finish($cm, \mod_miniapp\submissions::start($cm, $student->id), null, null);
        $this->assertStringContainsString(get_string('done', 'core_completion'), $export($automatic)['completion']);

        // Without a description and without completion there is no line.
        $data = $export($plain);
        $this->assertFalse($data['hasinfo']);
        $this->assertSame('', $data['about'] . $data['completion']);
    }

    /**
     * The student view tells the user whether their attempts are stored or are a preview
     */
    public function test_submit_note(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $viewer = $generator->create_and_enrol($course, 'guest');
        $both = $generator->create_and_enrol($course, 'editingteacher');
        $generator->enrol_user($both->id, $course->id, 'student');
        $questionnaire = $generator->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>',
            'backend' => 'questionnaire', 'backendconfig' => '{"questions": []}']);
        $nobackend = $generator->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>']);
        $export = function (\stdClass $instance, string $view, bool $canswitch) use ($DB, $PAGE): array {
            $cm = get_fast_modinfo($instance->course)->get_cm($instance->cmid);
            $PAGE->set_url($cm->url);
            $record = $DB->get_record('miniapp', ['id' => $instance->id]);
            return (new view($record, $cm, $view, $canswitch))->export_for_template($PAGE->get_renderer('core'));
        };
        $capability = get_capability_string('mod/miniapp:submit');

        // A student gets no note and, without the switch, no line for it.
        $this->setUser($student);
        $data = $export($questionnaire, constants::VIEW_STUDENT, false);
        $this->assertSame('', $data['note']);
        $this->assertFalse($data['hasviewbar']);

        // A teacher gets a preview, also without the switch, but no note in the teacher view or without a backend.
        $this->setUser($teacher);
        $data = $export($questionnaire, constants::VIEW_STUDENT, false);
        $this->assertSame(get_string('submitnote:nocapability', 'mod_miniapp', $capability), $data['note']);
        $this->assertTrue($data['hasviewbar']);
        $this->assertSame('', $export($questionnaire, constants::VIEW_TEACHER, true)['note']);
        $this->assertSame('', $export($nobackend, constants::VIEW_STUDENT, false)['note']);

        // An enrolled user who can only view gets a preview, without the capability.
        $this->setUser($viewer);
        $data = $export($questionnaire, constants::VIEW_STUDENT, false);
        $this->assertSame(get_string('submitnote:preview', 'mod_miniapp'), $data['note']);

        // A teacher who is also a student participates.
        $this->setUser($both);
        $data = $export($questionnaire, constants::VIEW_STUDENT, true);
        $this->assertSame(get_string('submitnote:allowed', 'mod_miniapp', $capability), $data['note']);

        // An administrator who is not enrolled gets a preview.
        $this->setAdminUser();
        $data = $export($questionnaire, constants::VIEW_STUDENT, true);
        $this->assertSame(get_string('submitnote:notenrolled', 'mod_miniapp'), $data['note']);
    }

    /**
     * The backend decides who gets the group selector, in either view
     */
    public function test_group_selector(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $student = $generator->create_and_enrol($course, 'student');
        $group = $generator->create_group(['courseid' => $course->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
        $nobackend = $generator->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>',
            'teachercontent' => '<p>Teacher</p>']);
        $questionnaire = $generator->create_module('miniapp', ['course' => $course->id, 'content' => '<p>App</p>',
            'teachercontent' => '<p>Teacher</p>', 'backend' => 'questionnaire', 'backendconfig' => '{"stats": "always"}']);
        $otherscourse = $generator->create_course();
        $generator->enrol_user($teacher->id, $otherscourse->id, 'editingteacher');
        $nogroups = $generator->create_module('miniapp', ['course' => $otherscourse->id, 'content' => '<p>App</p>',
            'teachercontent' => '<p>Teacher</p>', 'backend' => 'questionnaire', 'backendconfig' => '{"stats": "always"}']);
        $selector = function (\stdClass $instance, string $view, bool $canswitch) use ($DB, $PAGE): string {
            $cm = get_fast_modinfo($instance->course)->get_cm($instance->cmid);
            $PAGE->set_url($cm->url);
            $record = $DB->get_record('miniapp', ['id' => $instance->id]);
            return (new view($record, $cm, $view, $canswitch))->export_for_template($PAGE->get_renderer('core'))['groupselector'];
        };

        $this->setUser($teacher);
        $this->assertSame('', $selector($nobackend, constants::VIEW_TEACHER, true));
        $this->assertNotSame('', $selector($questionnaire, constants::VIEW_TEACHER, true));
        $this->assertNotSame('', $selector($questionnaire, constants::VIEW_STUDENT, true));
        $this->assertSame('', $selector($nogroups, constants::VIEW_TEACHER, true));
        $this->setUser($student);
        $this->assertSame('', $selector($nobackend, constants::VIEW_STUDENT, false));
        $this->assertNotSame('', $selector($questionnaire, constants::VIEW_STUDENT, false));
    }
}
