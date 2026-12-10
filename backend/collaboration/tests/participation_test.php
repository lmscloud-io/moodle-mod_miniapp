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

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\participation::class)]
/**
 * Tests for the counts and the rate limit in the submission's data
 *
 * @covers     \miniappbackend_collaboration\participation
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class participation_test extends \advanced_testcase {
    /**
     * The collections of the tests: two writes in 10 seconds in "chat", the default in "notes"
     *
     * @return config
     */
    protected static function config(): config {
        return config::parse('{"collections": [
            {"id": "chat", "fields": {}, "visible": [], "ratelimit": {"count": 2, "seconds": 10}},
            {"id": "notes", "fields": {}, "visible": []}]}');
    }

    /**
     * Writes are counted for each collection, with the times of the first and the last
     */
    public function test_counts(): void {
        $this->resetAfterTest();
        $config = self::config();
        $data = participation::check_and_count([], $config->get_collection('chat'), 100);
        $data = participation::check_and_count($data, $config->get_collection('notes'), 104);
        $data = participation::check_and_count($data, $config->get_collection('chat'), 105);
        $this->assertSame(['collections' => [
            'chat' => ['writes' => 2, 'hidden' => 0, 'first' => 100, 'last' => 105, 'recent' => [100, 105]],
            'notes' => ['writes' => 1, 'hidden' => 0, 'first' => 104, 'last' => 104, 'recent' => [104]],
        ]], $data);

        $data = participation::add_hidden($data, 'chat', 2);
        $data = participation::add_hidden($data, 'chat', -1);
        $this->assertSame(1, $data['collections']['chat']['hidden']);
        $data = participation::add_hidden($data, 'chat', -3);
        $this->assertSame(0, $data['collections']['chat']['hidden']);
        $data = participation::add_hidden($data, 'pages', 1);
        $this->assertSame(
            ['writes' => 0, 'hidden' => 1, 'first' => 0, 'last' => 0, 'recent' => []],
            $data['collections']['pages']
        );
    }

    /**
     * The rate limit refuses a write with the wait in the message, in the singular for one second, and lets it through
     * once the oldest write is old
     */
    public function test_rate_limit(): void {
        $this->resetAfterTest();
        $chat = self::config()->get_collection('chat');
        $data = participation::check_and_count([], $chat, 100);
        $data = participation::check_and_count($data, $chat, 105);
        try {
            participation::check_and_count($data, $chat, 108);
            $this->fail('The third write in 10 seconds must be refused');
        } catch (\moodle_exception $e) {
            $this->assertSame('ratelimited', $e->errorcode);
            $this->assertSame(get_string('ratelimited', 'miniappbackend_collaboration', 2), $e->getMessage());
        }
        try {
            participation::check_and_count($data, $chat, 109);
            $this->fail('The third write in 10 seconds must be refused');
        } catch (\moodle_exception $e) {
            $this->assertSame(get_string('ratelimitedone', 'miniappbackend_collaboration'), $e->getMessage());
        }
        $data = participation::check_and_count($data, $chat, 110);
        $this->assertSame(
            ['writes' => 3, 'hidden' => 0, 'first' => 100, 'last' => 110, 'recent' => [105, 110]],
            $data['collections']['chat']
        );
    }
}
