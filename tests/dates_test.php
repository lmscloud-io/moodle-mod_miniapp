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

#[\PHPUnit\Framework\Attributes\CoversClass(dates::class)]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_refresh_events')]
/**
 * Tests for the dates of an activity and its calendar event
 *
 * @covers     \mod_miniapp\dates
 * @covers     ::miniapp_refresh_events
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class dates_test extends \advanced_testcase {
    /**
     * The activity is open from its opening time until its closing time; 0 means no such time
     */
    public function test_is_open(): void {
        $dates = fn(int $timeopen, int $timeclose) => (object)['timeopen' => $timeopen, 'timeclose' => $timeclose];
        $this->assertTrue(dates::is_open($dates(0, 0), 1000));
        $this->assertFalse(dates::is_open($dates(1001, 0), 1000));
        $this->assertTrue(dates::is_open($dates(1000, 0), 1000));
        $this->assertTrue(dates::is_open($dates(0, 1001), 1000));
        $this->assertFalse(dates::is_open($dates(0, 1000), 1000));
        $this->assertTrue(dates::is_open($dates(900, 1100), 1000));
    }

    /**
     * New dates move the open pages to new channels, unless only the closing time moves later while the activity is open
     */
    public function test_changes_channels(): void {
        $dates = fn(int $timeopen, int $timeclose) => (object)['timeopen' => $timeopen, 'timeclose' => $timeclose];
        $this->assertFalse(dates::changes_channels($dates(900, 1100), $dates(900, 1100), 1000));
        $this->assertTrue(dates::changes_channels($dates(900, 1100), $dates(800, 1100), 1000));
        $this->assertTrue(dates::changes_channels($dates(0, 1100), $dates(900, 1100), 1000));
        $this->assertTrue(dates::changes_channels($dates(900, 1100), $dates(900, 1050), 1000));
        $this->assertTrue(dates::changes_channels($dates(900, 0), $dates(900, 1200), 1000));

        // The closing time moves later, or goes, while the activity is open.
        $this->assertFalse(dates::changes_channels($dates(900, 1100), $dates(900, 1200), 1000));
        $this->assertFalse(dates::changes_channels($dates(900, 1100), $dates(900, 0), 1000));

        // The same before the opening time and after the closing time.
        $this->assertTrue(dates::changes_channels($dates(1050, 1100), $dates(1050, 1200), 1000));
        $this->assertTrue(dates::changes_channels($dates(900, 950), $dates(900, 1200), 1000));
    }

    /**
     * The opening time has a calendar event, which lasts until the closing time when that is at most 9 hours later
     */
    public function test_calendar_event(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $event = fn(int $instance) => $DB->get_record('event', ['modulename' => 'miniapp', 'instance' => $instance]);

        $none = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'timeclose' => 5000]);
        $this->assertFalse($event($none->id));

        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'name' => 'Vote',
            'timeopen' => 100000, 'timeclose' => 100000 + 9 * HOURSECS]);
        $record = $event($miniapp->id);
        $this->assertSame(
            ['Vote opens', dates::EVENT_OPEN, 100000, 9 * HOURSECS, CALENDAR_EVENT_TYPE_STANDARD],
            [$record->name, $record->eventtype, (int)$record->timestart, (int)$record->timeduration, (int)$record->type]
        );

        // A longer time until the closing time, or none, gives no duration.
        $update = function (array $settings) use ($course, $miniapp) {
            [, , , $data] = \get_moduleinfo_data(get_coursemodule_from_id('miniapp', $miniapp->cmid), $course);
            update_moduleinfo(get_coursemodule_from_id('miniapp', $miniapp->cmid), (object)($settings + (array)$data), $course);
        };
        $update(['timeclose' => 100000 + 9 * HOURSECS + 1]);
        $this->assertSame([100000, 0], [(int)$event($miniapp->id)->timestart, (int)$event($miniapp->id)->timeduration]);
        $update(['timeopen' => 200000, 'timeclose' => 0]);
        $this->assertSame([200000, 0], [(int)$event($miniapp->id)->timestart, (int)$event($miniapp->id)->timeduration]);
        $this->assertSame(1, $DB->count_records('event', ['modulename' => 'miniapp', 'instance' => $miniapp->id]));

        // Without an opening time there is no event.
        $update(['timeopen' => 0]);
        $this->assertFalse($event($miniapp->id));

        // The refresh creates the events again.
        $DB->set_field('miniapp', 'timeopen', 300000, ['id' => $miniapp->id]);
        miniapp_refresh_events($course->id);
        $this->assertSame(300000, (int)$event($miniapp->id)->timestart);
        $this->assertFalse($event($none->id));
    }

    /**
     * The course page and the activity header show the dates
     */
    public function test_get_dates(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $now = time();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'timeopen' => $now - 100, 'timeclose' => $now + 100]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $result = \core\activity_dates::get_dates_for_module($cm, (int)$user->id);
        $this->assertSame(
            [['timeopen', $now - 100], ['timeclose', $now + 100]],
            array_map(fn($date) => [$date['dataid'], $date['timestamp']], $result)
        );
        $this->assertSame(
            [get_string('activitydate:opened', 'course'), get_string('activitydate:closes', 'course')],
            array_column($result, 'label')
        );

        $none = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $this->assertSame([], \core\activity_dates::get_dates_for_module(
            get_fast_modinfo($course)->get_cm($none->cmid),
            (int)$user->id
        ));
    }
}
