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
 * The skill for AI assistants that teachers download from the activity form
 *
 * It is the template skills/mod_miniapp_building.md with the backends available on the site. Its instructions
 * follow the skill for the AI agent, skills/mod_miniapp_building.json: a change to one usually belongs in both.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class skill {
    /** @var string Name of the downloaded file */
    public const FILENAME = 'miniapp-skill.md';

    /**
     * The skill in Markdown
     *
     * @return string
     */
    public static function get_markdown(): string {
        global $CFG;
        $template = file_get_contents($CFG->dirroot . '/mod/miniapp/skills/mod_miniapp_building.md');
        $sections = [
            // The app gets the colour mode only where Moodle has colour modes, from 5.3.
            'colourmode' => class_exists('\\theme_boost\\colour_mode'),
            'external' => (bool)get_config('mod_miniapp', 'allowexternal'),
        ];
        // A section {{#name}}...{{/name}} stays when its condition is true, an inverted one {{^name}}...{{/name}} when
        // it is false.
        $template = preg_replace_callback(
            '/\{\{([#^])(\w+)\}\}(.*?)\{\{\/\2\}\}/s',
            fn($matches) => ($matches[1] === '#') === $sections[$matches[2]] ? $matches[3] : '',
            $template
        );
        return strtr($template, [
            '{{backends}}' => self::get_backends_markdown(),
            '{{defaultwidth}}' => constants::DEFAULT_WIDTH,
        ]);
    }

    /**
     * The section of the skill that lists the available backends with their instructions
     *
     * @return string
     */
    protected static function get_backends_markdown(): string {
        $sections = [];
        foreach (backend::get_installed_backends_instructions() as $backend) {
            $sections[] = '### ' . $backend['displayname'] . "\n\n" .
                ($backend['instructions'] !== '' ? $backend['instructions'] : 'This backend has no instructions.');
        }
        return $sections ? implode("\n\n", $sections) : 'None.';
    }
}
