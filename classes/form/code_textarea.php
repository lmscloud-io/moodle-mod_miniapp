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

namespace mod_miniapp\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/form/textarea.php');

/**
 * Textarea for code, such as the HTML of the app, that gives the browser its value exactly as it is
 *
 * The template of the textarea escapes the value with s(), which leaves numeric character references such as
 * &#39; as they are: the browser would decode them, and the form would send back the characters instead.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class code_textarea extends \MoodleQuickForm_textarea {
    /**
     * Export for template, with every ampersand of the value as &#38; while s() leaves numeric references as they are
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output) {
        $context = parent::export_for_template($output);
        if (s('&#38;') === '&#38;') {
            $context['value'] = str_replace('&', '&#38;', (string)$context['value']);
        }
        return $context;
    }
}
