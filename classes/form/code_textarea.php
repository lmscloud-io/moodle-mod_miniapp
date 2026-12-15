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
 * With file types, the user can also drop a file on the field or choose one with the link under it, to load its text,
 * and copy or download the text with the buttons over it.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class code_textarea extends \MoodleQuickForm_textarea {
    /** @var string[] the file types whose text the field loads, as extensions with their dots */
    protected array $accept;

    /** @var string the identifier of the string in mod_miniapp under the field, with {$a} for the link to choose a file */
    protected string $hint;

    /**
     * Constructor
     *
     * @param string|null $elementname
     * @param string|null $elementlabel
     * @param mixed $attributes
     * @param string[] $accept the file types whose text the field loads, such as ['.html', '.txt']; none to load no files
     * @param string $hint the identifier of the string in mod_miniapp under the field, with {$a} for the link to choose a
     *     file, such as "Paste the HTML, drag an HTML file here, or {$a}."
     */
    public function __construct(
        $elementname = null,
        $elementlabel = null,
        $attributes = null,
        array $accept = [],
        string $hint = ''
    ) {
        parent::__construct($elementname, $elementlabel, $attributes);
        $this->accept = $accept;
        $this->hint = $hint;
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
        if ($this->accept && $this->hint !== '' && !$this->isFrozen()) {
            $link = \html_writer::link('#', get_string('codechoosefile', 'miniapp'), ['role' => 'button',
                'data-action' => 'mod_miniapp-choosefile']);
            $PAGE->requires->js_call_amd('mod_miniapp/code_textarea', 'init', [[
                'id' => $this->getAttribute('id'),
                'hint' => get_string($this->hint, 'miniapp', $link),
                'accept' => implode(',', $this->accept),
                'filename' => $this->getName() . $this->accept[0],
                'copylabel' => get_string('codecopy_label', 'miniapp', $this->getLabel()),
                'downloadlabel' => get_string('codedownload_label', 'miniapp', $this->getLabel()),
            ]]);
        }
        return $context;
    }
}
