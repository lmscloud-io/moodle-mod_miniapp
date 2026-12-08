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

#[\PHPUnit\Framework\Attributes\CoversClass(user_data::class)]
/**
 * Tests for the check of user data
 *
 * @covers     \mod_miniapp\user_data
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class user_data_test extends \advanced_testcase {
    /**
     * An activity has user data once a user has an attempt or a grade in it
     */
    public function test_exists(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $other = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);

        $this->assertFalse(user_data::exists($miniapp->id));
        submissions::start(get_fast_modinfo($course)->get_cm($miniapp->cmid), $student->id);
        $this->assertTrue(user_data::exists($miniapp->id));
        $this->assertFalse(user_data::exists($other->id));

        // A grade from a teacher is user data too.
        $this->setAdminUser();
        grades::save(get_fast_modinfo($course)->get_cm($other->cmid), [['userid' => $student->id, 'grade' => 1.0]]);
        $this->assertTrue(user_data::exists($other->id));
    }
}
