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

namespace mod_miniapp;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\bridge::class)]
/**
 * Tests for the bridge script added to the app's document
 *
 * @covers     \mod_miniapp\bridge
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class bridge_test extends \advanced_testcase {
    /**
     * The script goes after the doctype, or at the top of a document without it
     */
    public function test_inject(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->wwwroot = 'https://example.com:8080/moodle';
        set_config('allowexternal', 1, 'mod_miniapp');
        $script = '<script data-origin="https://example.com:8080" data-nonce="abc" data-colourmode="light">';

        $content = bridge::inject("<!DOCTYPE html>\n<html><body>App</body></html>", 'abc');
        $this->assertStringStartsWith('<!DOCTYPE html>' . $script, $content);
        $this->assertStringContainsString('window.miniapp', $content);
        $this->assertStringEndsWith("</script>\n<html><body>App</body></html>", $content);

        $content = bridge::inject('<p>App</p>', 'abc');
        $this->assertStringStartsWith($script, $content);
        $this->assertStringEndsWith('</script><p>App</p>', $content);
    }

    /**
     * Unless the site allows external resources, a content security policy goes before the script, and the app loads
     * and requests only the files of the plugin
     */
    public function test_policy(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->wwwroot = 'https://example.com:8080/moodle';
        $policy = bridge::get_policy();
        $this->assertStringStartsWith("default-src 'none'; ", $policy);
        $this->assertStringContainsString('; connect-src https://example.com:8080/moodle/mod/miniapp/ data: blob:; ', $policy);
        $this->assertStringEndsWith("; form-action 'none'", $policy);

        $meta = '<meta http-equiv="Content-Security-Policy" content="' . s($policy) . '"><script ';
        $content = bridge::inject("<!DOCTYPE html>\n<html><body>App</body></html>", 'abc');
        $this->assertStringStartsWith('<!DOCTYPE html>' . $meta, $content);
        $this->assertStringStartsWith($meta, bridge::inject('<p>App</p>', 'abc'));

        set_config('allowexternal', 1, 'mod_miniapp');
        $this->assertStringStartsWith('<script ', bridge::inject('<p>App</p>', 'abc'));
    }

    /**
     * The app starts in the colour mode of the page: light without colour modes, otherwise the mode of the user
     */
    public function test_colour_mode(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertStringContainsString(' data-colourmode="light">', bridge::inject('<p>App</p>', 'abc'));
        if (!class_exists('\theme_boost\colour_mode')) {
            return;
        }

        set_config('enablecolourmodes', 1, 'theme_boost');
        set_user_preference('theme_boost_colourmode', 'dark');
        $this->assertStringContainsString(' data-colourmode="dark">', bridge::inject('<p>App</p>', 'abc'));
        set_user_preference('theme_boost_colourmode', 'auto');
        $this->assertStringContainsString(' data-colourmode="auto">', bridge::inject('<p>App</p>', 'abc'));
    }
}
