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
 * The channels of tool_realtime that keep the open pages of a board up to date
 *
 * Each board has a channel for each state that decides who receives its events: the channel details hold the channel
 * versions of the activity and of the board, and the visibility, the group mode and the grouping of the activity. When
 * one of them changes, the board has a new channel, and the pages on the old one receive nothing more.
 *
 * The backend works without tool_realtime: without REQUIRED_VERSION or a plugin of it that is set up, nothing is sent,
 * no page subscribes, and the pages update when the app asks.
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class realtime {
    /** @var string Component of the channels */
    public const COMPONENT = 'miniappbackend_collaboration';

    /** @var string Area of the channels */
    public const AREA = 'board';

    /** @var int The version of tool_realtime 2.2.0, with the subscription after the page has loaded, which the pages need */
    public const REQUIRED_VERSION = 2026121100;

    /** @var string The release of REQUIRED_VERSION, for the warning to admins */
    public const REQUIRED_RELEASE = '2.2.0';

    /**
     * Whether the site has tool_realtime REQUIRED_VERSION or later, with a plugin that is set up
     *
     * @return bool
     */
    public static function is_set_up(): bool {
        return (int)get_config('tool_realtime', 'version') >= self::REQUIRED_VERSION
            && class_exists(\tool_realtime\manager::class) && \tool_realtime\manager::is_enabled(self::COMPONENT);
    }

    /**
     * Whether the current user receives events, so that their pages can update by themselves
     *
     * @return bool
     */
    public static function can_subscribe(): bool {
        return self::is_set_up() && \tool_realtime\manager::can_subscribe(self::COMPONENT);
    }

    /**
     * The details of the current channel of a board, which the page compares with the channel that it is on
     *
     * @param \stdClass $miniapp the record of the activity, with its channel version
     * @param \cm_info $cm
     * @param \stdClass|null $board the row of the board, null before its first change
     * @return string
     */
    public static function get_details(\stdClass $miniapp, \cm_info $cm, ?\stdClass $board): string {
        return implode('-', [(int)$miniapp->channelversion, (int)($board->channelversion ?? 0), (int)$cm->visible,
            (int)groups_get_activity_groupmode($cm), (int)$cm->groupingid]);
    }

    /**
     * A channel of a board
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param string $details see get_details()
     * @return \tool_realtime\channel
     */
    public function channel(\cm_info $cm, int $groupid, string $details): \tool_realtime\channel {
        return new \tool_realtime\channel($cm->context, self::COMPONENT, self::AREA, $groupid, $details);
    }

    /**
     * Subscribes the page that is being rendered to a channel of a board
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param string $details see get_details()
     * @return string|null the hash of the channel, null when the user receives no events
     */
    public function subscribe(\cm_info $cm, int $groupid, string $details): ?string {
        if (!self::can_subscribe()) {
            return null;
        }
        $channel = $this->channel($cm, $groupid, $details);
        $channel->subscribe();
        return $channel->get_hash();
    }

    /**
     * Registers a channel of a board in the session, for a page that has loaded
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param string $details see get_details()
     * @return array|null ['hash' => string, 'subscription' => the data for subscribe() of tool_realtime/api], null when
     *     the user receives no events
     */
    public function register(\cm_info $cm, int $groupid, string $details): ?array {
        if (!self::can_subscribe()) {
            return null;
        }
        $channel = $this->channel($cm, $groupid, $details);
        $subscription = $channel->register_subscription();
        return $subscription === null ? null : ['hash' => $channel->get_hash(), 'subscription' => $subscription];
    }

    /**
     * Sends an event to the pages on a channel of a board, after the commit
     *
     * A failure, such as a server of tool_realtime that is down, does not fail the change: the next ping carries a
     * later number and brings the pages up to date.
     *
     * @param \cm_info $cm
     * @param int $groupid
     * @param string $details see get_details()
     * @param array|null $payload ['seq' => the board's number after the change], or null for the pages to sync and
     *     find the board's new channel
     */
    public function notify(\cm_info $cm, int $groupid, string $details, ?array $payload): void {
        if (!self::is_set_up()) {
            return;
        }
        try {
            $this->channel($cm, $groupid, $details)->notify($payload);
        } catch (\Throwable $e) {
            debugging('The pages of the board were not told about its change: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
