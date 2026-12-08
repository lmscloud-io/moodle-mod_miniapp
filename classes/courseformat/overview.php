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

use core\output\action_link;
use core\url;
use core_courseformat\local\overview\overviewitem;
use mod_miniapp\submissions;
use mod_miniapp\backend;
use mod_miniapp\constants;

/**
 * Mini app overview integration (for Moodle 5.1+)
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overview extends \core_courseformat\activityoverviewbase {
    /**
     * Constructor.
     *
     * @param \cm_info $cm the course module instance.
     * @param \core\output\renderer_helper $rendererhelper the renderer helper.
     */
    public function __construct(
        \cm_info $cm,
        /** @var \core\output\renderer_helper $rendererhelper the renderer helper */
        protected readonly \core\output\renderer_helper $rendererhelper,
    ) {
        parent::__construct($cm);
    }

    #[\Override]
    public function get_extra_overview_items(): array {
        return ['needsgrading' => $this->get_extra_needs_grading_overview()];
    }

    /**
     * The number of attempts that need grading, for the users who grade them
     *
     * @return overviewitem|null
     */
    private function get_extra_needs_grading_overview(): ?overviewitem {
        global $DB;
        if (!has_capability('mod/miniapp:grade', $this->cm->context)) {
            return null;
        }
        $miniapp = $DB->get_record('miniapp', ['id' => $this->cm->instance], '*', MUST_EXIST);
        if (!backend::create($miniapp)->allows_submissions()) {
            return null;
        }
        $count = submissions::count_needs_grading($this->cm);
        $url = new url('/mod/miniapp/view.php', ['id' => $this->cm->id, 'view' => constants::VIEW_TEACHER]);
        return new overviewitem(
            name: get_string('needsgrading', 'mod_miniapp'),
            value: $count,
            content: $count ? new action_link($url, (string)$count) : '0',
        );
    }
}
