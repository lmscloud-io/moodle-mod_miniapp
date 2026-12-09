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

use mod_miniapp\constants;

/**
 * Calls of the app in the tests, for a test case with the properties $cm and $backend, in the view $view
 *
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait board_calls {
    /** @var string the view that makes the calls */
    protected string $view = constants::VIEW_STUDENT;

    /**
     * Makes calls in one request as the current user
     *
     * @param array[] $calls each [action, data]
     * @param int $groupid the group of the page
     * @param backend|null $backend
     * @return array[] the results of handle_calls()
     */
    protected function calls(array $calls, int $groupid = 0, ?backend $backend = null): array {
        $calls = array_map(fn($call) => ['action' => $call[0], 'data' => $call[1]], $calls);
        return ($backend ?? $this->backend)->handle_calls($this->cm, $this->view, $calls, $groupid);
    }

    /**
     * The result of a call that must succeed, as the app receives it
     *
     * @param string $action
     * @param array $data
     * @param int $groupid
     * @return mixed
     */
    protected function ok(string $action, array $data, int $groupid = 0): mixed {
        $response = $this->calls([[$action, $data]], $groupid)[0];
        $this->assertArrayHasKey('result', $response, $response['error'] ?? '');
        return json_decode(json_encode($response['result']), true);
    }

    /**
     * The message of a call that must fail
     *
     * @param string $action
     * @param array $data
     * @param int $groupid
     * @return string
     */
    protected function refused(string $action, array $data, int $groupid = 0): string {
        $response = $this->calls([[$action, $data]], $groupid)[0];
        $this->assertArrayHasKey('error', $response);
        return $response['error'];
    }

    /**
     * A string of the backend
     *
     * @param string $identifier
     * @param mixed $a
     * @return string
     */
    protected static function str(string $identifier, mixed $a = null): string {
        return get_string($identifier, 'miniappbackend_collaboration', $a);
    }
}
