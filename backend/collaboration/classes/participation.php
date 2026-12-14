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

namespace miniappbackend_collaboration;

/**
 * The participation of a user in the data of their submission: the counts and the rate limit of each collection
 *
 * The data is {"collections": {"<id>": {"writes", "hidden", "first", "last", "recent"}}}: the writes (creations and
 * changes), the user's items that moderators hid, the times of the first and the last write, and the times of the
 * writes in the window of the rate limit. The counts are for the whole activity, all boards together.
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class participation {
    /**
     * Counts one more write in a collection, unless the rate limit refuses it
     *
     * @param array $data the data of the submission, decoded with arrays
     * @param \stdClass $collection
     * @param int $now
     * @return array the new data
     * @throws \moodle_exception ratelimited or ratelimitedone, with the seconds to wait
     */
    public static function check_and_count(array $data, \stdClass $collection, int $now): array {
        $counts = self::get_counts($data, $collection->id);
        $seconds = $collection->ratelimit->seconds;
        $recent = array_values(array_filter($counts['recent'], fn($time) => $time > $now - $seconds));
        if (count($recent) >= $collection->ratelimit->count) {
            $wait = min($recent) + $seconds - $now;
            throw new \moodle_exception($wait > 1 ? 'ratelimited' : 'ratelimitedone', 'miniappbackend_collaboration', '', $wait);
        }
        $recent[] = $now;
        $data['collections'][$collection->id] = [
            'writes' => $counts['writes'] + 1,
            'hidden' => $counts['hidden'],
            'first' => $counts['first'] ?: $now,
            'last' => $now,
            'recent' => $recent,
        ];
        return $data;
    }

    /**
     * Changes the number of the user's items that moderators hid
     *
     * @param array $data the data of the submission, decoded with arrays
     * @param string $collection
     * @param int $delta
     * @return array the new data
     */
    public static function add_hidden(array $data, string $collection, int $delta): array {
        $counts = self::get_counts($data, $collection);
        $counts['hidden'] = max(0, $counts['hidden'] + $delta);
        $data['collections'][$collection] = $counts;
        return $data;
    }

    /**
     * Counts a write that an import brings, at the time when the student made it, outside the rate limit
     *
     * @param array $data the decoded data of the submission
     * @param string $collection
     * @param int $time
     * @return array the data with the counts
     */
    public static function count_import(array $data, string $collection, int $time): array {
        $counts = self::get_counts($data, $collection);
        $data['collections'][$collection] = [
            'writes' => $counts['writes'] + 1,
            'hidden' => $counts['hidden'],
            'first' => $counts['first'] ? min($counts['first'], $time) : $time,
            'last' => max($counts['last'], $time),
            'recent' => $counts['recent'],
        ];
        return $data;
    }

    /**
     * The counts of a submission that a restore brings, in the form that check_and_count() writes
     *
     * @param mixed $data the decoded data of the submission
     * @return array with collections: collection id => writes, hidden, first, last and recent
     */
    public static function clean(mixed $data): array {
        $stored = is_array($data) && is_array($data['collections'] ?? null) ? $data['collections'] : [];
        $collections = [];
        foreach ($stored as $id => $counts) {
            if (!is_array($counts)) {
                continue;
            }
            $clean = [];
            foreach (['writes', 'hidden', 'first', 'last'] as $name) {
                $clean[$name] = is_int($counts[$name] ?? null) ? max(0, $counts[$name]) : 0;
            }
            $clean['recent'] = array_values(array_filter(is_array($counts['recent'] ?? null) ? $counts['recent'] : [], 'is_int'));
            $collections[$id] = $clean;
        }
        return ['collections' => $collections];
    }

    /**
     * The counts of a collection
     *
     * @param array $data
     * @param string $collection
     * @return array writes, hidden, first, last and recent
     */
    public static function get_counts(array $data, string $collection): array {
        return ($data['collections'][$collection] ?? []) + ['writes' => 0, 'hidden' => 0, 'first' => 0, 'last' => 0,
            'recent' => []];
    }
}
