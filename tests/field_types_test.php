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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\field_types::class)]
/**
 * Tests for the text and file fields that the backends share
 *
 * @covers     \mod_miniapp\field_types
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class field_types_test extends \advanced_testcase {
    /**
     * A text value must be a string within the limit, and plain text has no tags
     */
    public function test_check_text(): void {
        $this->assertSame('expected a string', field_types::check_text('text', 5, null));
        $this->assertSame('expected a string', field_types::check_text('rawtext', null, 10));
        $refused = function (string $type, string $value, ?int $limit): string {
            try {
                field_types::check_text($type, $value, $limit);
            } catch (\moodle_exception $e) {
                return $e->getMessage();
            }
            $this->fail('The text must be refused: ' . $value);
        };
        $this->assertSame('The text can have at most 5 characters.', $refused('rawtext', 'abcdef', 5));
        $this->assertSame(
            'The text cannot contain HTML tags. If you mean "<", put a space after it.',
            $refused('text', 'a <b>', null)
        );
        $this->assertSame(get_string('valuetexttags', 'mod_miniapp'), $refused('text', 'a </b', 10));

        $this->assertNull(field_types::check_text('text', 'a < b', 10));
        $this->assertNull(field_types::check_text('text', 'ééééé', 5));
        $this->assertNull(field_types::check_text('html', '<b>x</b>', 10));
        $this->assertNull(field_types::check_text('rawtext', '<b>x</b>', 10));
        $this->assertNull(field_types::check_text('html', str_repeat('a', 20000), null));
    }

    /**
     * Html is cleaned, and a value without content becomes null
     */
    public function test_clean_text(): void {
        $html = field_types::clean_text('html', '<p>a</p><script>alert(1)</script>');
        $this->assertStringContainsString('<p>a</p>', $html);
        $this->assertStringNotContainsString('script', $html);
        $this->assertStringContainsString('<img', field_types::clean_text('html', '<img src="x" alt="">'));

        $this->assertNull(field_types::clean_text('text', '  '));
        $this->assertNull(field_types::clean_text('html', '<p></p>'));
        $this->assertNull(field_types::clean_text('html', '<p>&nbsp;</p>'));
        $this->assertNull(field_types::clean_text('rawtext', ''));

        $this->assertSame(' a ', field_types::clean_text('text', ' a '));
        $this->assertSame('  ', field_types::clean_text('rawtext', '  '));
        $this->assertSame('<b>x</b>', field_types::clean_text('rawtext', '<b>x</b>'));

        // A placeholder written with entities is removed once the cleaning has decoded them. Whether the cleaning
        // decodes a named entity such as &commat; depends on the version of libxml.
        $texts = ['&#64;&#64;FILEURL&#64;&#64;', '&commat;&commat;FILEURL&#x40;&#x40;', '&#64;&#64;PLUGINFILE&#64;&#64;'];
        foreach ($texts as $text) {
            $html = field_types::clean_text('html', '<img src="https://other.example/?' . $text . '" alt=""><p>' . $text . '</p>');
            $this->assertStringContainsString('<img src="https://other.example/?', $html);
            $this->assertStringNotContainsString(constants::FILE_URL_PLACEHOLDER, $html);
            $this->assertStringNotContainsString(constants::FILES_PLACEHOLDER, $html);
        }
    }

    /**
     * The plain text of html: tags as spaces between blocks, entities decoded, and no placeholder that they spell
     */
    public function test_get_plain_text(): void {
        $this->assertSame('a < b', field_types::get_plain_text('<p>a &lt; b</p>'));
        $this->assertSame('Pa ris', field_types::get_plain_text('<div>Pa</div><div>ris</div>'));
        $this->assertSame('one two', field_types::get_plain_text('<i>one</i> <b>two</b>'));
        $this->assertSame('boldly', field_types::get_plain_text('<b>bold</b>ly'));
        $this->assertSame('a ?k= b', field_types::get_plain_text('a ?k=@@PLUGIN<b>F</b>ILE@@ b'));
        $this->assertSame('x/f', field_types::get_plain_text('x@@FILE&#85;RL@@/f'));
    }

    /**
     * A file field needs known types in "accept", and may limit the number and the size of its files
     */
    public function test_check_file_definition(): void {
        $this->assertNull(field_types::check_file_definition((object)['accept' => ['web_image', '.webm']]));
        $this->assertNull(field_types::check_file_definition((object)['accept' => ['*'], 'maxfiles' => 20,
            'maxbytes' => 1000]));

        $accept = '"accept" must be a list of file types';
        $this->assertStringStartsWith($accept, field_types::check_file_definition((object)[]));
        $this->assertStringStartsWith($accept, field_types::check_file_definition((object)['accept' => []]));
        $this->assertStringStartsWith($accept, field_types::check_file_definition((object)['accept' => 'web_image']));
        $this->assertStringStartsWith($accept, field_types::check_file_definition((object)['accept' => ['web_image', ' ']]));
        $this->assertStringContainsString('nosuchtype', field_types::check_file_definition((object)['accept' => ['nosuchtype']]));
        $maxfiles = '"maxfiles" must be a whole number from 1 to 20.';
        $this->assertSame($maxfiles, field_types::check_file_definition((object)['accept' => ['*'], 'maxfiles' => 21]));
        $this->assertSame($maxfiles, field_types::check_file_definition((object)['accept' => ['*'], 'maxfiles' => 0]));
        $maxbytes = '"maxbytes" must be a whole number of bytes, greater than 0.';
        $this->assertSame($maxbytes, field_types::check_file_definition((object)['accept' => ['*'], 'maxbytes' => 0]));
        $this->assertSame($maxbytes, field_types::check_file_definition((object)['accept' => ['*'], 'maxbytes' => '1000']));
    }

    /**
     * The accepted extensions, the number of files and the size limit of a file field
     */
    public function test_file_limits(): void {
        $photo = (object)['accept' => ['web_image'], 'maxbytes' => 1000];
        $this->assertStringContainsString('.jpg', field_types::get_accept($photo));
        $this->assertStringNotContainsString('.mp3', field_types::get_accept($photo));
        $this->assertSame('', field_types::get_accept((object)['accept' => ['*']]));
        $this->assertSame(1, field_types::get_maxfiles($photo));
        $this->assertSame(3, field_types::get_maxfiles((object)['accept' => ['*'], 'maxfiles' => 3]));
        $this->assertSame(1000, field_types::get_maxbytes($photo, 5000));
        $this->assertSame(500, field_types::get_maxbytes($photo, 500));
        $this->assertSame(1000, field_types::get_maxbytes($photo, 0));
        $this->assertSame(5000, field_types::get_maxbytes((object)['accept' => ['*']], 5000));
    }

    /**
     * A list of files: uploads with their draftid, kept files by name, each kept file once
     */
    public function test_parse_files(): void {
        $this->assertSame(
            [['filename' => 'a.jpg', 'draftid' => 5], ['filename' => 'b.jpg']],
            field_types::parse_files([['filename' => 'a.jpg', 'draftid' => 5, 'url' => 'ignored'], ['filename' => 'b.jpg']])
        );
        $this->assertSame(
            [['filename' => 'b.jpg']],
            field_types::parse_files([['filename' => 'b.jpg'], ['filename' => 'b.jpg', 'filesize' => 4]])
        );
        $this->assertSame(
            [['filename' => 'b.jpg', 'draftid' => 5], ['filename' => 'b.jpg']],
            field_types::parse_files([['filename' => 'b.jpg', 'draftid' => 5], ['filename' => 'b.jpg'], ['filename' => 'b.jpg']])
        );
        $this->assertSame([], field_types::parse_files([]));

        $this->assertNull(field_types::parse_files('a.jpg'));
        $this->assertNull(field_types::parse_files(['a' => ['filename' => 'a.jpg']]));
        $this->assertNull(field_types::parse_files([['draftid' => 5]]));
        $this->assertNull(field_types::parse_files([['filename' => '']]));
        $this->assertNull(field_types::parse_files([['filename' => 'a.jpg', 'draftid' => '5']]));
        $this->assertNull(field_types::parse_files(['a.jpg']));
    }

    /**
     * An upload must be a draft of the current user, uploaded in the activity unless it is for an import, of an accepted
     * type, within the size limit
     */
    public function test_check_draft(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->setUser($other);
        $otherdraft = self::create_draft('cat.jpg', 'meow');
        $this->setUser($user);
        $cat = self::create_draft('cat.jpg', 'meow');
        $exe = self::create_draft('cat.exe', 'meow');
        $image = (object)['accept' => ['image']];
        $check = function (\stdClass $field, array $file, int $limit, ?\cm_info $cm = null): ?string {
            try {
                field_types::check_draft($field, $file, $limit, $cm);
            } catch (\moodle_exception $e) {
                return $e->getMessage();
            }
            return null;
        };

        $this->assertNull($check($image, ['filename' => 'cat.jpg', 'draftid' => $cat], 0));
        $this->assertNull($check((object)['accept' => ['*']], ['filename' => 'cat.exe', 'draftid' => $exe], 0));

        $this->assertSame(
            'The file "cat.jpg" was not found. Upload it again.',
            $check($image, ['filename' => 'cat.jpg', 'draftid' => $otherdraft], 0)
        );
        $this->assertSame(
            get_string('valuefilenotfound', 'mod_miniapp', 'dog.jpg'),
            $check($image, ['filename' => 'dog.jpg', 'draftid' => $cat], 0)
        );
        $this->assertSame(
            get_string('valuefiletype', 'mod_miniapp', 'cat.exe'),
            $check($image, ['filename' => 'cat.exe', 'draftid' => $exe], 0)
        );
        $this->assertSame(
            get_string('valuefiletoolarge', 'mod_miniapp', ['filename' => 'cat.jpg', 'limit' => display_size(3)]),
            $check((object)['accept' => ['image'], 'maxbytes' => 3], ['filename' => 'cat.jpg',
                'draftid' => $cat], 0)
        );
        $this->assertSame(
            get_string('valuefiletoolarge', 'mod_miniapp', ['filename' => 'cat.jpg', 'limit' => display_size(2)]),
            $check($image, ['filename' => 'cat.jpg', 'draftid' => $cat], 2)
        );

        // A draft that the app sends must have been uploaded in its activity.
        $course = $this->getDataGenerator()->create_course();
        $cms = [];
        foreach ([0, 1] as $i) {
            $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
            $cms[$i] = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        }
        $notfound = get_string('valuefilenotfound', 'mod_miniapp', 'cat.jpg');
        $this->assertSame($notfound, $check($image, ['filename' => 'cat.jpg', 'draftid' => $cat], 0, $cms[0]));
        $uploaded = self::create_draft('cat.jpg', 'meow', 'mod_miniapp/' . $cms[0]->id);
        $this->assertNull($check($image, ['filename' => 'cat.jpg', 'draftid' => $uploaded], 0, $cms[0]));
        $this->assertSame($notfound, $check($image, ['filename' => 'cat.jpg', 'draftid' => $uploaded], 0, $cms[1]));
    }

    /**
     * Creates a file in a new draft area of the current user
     *
     * @param string $filename
     * @param string $content
     * @param string|null $source
     * @return int the draft item id
     */
    private static function create_draft(string $filename, string $content, ?string $source = null): int {
        global $USER;
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => $filename,
            'source' => $source,
        ], $content);
        return $draftid;
    }
}
