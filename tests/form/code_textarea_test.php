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

#[\PHPUnit\Framework\Attributes\CoversClass(code_textarea::class)]
/**
 * Tests for the textarea for code
 *
 * @covers     \mod_miniapp\form\code_textarea
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class code_textarea_test extends \advanced_testcase {
    /**
     * The textarea shows the value exactly as it is, character references included, so the form sends it back unchanged
     */
    public function test_value_round_trip(): void {
        global $OUTPUT;
        $value = "<script>const map = {\"'\": '&#39;', '\"': '&#x22;', '&': '&amp;'};</script>\n<p>Tom & Jerry &lt;3</p>";
        $element = new code_textarea('content', 'Content', ['id' => 'id_content']);
        $element->setValue($value);

        $html = $OUTPUT->mform_element($element, false, false, '', false);

        $doc = new \DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertSame($value, $doc->getElementsByTagName('textarea')->item(0)->textContent);
    }
}
