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

use core\activity_dates;

/**
 * The opening and closing time of an activity, and its calendar event
 *
 * Outside these times the activity takes no answers and its boards are locked. 0 means no such time.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dates extends activity_dates {
    /** @var string Type of the calendar event at the opening time */
    public const EVENT_OPEN = 'open';

    /** @var int The longest time between the opening and the closing time that the calendar event shows as its duration */
    public const MAX_EVENT_DURATION = 9 * HOURSECS;

    /**
     * The dates shown on the course page and in the activity header
     *
     * @return array
     */
    protected function get_dates(): array {
        $now = time();
        $dates = [];
        $labels = ['timeopen' => ['opens', 'opened'], 'timeclose' => ['closes', 'closed']];
        foreach ($labels as $field => [$future, $past]) {
            $time = (int)($this->cm->customdata[$field] ?? 0);
            if ($time) {
                $dates[] = [
                    'dataid' => $field,
                    'label' => get_string('activitydate:' . ($time > $now ? $future : $past), 'course'),
                    'timestamp' => $time,
                ];
            }
        }
        return $dates;
    }

    /**
     * Whether the activity is open: after its opening time and before its closing time
     *
     * @param \stdClass $miniapp the record of the activity, with timeopen and timeclose
     * @param int|null $now
     * @return bool
     */
    public static function is_open(\stdClass $miniapp, ?int $now = null): bool {
        $now = $now ?? time();
        $timeopen = (int)($miniapp->timeopen ?? 0);
        $timeclose = (int)($miniapp->timeclose ?? 0);
        return (!$timeopen || $now >= $timeopen) && (!$timeclose || $now < $timeclose);
    }

    /**
     * Whether new dates move the open pages to new channels
     *
     * They do unless the dates are the same, or only the closing time moves later while the activity is open.
     *
     * @param \stdClass $old the record of the activity before the change
     * @param \stdClass $new the record of the activity after the change
     * @param int|null $now
     * @return bool
     */
    public static function changes_channels(\stdClass $old, \stdClass $new, ?int $now = null): bool {
        $oldclose = (int)$old->timeclose ?: PHP_INT_MAX;
        $newclose = (int)$new->timeclose ?: PHP_INT_MAX;
        if ((int)$old->timeopen !== (int)$new->timeopen) {
            return true;
        }
        return $newclose < $oldclose || ($newclose > $oldclose && !self::is_open($old, $now));
    }

    /**
     * Creates, updates or deletes the calendar event at the opening time
     *
     * The event lasts until the closing time when that is at most MAX_EVENT_DURATION later. The closing time has no
     * event of its own.
     *
     * @param \stdClass $miniapp the record of the activity
     * @param int $cmid
     */
    public static function update_event(\stdClass $miniapp, int $cmid): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/calendar/lib.php');
        $timeopen = (int)$miniapp->timeopen;
        $duration = (int)$miniapp->timeclose - $timeopen;
        $eventid = $DB->get_field('event', 'id', ['modulename' => 'miniapp', 'instance' => $miniapp->id,
            'eventtype' => self::EVENT_OPEN]);
        if (!$timeopen) {
            if ($eventid) {
                \calendar_event::load($eventid)->delete();
            }
            return;
        }
        $event = [
            'name' => get_string('calendaropen', 'mod_miniapp', $miniapp->name),
            'description' => format_module_intro('miniapp', $miniapp, $cmid, false),
            'format' => FORMAT_HTML,
            'timestart' => $timeopen,
            'timesort' => $timeopen,
            'timeduration' => $duration > 0 && $duration <= self::MAX_EVENT_DURATION ? $duration : 0,
            'visible' => instance_is_visible('miniapp', $miniapp),
        ];
        if ($eventid) {
            \calendar_event::load($eventid)->update((object)$event, false);
            return;
        }
        \calendar_event::create((object)($event + [
            'type' => CALENDAR_EVENT_TYPE_STANDARD,
            'eventtype' => self::EVENT_OPEN,
            'courseid' => $miniapp->course,
            'groupid' => 0,
            'userid' => 0,
            'modulename' => 'miniapp',
            'instance' => $miniapp->id,
        ]), false);
    }
}
