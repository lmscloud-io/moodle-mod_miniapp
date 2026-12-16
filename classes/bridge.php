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

/**
 * Communication between the mini app in its frame and its backend
 *
 * The frame has no access to the Moodle session. The bridge script added to the app's document posts the
 * calls of the app to the page (amd/src/bridge.js), which sends them to the server with
 * mod_miniapp_call_backend, at most one request every constants::BRIDGE_INTERVAL ms.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bridge {
    /**
     * Adds the bridge script to the top of the app's document
     *
     * @param string $content HTML of the app
     * @param string $nonce random string of the page, that the page checks when the app connects
     * @return string
     */
    public static function inject(string $content, string $nonce): string {
        global $CFG;
        $url = parse_url($CFG->wwwroot);
        $origin = $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
        // The policy comes first, so that it covers everything the document loads.
        $script = (get_config('mod_miniapp', 'allowexternal') ? '' :
            '<meta http-equiv="Content-Security-Policy" content="' . s(self::get_policy()) . '">') .
            '<script data-origin="' . s($origin) . '" data-nonce="' . s($nonce) . '" data-colourmode="' .
            s(self::get_colour_mode()) . '">' . file_get_contents($CFG->dirroot . '/mod/miniapp/js/miniapp.js') . '</script>';

        // A script before the doctype would switch the document to quirks mode.
        if (preg_match('/^\s*<!doctype[^>]*>/i', $content, $matches)) {
            return $matches[0] . $script . substr($content, strlen($matches[0]));
        }
        return $script . $content;
    }

    /**
     * The content security policy of the app's document when the site does not allow external resources
     *
     * The app loads and requests only the files of the plugin, which file.php serves: the files of the activity, the
     * uploads and the user pictures. It talks to the page with messages, which the policy does not restrict. file.php
     * sends the same policy with the files, so that an HTML file that the app frames is under it too.
     *
     * @return string
     */
    public static function get_policy(): string {
        global $CFG;
        $files = $CFG->wwwroot . '/mod/miniapp/';
        return implode('; ', [
            "default-src 'none'",
            "script-src 'unsafe-inline' 'unsafe-eval' {$files}",
            "style-src 'unsafe-inline' {$files}",
            "img-src {$files} data: blob:",
            "media-src {$files} data: blob:",
            "font-src {$files} data:",
            "connect-src {$files} data: blob:",
            "frame-src {$files}",
            "form-action 'none'",
        ]);
    }

    /**
     * The colour mode that the page starts with: "light", "dark", or "auto" for the mode of the device
     *
     * Moodle has colour modes from 5.3, in themes based on Boost; the page is light everywhere else.
     *
     * @return string
     */
    public static function get_colour_mode(): string {
        $colourmode = '\theme_boost\colour_mode';
        if (class_exists($colourmode) && $colourmode::is_boost_theme() && $colourmode::is_enabled()) {
            return $colourmode::get_current_mode();
        }
        return 'light';
    }
}
