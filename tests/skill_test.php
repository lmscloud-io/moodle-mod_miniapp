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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\skill::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\backend::class)]
/**
 * Tests for the skill that teachers download from the activity form
 *
 * @covers     \mod_miniapp\skill
 * @covers     \mod_miniapp\backend
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class skill_test extends \advanced_testcase {
    /**
     * The template is filled in with the defaults and the installed backends with their instructions
     */
    public function test_get_markdown(): void {
        $markdown = skill::get_markdown();
        $this->assertStringNotContainsString('{{', $markdown);
        $this->assertStringContainsString('(a number with px, % or vw, 100% by default)', $markdown);
        // The colour mode reaches the app only where Moodle has colour modes, from 5.3.
        if (class_exists('\theme_boost\colour_mode')) {
            $this->assertStringContainsString('data-colourmode', $markdown);
        } else {
            $this->assertStringNotContainsString('data-colourmode', $markdown);
        }
        $this->assertStringContainsString(
            "### Questionnaire\n\n" . \miniappbackend_questionnaire\backend::get_instructions(),
            $markdown
        );
    }

    /**
     * The skill tells the assistant whether the site allows external resources
     */
    public function test_external_resources(): void {
        $this->resetAfterTest();
        $markdown = skill::get_markdown();
        $this->assertStringContainsString('This site blocks everything that the app loads from other servers', $markdown);
        $this->assertStringContainsString('<script src="@@PLUGINFILE@@/name.js">', $markdown);
        $this->assertStringNotContainsString('absolute URL', $markdown);

        set_config('allowexternal', 1, 'mod_miniapp');
        $markdown = skill::get_markdown();
        $this->assertStringNotContainsString('{{', $markdown);
        $this->assertStringContainsString('or load them from absolute URLs or from the files of the activity.', $markdown);
        $this->assertStringContainsString('<script src="@@PLUGINFILE@@/name.js">', $markdown);
        $this->assertStringContainsString('Use images from the files of the activity or by absolute URL,', $markdown);
        $this->assertStringNotContainsString('This site blocks', $markdown);
    }

    /**
     * Both skills tell the same about the grades that teachers give, and the downloaded skill has the shared text of
     * the call "setgrades"
     */
    public function test_grade_release(): void {
        global $CFG;
        $markdown = skill::get_markdown();
        $json = json_decode(file_get_contents($CFG->dirroot . '/mod/miniapp/skills/mod_miniapp_building.json'), true);
        $this->assertNotNull($json);
        $sentences = [
            'A grade that a teacher gives in the teacher view meets "Receive a grade" only once it is released',
            'Every grader can read and change graderdata and studentdata through the JavaScript of the page',
            'The gradebook has the last word',
        ];
        foreach ($sentences as $sentence) {
            // The Markdown marks the names with backticks, which the instructions of the JSON skill do not have.
            $this->assertStringContainsString($sentence, str_replace("\x60", '', $markdown));
            $this->assertStringContainsString($sentence, $json['instructions']);
        }
        $this->assertStringContainsString(grades::get_instructions(), $markdown);
        // The import is described with its web service, for whoever imports, not for writing an app.
        $this->assertStringNotContainsString('import_submissions', $markdown);
    }

    /**
     * Both skills describe window.miniapp in the same words: the section "Talking to the backend" of the downloaded
     * skill, without its Markdown, is the same text in the skill of the AI agent, and it lists every error code
     */
    public function test_backend_section(): void {
        global $CFG;
        $markdown = skill::get_markdown();
        $start = strpos($markdown, '## Talking to the backend');
        $section = substr($markdown, $start, strpos($markdown, "\n## Backends", $start) - $start);
        $section = preg_replace('/^#+ (.+)\n\n/m', '$1: ', str_replace("\x60", '', $section));
        $section = trim(preg_replace('/\n{2,}/', "\n", $section));

        $json = json_decode(file_get_contents($CFG->dirroot . '/mod/miniapp/skills/mod_miniapp_building.json'), true);
        $instructions = $json['instructions'];
        $start = strpos($instructions, 'Talking to the backend: ');
        $this->assertSame($section, substr($instructions, $start, strpos($instructions, "\n\n", $start) - $start));

        $codes = (new \ReflectionClass(error_codes::class))->getConstants(\ReflectionClassConstant::IS_PUBLIC);
        foreach ($codes as $code) {
            $this->assertStringContainsString("\n| {$code} | ", $section);
        }
    }

    /**
     * The instructions of the Collaboration backend are in the skill also without tool_realtime, and they have the
     * shared text of the call "setgrades"
     */
    public function test_collaboration_instructions(): void {
        $this->resetAfterTest();
        $heading = "### Collaboration\n\n";
        $classname = \miniappbackend_collaboration\backend::class;
        set_config('enabled', '', 'tool_realtime');
        $instructions = $classname::get_instructions();
        $this->assertStringContainsString($heading . $instructions, skill::get_markdown());
        $this->assertStringContainsString(grades::get_instructions(), $instructions);
        $this->assertStringContainsString('miniapp.on("changes"', $instructions);
        $text = preg_replace(['/\s+/', '/\x60/'], [' ', ''], $instructions);
        $this->assertStringContainsString('With visible groups they still read the board of the group selected above the '
            . 'frame, where noboard is false: show it read-only.', $text);
        $this->assertStringContainsString('The filters from and to need "time" among what the user reads of the log, and '
            . 'an author other than the user needs "author".', $text);
    }

    /**
     * Each installed backend is listed with the instructions of its class
     */
    public function test_get_installed_backends_instructions(): void {
        $backends = array_column(backend::get_installed_backends_instructions(), null, 'name');
        $this->assertSame('Questionnaire', $backends['questionnaire']['displayname']);
        $this->assertSame(
            \miniappbackend_questionnaire\backend::get_instructions(),
            $backends['questionnaire']['instructions']
        );
        $this->assertSame('', backend::get_instructions());
    }
}
