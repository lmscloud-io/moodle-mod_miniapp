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
 * Backend whose pings fail, as when the server of tool_realtime is down
 *
 * @package    miniappbackend_collaboration
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class offline_backend extends backend {
    #[\Override]
    protected function get_realtime(): realtime {
        return new class extends realtime {
            #[\Override]
            public function channel(\cm_info $cm, int $groupid, string $details): \tool_realtime\channel {
                $context = $cm->context;
                return new class ($context, self::COMPONENT, self::AREA, $groupid, $details) extends \tool_realtime\channel {
                    #[\Override]
                    public function notify(?array $payload = null): void {
                        throw new \moodle_exception('error');
                    }
                };
            }
        };
    }
}
