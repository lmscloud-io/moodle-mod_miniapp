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

use mod_miniapp\board_change;
use mod_miniapp\boards;
use mod_miniapp\constants;

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\items::class)]
/**
 * Tests for the values, keys and export of items
 *
 * @covers     \miniappbackend_collaboration\items
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class items_test extends \advanced_testcase {
    /**
     * A collection with one field
     *
     * @param array $field definition of the field "f"
     * @param array $changes other keys of the collection
     * @return \stdClass the collection with its defaults
     */
    protected static function collection(array $field, array $changes = []): \stdClass {
        $json = json_encode(['collections' => [['id' => 'c', 'fields' => ['f' => $field, 'g' => ['type' => 'bool']],
            'visible' => ['f', 'g']] + $changes]]);
        return config::parse($json)->get_collection('c');
    }

    /**
     * Values of each type, and what clean_values() makes of them
     *
     * @return array[] definition of the field, the value, and the stored value or the message of the refusal
     */
    public static function values_provider(): array {
        $field = fn(string $error) => 'Field "f": ' . $error;
        $notags = 'The text cannot contain HTML tags. If you mean "<", put a space after it.';
        return [
            'text' => [['type' => 'text', 'limit' => 5], 'a < b', 'a < b'],
            'text with a tag' => [['type' => 'text'], 'a <b>bold</b>', $notags],
            'text too long' => [['type' => 'text', 'limit' => 5], 'abcdef', 'The text can have at most 5 characters.'],
            'text not a string' => [['type' => 'text'], 5, $field('expected a string')],
            'blank text' => [['type' => 'text'], '  ', null],
            'html' => [['type' => 'html'], '<p>Hi<script>alert(1)</script></p>', '<p>Hi</p>'],
            'rawtext' => [['type' => 'rawtext'], '<b>x</b>', '<b>x</b>'],
            'int' => [['type' => 'int', 'min' => 0, 'max' => 63], 63, 63],
            'int with a fraction' => [['type' => 'int'], 3.5, $field('expected a whole number')],
            'int as a string' => [['type' => 'int'], '3', $field('expected a whole number')],
            'int below min' => [['type' => 'int', 'min' => 0], -1, 'The number must be at least 0.'],
            'int above max' => [['type' => 'int', 'max' => 63], 64, 'The number must be at most 63.'],
            'number' => [['type' => 'number', 'min' => 0], 2.5, 2.5],
            'number as a string' => [['type' => 'number'], '2.5', $field('expected a number')],
            'bool' => [['type' => 'bool'], false, false],
            'bool as a number' => [['type' => 'bool'], 1, $field('expected true or false')],
            'choice' => [['type' => 'choice', 'options' => ['red', 'blue']], 'blue', 'blue'],
            'choice not an option' => [['type' => 'choice', 'options' => ['red', 'blue']], 'pink',
                $field('expected one of: red, blue')],
            'null removes the value' => [['type' => 'int'], null, null],
            'files' => [['type' => 'file', 'accept' => ['*'], 'maxfiles' => 2],
                [['filename' => 'a.txt', 'url' => 'kept'], ['filename' => 'b.txt', 'draftid' => 5]],
                [['filename' => 'a.txt'], ['filename' => 'b.txt', 'draftid' => 5]]],
            'no files' => [['type' => 'file', 'accept' => ['*']], [], null],
            'too many files' => [['type' => 'file', 'accept' => ['*']], [['filename' => 'a'], ['filename' => 'b']],
                'There are too many files: the limit is 1.'],
            'not files' => [['type' => 'file', 'accept' => ['*']], 'a.txt', $field('expected a list of files')],
        ];
    }

    /**
     * Each value is checked against its field
     *
     * @param array $field
     * @param mixed $value
     * @param mixed $expected the stored value, or the message of the refusal
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('values_provider')]
    public function test_clean_values(array $field, mixed $value, mixed $expected): void {
        $this->resetAfterTest();
        $collection = self::collection($field);
        try {
            $values = items::clean_values($collection, ['f' => $value, 'g' => true], false);
        } catch (\moodle_exception $e) {
            $this->assertSame($expected, $e->getMessage());
            return;
        }
        $this->assertSame(['f' => $expected, 'g' => true], $values);
    }

    /**
     * Unknown fields are refused; key fields are needed unless the write is partial
     */
    public function test_clean_values_fields(): void {
        $this->resetAfterTest();
        $collection = self::collection(['type' => 'text'], ['key' => ['f']]);
        $this->assertSame(['g' => true], items::clean_values($collection, ['g' => true], true));
        $this->assertSame([], items::clean_values($collection, [], true));
        $refusals = [
            'Unknown field "h".' => [['f' => 'a', 'h' => 1], true],
            'Field "f" is a key field and needs a value.' => [['g' => true], false],
            'Field "f" is a key field and needs a value. ' => [['f' => ' '], true],
        ];
        foreach ($refusals as $message => [$values, $partial]) {
            try {
                items::clean_values($collection, $values, $partial);
                $this->fail('Refused: ' . $message);
            } catch (\moodle_exception $e) {
                $this->assertSame(trim($message), $e->getMessage());
            }
        }
        // Key fields are trimmed.
        $this->assertSame(['f' => 'Home'], items::clean_values($collection, ['f' => ' Home '], false));
    }

    /**
     * Keys are exact after trimming; a collection without a key gives a new key to each item
     */
    public function test_get_itemkey(): void {
        $this->resetAfterTest();
        $collection = self::collection(['type' => 'text'], ['key' => ['f']]);
        $key = fn(string $title) => items::get_itemkey($collection, items::clean_values($collection, ['f' => $title], false));
        $this->assertNotSame($key('Home'), $key('home'));
        $this->assertSame($key('Home'), $key(' Home '));
        $this->assertSame(40, strlen($key('Home')));

        $pixels = config::parse('{"collections": [{"id": "p", "key": ["x", "y"], "fields": {"x": {"type": "int"},
            "y": {"type": "int"}}, "visible": []}]}')->get_collection('p');
        $this->assertNotSame(
            items::get_itemkey($pixels, ['x' => 1, 'y' => 12]),
            items::get_itemkey($pixels, ['x' => 11, 'y' => 2])
        );

        $notes = self::collection(['type' => 'text']);
        $this->assertNotSame(items::get_itemkey($notes, ['f' => 'a']), items::get_itemkey($notes, ['f' => 'a']));
    }

    /**
     * What students and teachers read of an item: id, seq, values and what "visible" lists; and the markers of deleted
     * and hidden items
     */
    public function test_export(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student1 = $this->getDataGenerator()->create_and_enrol($course, 'student', ['firstname' => 'Ann', 'lastname' => 'A']);
        $student2 = $this->getDataGenerator()->create_and_enrol($course, 'student', ['firstname' => 'Bob', 'lastname' => 'B']);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $fields = '"fields": {"x": {"type": "int"}, "colour": {"type": "text"}, "secret": {"type": "text"}}';
        $config = '{"collections": [
            {"id": "pixels", "key": ["x"], "edit": "any", ' . $fields . ',
             "visible": ["x", "colour", "creator", "mine", "timecreated", "timemodified"]},
            {"id": "plain", ' . $fields . ', "visible": ["x"]}]}';
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'backend' => 'collaboration',
            'backendconfig' => $config]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $collection = config::parse($config)->get_collection('pixels');
        $plaincollection = config::parse($config)->get_collection('plain');
        $save = fn(string $collection, string $colour, int $userid) => boards::change($cm, 0, fn(board_change $change) =>
            $change->save_item($collection, 'k', ['x' => 1, 'colour' => $colour, 'secret' => 's'], $userid));

        $save('pixels', 'red', $student1->id);
        $item = $save('pixels', 'blue', $student2->id);
        $plain = $save('plain', 'red', $student1->id);
        $this->setUser($student1);
        $access = new access($cm, 0);
        $expected = [
            'id' => (int)$item->id,
            'seq' => 2,
            'values' => (object)['x' => 1, 'colour' => 'blue'],
            'creator' => ['id' => (int)$student1->id, 'name' => 'Ann A'],
            'mine' => true,
            'timecreated' => (int)$item->timecreated,
            'timemodified' => (int)$item->timemodified,
        ];
        $this->assertEquals($expected, items::export($cm, $access, $collection, $item));
        $this->assertEquals(
            ['id' => (int)$item->id, 'seq' => 2, 'values' => (object)['colour' => 'blue'], 'mine' => true],
            items::export($cm, $access, $collection, $item, ['colour', 'secret', 'mine'])
        );
        // Without them in "visible", an item has its id, its number and its values only.
        $this->assertEquals(
            ['id' => (int)$plain->id, 'seq' => 3, 'values' => (object)['x' => 1]],
            items::export($cm, $access, $plaincollection, $plain)
        );
        $this->setUser($student2);
        $this->assertFalse(items::export($cm, new access($cm, 0), $collection, $item)['mine']);

        // The teacher reads every field, the author and the creator, and what "visible" lists.
        $this->setUser($teacher);
        $access = new access($cm, 0);
        $export = items::export($cm, $access, $collection, $item);
        $this->assertEquals((object)['x' => 1, 'colour' => 'blue', 'secret' => 's'], $export['values']);
        $this->assertSame(['id' => (int)$student2->id, 'name' => 'Bob B'], $export['author']);
        $this->assertFalse($export['mine']);
        $this->assertEquals(
            ['id', 'seq', 'values', 'author', 'creator'],
            array_keys(items::export($cm, $access, $plaincollection, $plain))
        );

        // A hidden item: a marker for students; for the teacher its values, who hid it and when.
        $hidden = boards::change($cm, 0, fn(board_change $change) =>
            $change->set_state($item, constants::ITEM_HIDDEN, $teacher->id));
        $export = items::export($cm, $access, $collection, $hidden);
        $this->assertSame([true, true, 's'], [$export['deleted'], $export['hidden'], $export['values']->secret]);
        $this->assertSame(['id' => (int)$teacher->id, 'name' => fullname($teacher)], $export['stateuser']);
        $this->assertSame((int)$hidden->timestate, $export['timestate']);
        $this->setUser($student1);
        $this->assertSame(
            ['id' => (int)$item->id, 'seq' => 4, 'deleted' => true, 'hidden' => true],
            items::export($cm, new access($cm, 0), $collection, $hidden)
        );

        // After the privacy deletion of the users, the item has no creator and is nobody's.
        $DB->set_field('miniapp_item', 'creatorid', 0, ['id' => $item->id]);
        $item = $DB->get_record('miniapp_item', ['id' => $item->id]);
        $item->state = constants::ITEM_ACTIVE;
        $export = items::export($cm, new access($cm, 0), $collection, $item);
        $this->assertArrayNotHasKey('creator', $export);
        $this->assertFalse($export['mine']);
    }
}
