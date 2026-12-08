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

namespace mod_miniapp\courseformat;

use mod_miniapp\submissions;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\courseformat\overview::class)]
/**
 * Tests for the activity overview of Mini app
 *
 * @covers     \mod_miniapp\courseformat\overview
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class overview_test extends \advanced_testcase {
    /**
     * Graders see the number of attempts that need grading; students do not
     */
    public function test_needs_grading(): void {
        if (!class_exists(\core_courseformat\activityoverviewbase::class)) {
            $this->markTestSkipped('The activity overview exists from Moodle 5.0');
        }
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'questionnaire', 'backendconfig' => '{"questions": []}']);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        submissions::finish($cm, submissions::start($cm, $student->id), null, null, true);

        $this->setUser($teacher);
        $overview = \core_courseformat\local\overview\overviewfactory::create($cm);
        $item = $overview->get_extra_overview_items()['needsgrading'];
        $this->assertSame(1, $item->get_value());
        $this->assertSame(get_string('needsgrading', 'mod_miniapp'), $item->get_name());
        $this->setUser($student);
        $overview = \core_courseformat\local\overview\overviewfactory::create($cm);
        $this->assertNull($overview->get_extra_overview_items()['needsgrading']);
    }
}
