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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\backend::class)]
/**
 * Tests for the base class of the backends
 *
 * @covers     \mod_miniapp\backend
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class backend_test extends \advanced_testcase {
    /**
     * The empty backend has no initial data, uses the default transport and refuses calls
     */
    public function test_empty_backend(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $backend = backend::create($miniapp);

        $this->assertNull($backend->get_init_data($cm, constants::VIEW_STUDENT));
        $this->assertSame(constants::BRIDGE_DEFAULT_MODULE, $backend->get_page_module());
        $this->assertFalse($backend->show_group_selector($cm));
        $this->assertSame(0, $backend->get_upload_limit($cm, constants::VIEW_STUDENT));

        // Attempt files: the owner of the attempt, and the users who can view the submissions; no other file area.
        $student1 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $attempt = submissions::start($cm, $student1->id);
        $other = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $otherattempt = submissions::start(get_fast_modinfo($course)->get_cm($other->cmid), $student1->id);
        $this->setUser($student1);
        $this->assertTrue($backend->can_view_app_file($cm, constants::SUBMISSION_FILEAREA, $attempt->id, 'a.txt'));
        $this->assertFalse($backend->can_view_app_file($cm, constants::SUBMISSION_FILEAREA, $otherattempt->id, 'a.txt'));
        $this->assertFalse($backend->can_view_app_file($cm, 'board', $attempt->id, 'a.txt'));
        $this->setUser($student2);
        $this->assertFalse($backend->can_view_app_file($cm, constants::SUBMISSION_FILEAREA, $attempt->id, 'a.txt'));
        $this->setUser($teacher);
        $this->assertTrue($backend->can_view_app_file($cm, constants::SUBMISSION_FILEAREA, $attempt->id, 'a.txt'));
        $this->assertSame(
            [['error' => 'This mini app has no backend to receive the data.', 'code' => error_codes::APPERROR]],
            $backend->handle_calls($cm, constants::VIEW_STUDENT, [['action' => 'ping', 'data' => null]])
        );
    }

    /**
     * By default a backend is available, gives the page module no options, does not fix a group for the page, and
     * keeps the restored submissions but not the boards
     */
    public function test_default_hooks(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $none = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $questionnaire = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire']);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
        $this->setUser($student);

        $this->assertSame(backend::get_installed_backends(), backend::get_available_backends());
        foreach ([$none, $questionnaire] as $instance) {
            $cm = get_fast_modinfo($course)->get_cm($instance->cmid);
            $backend = backend::create($instance);
            $this->assertSame([], $backend->get_page_module_options($cm, constants::VIEW_STUDENT));
            $this->assertSame(0, $backend->get_page_group($cm));
            $record = (object)['data' => '{"x": 1}'];
            $this->assertSame($record, $backend->clean_restored_record('miniapp_submission', $record));
            foreach (['miniapp_board', 'miniapp_item', 'miniapp_itemlog'] as $table) {
                $this->assertNull($backend->clean_restored_record($table, $record));
            }
        }
    }

    /**
     * By default, deleting the data of users deletes their attempts with their files, and nothing of other users
     */
    public function test_delete_user_data(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $student1 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($course, 'student');
        foreach ([$student1, $student2] as $student) {
            get_file_storage()->create_file_from_string([
                'contextid' => $cm->context->id,
                'component' => 'mod_miniapp',
                'filearea' => constants::SUBMISSION_FILEAREA,
                'itemid' => submissions::start($cm, $student->id)->id,
                'filepath' => '/',
                'filename' => $student->username . '.txt',
            ], 'x');
        }
        $remaining = function () use ($DB, $cm): array {
            $fs = get_file_storage();
            $files = $fs->get_area_files($cm->context->id, 'mod_miniapp', constants::SUBMISSION_FILEAREA, false, 'filename', false);
            return [
                array_values($DB->get_fieldset('miniapp_submission', 'userid', ['miniappid' => $cm->instance])),
                array_values(array_map(fn($file) => $file->get_filename(), $files)),
            ];
        };
        $backend = backend::create($miniapp);

        $backend->delete_user_data($cm, []);
        $this->assertCount(2, $remaining()[0]);
        $backend->delete_user_data($cm, [$student1->id]);
        $this->assertEquals([[$student2->id], [$student2->username . '.txt']], $remaining());
    }

    /**
     * handle_calls() passes each call to handle_call(); an error fails only its call, with its message and its code for
     * the app, and a coding error fails all
     */
    public function test_handle_calls(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $backend = new class ($miniapp) extends backend {
            #[\Override]
            public function handle_call(\cm_info $cm, string $view, string $action, mixed $data): mixed {
                if ($action === 'fail') {
                    throw new \moodle_exception('activityclosed', 'mod_miniapp');
                } else if ($action === 'wrong') {
                    throw new api_exception('Wrong data.');
                } else if ($action === 'bug') {
                    throw new \coding_exception('Bug');
                }
                return [$view, $action, $data];
            }
        };

        $calls = [
            ['action' => 'echo', 'data' => ['a' => 1]],
            ['action' => 'fail', 'data' => null],
            ['action' => 'wrong', 'data' => null],
            ['action' => 'echo', 'data' => null],
        ];
        $this->assertSame([
            ['result' => ['student', 'echo', ['a' => 1]]],
            ['error' => get_string('activityclosed', 'mod_miniapp'), 'code' => error_codes::CLOSED],
            ['error' => 'Wrong data.', 'code' => error_codes::APPERROR],
            ['result' => ['student', 'echo', null]],
        ], $backend->handle_calls($cm, constants::VIEW_STUDENT, $calls));

        $this->expectException(\coding_exception::class);
        $backend->handle_calls($cm, constants::VIEW_STUDENT, [$calls[0], ['action' => 'bug', 'data' => null]]);
    }

    /**
     * Only users who can add or manage activities in some course, and site administrators, see the instructions of
     * the backends, and nobody while Mini app is disabled
     */
    public function test_require_can_view_instructions(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $refused = function (): ?string {
            try {
                backend::require_can_view_instructions();
                return null;
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        };

        $this->setGuestUser();
        $this->assertSame('nopermissions', $refused());
        $this->setUser($generator->create_user());
        $this->assertSame('nopermissions', $refused());
        $this->setUser($generator->create_and_enrol($course, 'student'));
        $this->assertSame('nopermissions', $refused());
        $this->setUser($generator->create_and_enrol($course, 'editingteacher'));
        $this->assertNull($refused());
        $this->setAdminUser();
        $this->assertNull($refused());

        \core\plugininfo\mod::enable_plugin('miniapp', 0);
        $this->assertSame('plugin_disabled', $refused());
    }
}
