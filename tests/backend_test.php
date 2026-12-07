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
        $this->assertSame(
            [['error' => get_string('nobackendcalls', 'mod_miniapp')]],
            $backend->handle_calls($cm, constants::VIEW_STUDENT, [['action' => 'ping', 'data' => null]])
        );
    }

    /**
     * handle_calls() passes each call to handle_call(); an error fails only its call, a coding error fails all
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
                    throw new \moodle_exception('invalidview', 'mod_miniapp');
                } else if ($action === 'bug') {
                    throw new \coding_exception('Bug');
                }
                return [$view, $action, $data];
            }
        };

        $calls = [
            ['action' => 'echo', 'data' => ['a' => 1]],
            ['action' => 'fail', 'data' => null],
            ['action' => 'echo', 'data' => null],
        ];
        $this->assertSame([
            ['result' => ['student', 'echo', ['a' => 1]]],
            ['error' => get_string('invalidview', 'mod_miniapp')],
            ['result' => ['student', 'echo', null]],
        ], $backend->handle_calls($cm, constants::VIEW_STUDENT, $calls));

        $this->expectException(\coding_exception::class);
        $backend->handle_calls($cm, constants::VIEW_STUDENT, [$calls[0], ['action' => 'bug', 'data' => null]]);
    }
}
