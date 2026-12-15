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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Steps of Mini app
 *
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_mod_miniapp extends behat_base {
    /**
     * Drops a file on a field, as a user who drags it from the computer
     *
     * The browser cannot be driven to drag a real file, so the step sends the drag and drop events with a file made in
     * the page.
     *
     * @When I drop the file :filename with the content :content on the :field field
     * @param string $filename
     * @param string $content
     * @param string $field the label of the field
     */
    public function i_drop_file_on_field(string $filename, string $content, string $field): void {
        $id = $this->find_field($field)->getAttribute('id');
        $this->execute_script('(function() {
            const field = document.getElementById(' . json_encode($id) . ');
            const transfer = new DataTransfer();
            transfer.items.add(new File([' . json_encode($content) . '], ' . json_encode($filename) . '));
            ["dragenter", "dragover", "drop"].forEach((type) => field.dispatchEvent(
                new DragEvent(type, {bubbles: true, cancelable: true, dataTransfer: transfer})));
        })();');
    }
}
