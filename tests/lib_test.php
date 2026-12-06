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

#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_add_instance')]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_delete_instance')]
#[\PHPUnit\Framework\Attributes\CoversClass(\backup_miniapp_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_miniapp_activity_structure_step::class)]
/**
 * Tests for Mini app
 *
 * @covers     ::miniapp_add_instance
 * @covers     ::miniapp_delete_instance
 * @covers     \backup_miniapp_activity_structure_step
 * @covers     \restore_miniapp_activity_structure_step
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lib_test extends \advanced_testcase {
    /**
     * Test create and delete module
     */
    public function test_create_delete_module(): void {
        global $CFG, $DB;
        $this->resetAfterTest();

        // Disable recycle bin so we are testing module deletion and not backup.
        set_config('coursebinenable', 0, 'tool_recyclebin');

        // Create an instance of a module.
        $course = $this->getDataGenerator()->create_course();
        $mod = $this->getDataGenerator()->create_module(
            'miniapp',
            ['course' => $course->id]
        );
        $cm = get_coursemodule_from_instance('miniapp', $mod->id);

        // Assert it was created.
        $this->assertNotEmpty(\context_module::instance($mod->cmid));
        $this->assertEquals($mod->id, $cm->instance);
        $this->assertEquals('miniapp', $cm->modname);
        $this->assertEquals(1, $DB->count_records('miniapp', ['id' => $mod->id]));
        $this->assertEquals(1, $DB->count_records('course_modules', ['id' => $cm->id]));

        // Delete module.
        if ($CFG->branch < 502) {
            course_delete_module($cm->id);
        } else {
            \core_courseformat\formatactions::cm($course->id)->delete($cm->id);
        }
        $this->assertEquals(0, $DB->count_records('miniapp', ['id' => $mod->id]));
        $this->assertEquals(0, $DB->count_records('course_modules', ['id' => $cm->id]));
    }

    /**
     * Test module backup and restore by duplicating it
     */
    public function test_backup_restore(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        // Createa a module.
        $course = $this->getDataGenerator()->create_course();
        $mod = $this->getDataGenerator()->create_module(
            'miniapp',
            ['course' => $course->id, 'name' => 'My test module']
        );
        $cm = get_coursemodule_from_instance('miniapp', $mod->id);

        // Duplicate the module - it will backup and restore this module.
        if ($CFG->branch < 502) {
            $cmnew = duplicate_module($course, $cm);
        } else {
            $cmnew = \core_courseformat\formatactions::cm($course->id)->duplicate($cm->id);
        }

        $this->assertNotNull($cmnew);
        $this->assertGreaterThan($cm->id, $cmnew->id);
        $this->assertGreaterThan($mod->id, $cmnew->instance);
        $this->assertEquals('miniapp', $cmnew->modname);

        $name = $DB->get_field('miniapp', 'name', ['id' => $cmnew->instance]);
        $this->assertEquals('My test module (copy)', $name);
        // TODO: check other fields and related tables.
    }
}
