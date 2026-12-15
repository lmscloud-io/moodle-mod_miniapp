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
 * With a format, the user can also drop a file on the field or choose one with the link under it, to load its text,
 * and copy or download the text with the buttons over it.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class code_textarea extends \MoodleQuickForm_textarea {
    /** @var string Format of an HTML document */
    public const HTML = 'html';

    /** @var string Format of JSON */
    public const JSON = 'json';

    /** @var string the format of the code, HTML or JSON; empty for a field that loads no files */
    protected string $format;

    /**
     * Constructor
     *
     * @param string|null $elementname
     * @param string|null $elementlabel
     * @param mixed $attributes
     * @param string $format the format of the code, HTML or JSON, whose files the field loads; empty to load no files
     */
    public function __construct($elementname = null, $elementlabel = null, $attributes = null, string $format = '') {
        parent::__construct($elementname, $elementlabel, $attributes);
        $this->format = $format;
    }

    /**
     * Export for template, with every ampersand of the value as &#38; while s() leaves numeric references as they are
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output) {
        global $PAGE;
        $context = parent::export_for_template($output);
        if (s('&#38;') === '&#38;') {
            $context['value'] = str_replace('&', '&#38;', (string)$context['value']);
        }
        if ($this->format !== '' && !$this->isFrozen()) {
            $link = \html_writer::link('#', get_string('codechoosefile', 'miniapp'), ['role' => 'button',
                'data-action' => 'mod_miniapp-choosefile']);
            [$hint, $accept] = match ($this->format) {
                self::HTML => [get_string('codehint_html', 'miniapp', $link), ['.html', '.htm', '.txt']],
                self::JSON => [get_string('codehint_json', 'miniapp', $link), ['.json', '.txt']],
            };
            $PAGE->requires->js_call_amd('mod_miniapp/code_textarea', 'init', [[
                'id' => $this->getAttribute('id'),
                'hint' => $hint,
                'accept' => implode(',', $accept),
                'filename' => $this->getName() . $accept[0],
                'copylabel' => get_string('codecopy_label', 'miniapp', $this->getLabel()),
                'downloadlabel' => get_string('codedownload_label', 'miniapp', $this->getLabel()),
            ]]);
        }
        return $context;
    }
}
