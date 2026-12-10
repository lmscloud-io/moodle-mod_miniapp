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

require_once(__DIR__ . '/../../../../../../lib/behat/behat_base.php');

use Behat\Gherkin\Node\TableNode;
use Behat\Mink\Exception\ExpectationException;

/**
 * Steps of the Collaboration backend: another user writes or locks the board while the page is open, and files for the
 * inputs of the app
 *
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_miniappbackend_collaboration extends behat_base {
    /**
     * Gives a user a profile picture
     *
     * @Given the user :username has the profile picture :filepath
     * @param string $username
     * @param string $filepath path of an image from the root of the site
     */
    public function user_has_profile_picture(string $username, string $filepath): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gdlib.php');
        $user = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        $picture = process_new_icon(\context_user::instance($user->id), 'user', 'icon', 0, $CFG->dirroot . '/' . $filepath);
        $DB->set_field('user', 'picture', $picture, ['id' => $user->id]);
    }

    /**
     * Writes an item as a user on the board of a mini app without group mode, as the app of that user would
     *
     * Each row of the table is a field and its value. A value that is JSON, such as a number, is decoded; any other
     * value is text.
     *
     * @Given :username writes in the collection :collection of the mini app :name:
     * @param string $username
     * @param string $collection
     * @param string $name the name of the activity
     * @param TableNode $table field and value in each row
     */
    public function user_writes_in_collection(string $username, string $collection, string $name, TableNode $table): void {
        $values = [];
        foreach ($table->getRowsHash() as $field => $value) {
            $decoded = json_decode($value, true);
            $values[$field] = $decoded === null && $value !== 'null' ? $value : $decoded;
        }
        $this->call_as($username, $name, 'write', ['collection' => $collection, 'values' => $values]);
    }

    /**
     * Locks the board of a mini app without group mode as a user, as the app of that user would
     *
     * @Given :username locks the board of the mini app :name
     * @param string $username
     * @param string $name the name of the activity
     */
    public function user_locks_board(string $username, string $name): void {
        $this->call_as($username, $name, 'lock', ['locked' => true]);
    }

    /**
     * Unlocks the board of a mini app without group mode as a user, as the app of that user would
     *
     * @Given :username unlocks the board of the mini app :name
     * @param string $username
     * @param string $name the name of the activity
     */
    public function user_unlocks_board(string $username, string $name): void {
        $this->call_as($username, $name, 'lock', ['locked' => false]);
    }

    /**
     * Makes a call of the app as a user on the board of a mini app without group mode
     *
     * @param string $username
     * @param string $name the name of the activity
     * @param string $action
     * @param array $data
     */
    protected function call_as(string $username, string $name, string $action, array $data): void {
        global $DB;
        $user = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        $miniapp = $DB->get_record('miniapp', ['name' => $name], '*', MUST_EXIST);
        $cm = get_fast_modinfo($miniapp->course)->get_instances_of('miniapp')[$miniapp->id];
        self::set_user($user);
        try {
            $call = ['action' => $action, 'data' => $data];
            $response = \mod_miniapp\backend::create($miniapp)->handle_calls($cm, \mod_miniapp\constants::VIEW_STUDENT, [$call])[0];
        } finally {
            self::set_user();
        }
        if (isset($response['error'])) {
            throw new ExpectationException('The call "' . $action . '" failed: ' . $response['error'], $this->getSession());
        }
    }

    /**
     * Puts a file into a file input of the current frame, as if the user had chosen it
     *
     * @When I attach :filepath to the file input :field
     * @param string $filepath the path of the file from the Moodle root
     * @param string $field the label, id or name of the input
     */
    public function i_attach_file_to_input(string $filepath, string $field): void {
        global $CFG;
        $path = $CFG->dirroot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $filepath);
        if (!is_readable($path)) {
            throw new ExpectationException('The file "' . $filepath . '" does not exist.', $this->getSession());
        }
        $this->find_field($field)->attachFile($path);
    }
}
