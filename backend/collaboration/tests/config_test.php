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

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\config::class)]
/**
 * Tests for the configuration of the collaboration backend
 *
 * @covers     \miniappbackend_collaboration\config
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class config_test extends \advanced_testcase {
    /**
     * The three examples of the design, each with its collections as parse() fills them in
     *
     * @return array[]
     */
    public static function examples_provider(): array {
        $text = fn(int $limit, string $type = 'text') => (object)['type' => $type, 'limit' => $limit];
        $chat = '{"collections": [
          {"id": "messages",
           "fields": {"text": {"type": "text", "limit": 500}},
           "write": ["participants", "contributors"],
           "ratelimit": {"count": 5, "seconds": 10},
           "visible": ["text", "author"]}
        ]}';
        $pixelsandwiki = '{"collections": [
          {"id": "pixels", "key": ["x", "y"],
           "fields": {"x": {"type": "int", "min": 0, "max": 63}, "y": {"type": "int", "min": 0, "max": 63},
                      "colour": {"type": "choice", "options": ["red", "blue", "green"]}},
           "write": ["participants"], "edit": "any",
           "ratelimit": {"count": 1, "seconds": 10},
           "maxitems": 4096, "preload": 4096,
           "visible": ["x", "y", "colour"],
           "log": {"store": ["action", "time"]}},
          {"id": "pages", "key": ["title"],
           "fields": {"title": {"type": "text", "limit": 100}, "content": {"type": "html", "limit": 20000}},
           "write": ["participants", "contributors"], "edit": "any",
           "ratelimit": {"count": 6, "seconds": 60},
           "preloadfields": ["title"],
           "visible": ["title", "content", "author"],
           "log": {"store": ["key", "content", "action", "time"], "visible": ["key", "content", "time", "author"]}}
        ]}';
        $kanban = '{"collections": [
          {"id": "cards",
           "fields": {"title": {"type": "text", "limit": 200},
                      "status": {"type": "choice", "options": ["open", "inprogress", "inreview", "done"]},
                      "position": {"type": "number"}},
           "write": ["participants", "contributors"], "edit": "any",
           "ratelimit": {"count": 30, "seconds": 60},
           "visible": ["title", "status", "position", "creator"]}
        ]}';
        return [
            'chat' => [$chat, [
                'messages' => (object)[
                    'id' => 'messages',
                    'fields' => ['text' => $text(500)],
                    'key' => null,
                    'write' => ['participants', 'contributors'],
                    'edit' => 'own',
                    'delete' => 'own',
                    'ratelimit' => (object)['count' => 5, 'seconds' => 10],
                    'maxitems' => 1000,
                    'visible' => ['text', 'author'],
                    'preload' => 200,
                    'preloadfields' => ['text', 'author'],
                    'log' => null,
                ],
            ]],
            'pixels and wiki' => [$pixelsandwiki, [
                'pixels' => (object)[
                    'id' => 'pixels',
                    'fields' => [
                        'x' => (object)['type' => 'int', 'min' => 0, 'max' => 63],
                        'y' => (object)['type' => 'int', 'min' => 0, 'max' => 63],
                        'colour' => (object)['type' => 'choice', 'options' => ['red', 'blue', 'green']],
                    ],
                    'key' => ['x', 'y'],
                    'write' => ['participants'],
                    'edit' => 'any',
                    'delete' => 'own',
                    'ratelimit' => (object)['count' => 1, 'seconds' => 10],
                    'maxitems' => 4096,
                    'visible' => ['x', 'y', 'colour'],
                    'preload' => 4096,
                    'preloadfields' => ['x', 'y', 'colour'],
                    'log' => (object)['store' => ['action', 'time'], 'visible' => []],
                ],
                'pages' => (object)[
                    'id' => 'pages',
                    'fields' => ['title' => $text(100), 'content' => $text(20000, 'html')],
                    'key' => ['title'],
                    'write' => ['participants', 'contributors'],
                    'edit' => 'any',
                    'delete' => 'own',
                    'ratelimit' => (object)['count' => 6, 'seconds' => 60],
                    'maxitems' => 1000,
                    'visible' => ['title', 'content', 'author'],
                    'preload' => 200,
                    'preloadfields' => ['title'],
                    'log' => (object)[
                        'store' => ['key', 'content', 'action', 'time'],
                        'visible' => ['key', 'content', 'time', 'author'],
                    ],
                ],
            ]],
            'kanban' => [$kanban, [
                'cards' => (object)[
                    'id' => 'cards',
                    'fields' => [
                        'title' => $text(200),
                        'status' => (object)['type' => 'choice', 'options' => ['open', 'inprogress', 'inreview', 'done']],
                        'position' => (object)['type' => 'number'],
                    ],
                    'key' => null,
                    'write' => ['participants', 'contributors'],
                    'edit' => 'any',
                    'delete' => 'own',
                    'ratelimit' => (object)['count' => 30, 'seconds' => 60],
                    'maxitems' => 1000,
                    'visible' => ['title', 'status', 'position', 'creator'],
                    'preload' => 200,
                    'preloadfields' => ['title', 'status', 'position', 'creator'],
                    'log' => null,
                ],
            ]],
        ];
    }

    /**
     * The examples of the design are valid, with every default filled in
     *
     * @param string $json
     * @param array $expected the collections by id
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('examples_provider')]
    public function test_examples(string $json, array $expected): void {
        $this->resetAfterTest();
        $config = config::parse($json);
        $this->assertEquals($expected, $config->collections);
        $this->assertSame(array_keys($expected), array_keys($config->collections));
        $this->assertSame(104857600, $config->userquota);
        foreach ($expected as $id => $collection) {
            $this->assertEquals($collection, $config->get_collection($id));
        }
        $this->assertNull($config->get_collection('nothere'));
    }

    /**
     * An empty configuration has no collections; the quota, the defaults of text fields and the file fields
     */
    public function test_parse(): void {
        $this->resetAfterTest();
        $config = config::parse(" \n");
        $this->assertSame([], $config->collections);
        $this->assertSame([104857600, 'sync', 0], [$config->userquota, $config->live, $config->autolock]);
        $config = config::parse('{"live": "off", "autolock": 3600}');
        $this->assertSame(['off', 3600], [$config->live, $config->autolock]);
        // A push board always locks: after 2 hours unless the configuration says otherwise.
        $config = config::parse('{"live": "push"}');
        $this->assertSame(['push', 7200], [$config->live, $config->autolock]);
        $this->assertSame(32400, config::parse('{"live": "push", "autolock": 32400}')->autolock);

        $config = config::parse(json_encode(['userquota' => 1073741824, 'collections' => [[
            'id' => 'gallery',
            'fields' => [
                'caption' => ['type' => 'rawtext'],
                'photo' => ['type' => 'file', 'accept' => ['web_image'], 'maxfiles' => 3],
                'scan' => ['type' => 'file', 'accept' => ['document']],
                'liked' => ['type' => 'bool'],
            ],
            'visible' => ['caption', 'photo', 'scan', 'liked'],
            'preload' => 0,
        ]]]));
        $this->assertSame(1073741824, $config->userquota);
        $gallery = $config->get_collection('gallery');
        $this->assertEquals((object)['type' => 'rawtext', 'limit' => 255], $gallery->fields['caption']);
        $this->assertEquals(['photo', 'scan'], array_keys(config::get_file_fields($gallery)));
        $this->assertEquals(
            (object)['type' => 'file', 'accept' => ['web_image'], 'maxfiles' => 3],
            config::get_file_fields($gallery)['photo']
        );

        // Options and field ids that PHP compares as equal numbers are different strings.
        $config = config::parse(json_encode(['collections' => [[
            'id' => 'votes',
            'fields' => ['1' => ['type' => 'choice', 'options' => ['1', '1.0', '01']], '01' => ['type' => 'int']],
            'key' => ['1', '01'],
            'visible' => ['1', '01'],
        ]]]));
        $this->assertSame(['1', '1.0', '01'], $config->get_collection('votes')->fields[1]->options);
    }

    /**
     * A configuration that breaks one rule, and the message
     *
     * @return array[] the configuration, as an array to encode or a string, and the message of the exception
     */
    public static function invalid_provider(): array {
        $collection = fn(array $changes) => ['collections' => [array_merge(
            ['id' => 'c', 'fields' => ['t' => ['type' => 'text'], 'f' => ['type' => 'file', 'accept' => ['web_image']],
                'b' => ['type' => 'bool'], 'n' => ['type' => 'int']], 'visible' => ['t', 'f', 'b', 'n']],
            $changes
        )]];
        $field = fn(array $definition) => $collection(['fields' => ['x' => $definition], 'visible' => ['x']]);
        $c = 'Collection "c": ';
        $allowedcollection = 'id, fields, key, write, edit, delete, ratelimit, maxitems, visible, preload, preloadfields, log';
        $ratelimit = '"ratelimit" must be a JSON object with "count", a whole number from 1 to 1000, and "seconds", '
            . 'a whole number from 1 to 86400.';
        $key = '"key" must be a non-empty list of different fields of the type "text", "int" or "choice".';
        $write = '"write" must be a non-empty list of different entries: "participants", "contributors".';
        $visible = '"visible" is required: a list of different fields, with "author", "creator", "mine", '
            . '"timecreated" and "timemodified" where the app uses them.';
        $preloadfields = '"preloadfields" must be a list of different entries of "visible".';
        $log = '"log" must be a JSON object with "store" and, optionally, "visible".';
        $store = '"log.store" must be a non-empty list of different fields that are not files, and "key", "action" '
            . 'and "time".';
        $logvisible = '"log.visible" must be a list of different entries of "log.store", and "author".';
        $options = '"options" must be a non-empty list of different strings.';
        $id = 'every collection needs an "id" of 1 to 100 letters, digits, underscores and hyphens.';
        $fieldid = 'the id of a field must be letters, digits, underscores and hyphens, and not "author", '
            . '"creator", "mine", "timecreated", "timemodified", "key", "action" or "time".';
        $quota = '"userquota" must be a whole number of bytes from 1 to 1073741824.';
        $types = '"type" must be "text", "html", "rawtext", "int", "number", "bool", "choice" or "file".';
        return [
            'not JSON' => ['{nope', 'The configuration is not valid JSON: Syntax error'],
            'not an object' => ['[]', 'The configuration must be a JSON object.'],
            'unknown key' => [['colections' => []],
                'Unknown key "colections" in the configuration. The allowed keys are: collections, userquota, live, autolock.'],
            'collections not a list' => ['{"collections": {}}', '"collections" must be a list of collections.'],
            'live unknown' => ['{"live": "pull"}', '"live" must be one of "sync", "push", "off".'],
            'live not a string' => ['{"live": true}', '"live" must be one of "sync", "push", "off".'],
            'push without autolock' => ['{"live": "push", "autolock": 0}',
                'With "live": "push", "autolock" must be a number of seconds from 1 to 32400: a push reaches a user who ' .
                'lost access until the board locks.'],
            'push autolock too long' => ['{"live": "push", "autolock": 32401}',
                'With "live": "push", "autolock" must be a number of seconds from 1 to 32400: a push reaches a user who ' .
                'lost access until the board locks.'],
            'autolock negative' => ['{"autolock": -1}', '"autolock" must be a number of seconds from 0 to 31536000.'],
            'autolock not a whole number' => ['{"autolock": 1.5}', '"autolock" must be a number of seconds from 0 to 31536000.'],
            'autolock too long' => ['{"autolock": 31536001}', '"autolock" must be a number of seconds from 0 to 31536000.'],
            'collection not an object' => [['collections' => [1]],
                'Collection #1: every collection must be a JSON object.'],
            'collection without id' => [$collection(['id' => '']), 'Collection #1: ' . $id],
            'collection id with a space' => [$collection(['id' => 'a b']), 'Collection #1: ' . $id],
            'collection id of 101 characters' => [$collection(['id' => str_repeat('a', 101)]), 'Collection #1: ' . $id],
            'duplicate collection' => [['collections' => [['id' => 'c', 'fields' => (object)[], 'visible' => []],
                ['id' => 'c', 'fields' => (object)[], 'visible' => []]]], $c . 'another collection has the same id.'],
            'unknown collection key' => [$collection(['colour' => 'red']),
                $c . 'unknown key "colour". The allowed keys are: ' . $allowedcollection . '.'],
            'fields missing' => [['collections' => [['id' => 'c', 'visible' => []]]],
                $c . '"fields" must be a JSON object with the definition of each field.'],
            'fields a list' => ['{"collections": [{"id": "c", "fields": [{"type": "text"}], "visible": []}]}',
                $c . '"fields" must be a JSON object with the definition of each field.'],
            'field id with a dot' => [$collection(['fields' => ['a.b' => ['type' => 'bool']], 'visible' => []]),
                $c . 'field "a.b": ' . $fieldid],
            'field named author' => [$collection(['fields' => ['author' => ['type' => 'bool']], 'visible' => []]),
                $c . 'field "author": ' . $fieldid],
            'field named mine' => [$collection(['fields' => ['mine' => ['type' => 'bool']], 'visible' => []]),
                $c . 'field "mine": ' . $fieldid],
            'field named timemodified' => [$collection(['fields' => ['timemodified' => ['type' => 'int']],
                'visible' => []]), $c . 'field "timemodified": ' . $fieldid],
            'visible with an unknown property' => [$collection(['visible' => ['seq']]), $c . $visible],
            'field not an object' => [$field(['text']), $c . 'field "x": the definition must be a JSON object.'],
            'field type' => [$field(['type' => 'date']), $c . 'field "x": ' . $types],
            'field unknown key' => [$field(['type' => 'text', 'min' => 1]),
                $c . 'field "x": unknown key "min". The allowed keys for this type are: type, limit.'],
            'limit too large' => [$field(['type' => 'html', 'limit' => 100001]),
                $c . 'field "x": "limit" must be a whole number from 1 to 100000.'],
            'limit zero' => [$field(['type' => 'text', 'limit' => 0]),
                $c . 'field "x": "limit" must be a whole number from 1 to 100000.'],
            'int with a fraction' => [$field(['type' => 'int', 'min' => 1.5]),
                $c . 'field "x": "min" must be a whole number.'],
            'number as a string' => [$field(['type' => 'number', 'max' => '5']),
                $c . 'field "x": "max" must be a number.'],
            'min above max' => [$field(['type' => 'number', 'min' => 5, 'max' => 1]),
                $c . 'field "x": "min" must not be greater than "max".'],
            'choice without options' => [$field(['type' => 'choice']), $c . 'field "x": ' . $options],
            'choice with a number' => [$field(['type' => 'choice', 'options' => ['a', 1]]), $c . 'field "x": ' . $options],
            'choice with twice the same' => [$field(['type' => 'choice', 'options' => ['a', 'a']]),
                $c . 'field "x": ' . $options],
            'file without accept' => [$field(['type' => 'file']), $c . 'field "x": "accept" must be a list of file '
                . 'types, such as ["web_image"], ["web_audio"], ["web_video"], ["document"] or ["*"] for any file.'],
            'file with 21 files' => [$field(['type' => 'file', 'accept' => ['*'], 'maxfiles' => 21]),
                $c . 'field "x": "maxfiles" must be a whole number from 1 to 20.'],
            'key empty' => [$collection(['key' => []]), $c . $key],
            'key of a file' => [$collection(['key' => ['f']]), $c . $key],
            'key of a bool' => [$collection(['key' => ['b']]), $c . $key],
            'key of an unknown field' => [$collection(['key' => ['z']]), $c . $key],
            'key twice' => [$collection(['key' => ['t', 't']]), $c . $key],
            'write empty' => [$collection(['write' => []]), $c . $write],
            'write moderators' => [$collection(['write' => ['moderators']]), $c . $write],
            'edit' => [$collection(['edit' => 'mine']), $c . '"edit" must be "own", "any" or "none".'],
            'delete' => [$collection(['delete' => true]), $c . '"delete" must be "own", "any" or "none".'],
            'ratelimit without seconds' => [$collection(['ratelimit' => ['count' => 5]]), $c . $ratelimit],
            'ratelimit count 0' => [$collection(['ratelimit' => ['count' => 0, 'seconds' => 10]]), $c . $ratelimit],
            'ratelimit over a day' => [$collection(['ratelimit' => ['count' => 1, 'seconds' => 86401]]), $c . $ratelimit],
            'ratelimit unknown key' => [$collection(['ratelimit' => ['count' => 1, 'seconds' => 1, 'per' => 'user']]),
                $c . $ratelimit],
            'maxitems too many' => [$collection(['maxitems' => 10001]),
                $c . '"maxitems" must be a whole number from 1 to 10000.'],
            'maxitems zero' => [$collection(['maxitems' => 0]), $c . '"maxitems" must be a whole number from 1 to 10000.'],
            'visible missing' => [['collections' => [['id' => 'c', 'fields' => (object)[]]]], $c . $visible],
            'visible unknown field' => [$collection(['visible' => ['t', 'z']]), $c . $visible],
            'visible twice' => [$collection(['visible' => ['author', 'author']]), $c . $visible],
            'preload negative' => [$collection(['preload' => -1]), $c . '"preload" must be a whole number from 0 to "maxitems".'],
            'preload over maxitems' => [$collection(['maxitems' => 100, 'preload' => 101]),
                $c . '"preload" must be a whole number from 0 to "maxitems".'],
            'preloadfields not visible' => [$collection(['visible' => ['t'], 'preloadfields' => ['b']]),
                $c . $preloadfields],
            'preloadfields author not visible' => [$collection(['preloadfields' => ['author']]), $c . $preloadfields],
            'log a list' => [$collection(['log' => ['key']]), $c . $log],
            'log without store' => [$collection(['log' => ['visible' => []]]), $c . $log],
            'log unknown key' => [$collection(['log' => ['store' => ['key'], 'keep' => 30]]), $c . $log],
            'log store of a file' => [$collection(['log' => ['store' => ['t', 'f']]]), $c . $store],
            'log store of the author' => [$collection(['log' => ['store' => ['author']]]), $c . $store],
            'log store empty' => [$collection(['log' => ['store' => []]]), $c . $store],
            'log visible not stored' => [$collection(['log' => ['store' => ['action'], 'visible' => ['time']]]),
                $c . $logvisible],
            'userquota zero' => [['userquota' => 0, 'collections' => []], $quota],
            'userquota over 1 GB' => [['userquota' => 1073741825, 'collections' => []], $quota],
            'userquota as a string' => [['userquota' => '100', 'collections' => []], $quota],
            'initial data' => [$collection(['fields' => ['t' => ['type' => 'text', 'limit' => 500]], 'visible' => ['t'],
                'preload' => 4096, 'maxitems' => 4096]),
                'The initial data could have 2252800 characters, more than 1000000: lower "preload" or the "limit" '
                . 'of the preloaded text fields, or leave fields out with "preloadfields".'],
        ];
    }

    /**
     * Each rule refuses the configuration with its message
     *
     * @param array|string $config
     * @param string $message
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_provider')]
    public function test_invalid(array|string $config, string $message): void {
        $this->resetAfterTest();
        $json = is_string($config) ? $config : json_encode($config);
        try {
            config::parse($json);
            $this->fail('The configuration must be refused: ' . $message);
        } catch (\moodle_exception $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame($message, backend::create((object)['backend' => 'collaboration'])->validate_config($json));
    }

    /**
     * The initial data counts 50 characters for each item, the preloaded text fields by their limit, 100 characters
     * for each of "author" and "creator", and 20 characters for each other field and for "mine", "timecreated" and
     * "timemodified"
     */
    public function test_initial_data_bound(): void {
        $this->resetAfterTest();
        $config = fn(array $fields, int $preload, ?array $preloadfields = null, array $more = []) => json_encode([
            'collections' => [array_filter([
                'id' => 'c',
                'fields' => $fields,
                'visible' => array_merge(array_keys($fields), ['author', 'creator'], $more),
                'preload' => $preload,
                'maxitems' => 10000,
                'preloadfields' => $preloadfields,
            ], fn($value) => $value !== null)],
        ]);
        // 2500 items with 400 characters each: 50, one text field of 130, one other field, the author and the creator.
        $fields = ['t' => ['type' => 'text', 'limit' => 130], 'n' => ['type' => 'number']];
        $this->assertCount(1, config::parse($config($fields, 2500))->collections);
        // The property "mine" counts 20 more: 2380 items with 420 characters each, and not 2381.
        $this->assertCount(1, config::parse($config($fields, 2380, null, ['mine']))->collections);
        // One more field; the preloaded fields can leave it out.
        $fields['b'] = ['type' => 'bool'];
        $this->assertCount(1, config::parse($config($fields, 2381, ['t', 'author', 'creator']))->collections);
        $this->expectExceptionMessage('could have 1000020 characters');
        config::parse($config($fields, 2381));
    }

    /**
     * Without "preload", a collection preloads 200 items, or all of them when "maxitems" is lower
     */
    public function test_preload_default(): void {
        $config = fn(int $maxitems) => json_encode(['collections' => [['id' => 'c', 'fields' => ['t' => ['type' => 'text']],
            'visible' => ['t'], 'maxitems' => $maxitems]]]);
        $this->assertSame(50, config::parse($config(50))->collections['c']->preload);
        $this->assertSame(200, config::parse($config(500))->collections['c']->preload);
    }

    /**
     * A collection with items keeps its fields, their types and its key until it is cleared; the other collections
     * and a new activity change freely
     */
    public function test_change_with_items(): void {
        $this->resetAfterTest();
        $config = ['collections' => [
            ['id' => 'notes', 'fields' => ['t' => ['type' => 'rawtext'], 'n' => ['type' => 'int']], 'visible' => ['t', 'n']],
            ['id' => 'pins', 'fields' => ['t' => ['type' => 'text']], 'visible' => ['t']],
        ]];
        $course = $this->getDataGenerator()->create_course();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'collaboration', 'backendconfig' => json_encode($config)]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $backend = backend::create((object)['backend' => 'collaboration']);
        $validate = function (callable $change, int $miniappid) use ($backend, $config): ?string {
            $collections = $config['collections'];
            $change($collections);
            return $backend->validate_config(json_encode(['collections' => $collections]), $miniappid);
        };
        $changes = [
            'type' => fn(array &$c) => $c[0]['fields']['t']['type'] = 'html',
            'removed field' => function (array &$c): void {
                unset($c[0]['fields']['n']);
                $c[0]['visible'] = ['t'];
            },
            'key' => fn(array &$c) => $c[0]['key'] = ['n'],
            'removed collection' => fn(array &$c) => array_shift($c),
        ];
        $allowed = function (array &$c): void {
            $c[0]['fields']['new'] = ['type' => 'html'];
            $c[0]['maxitems'] = 5;
            $c[1]['fields']['t']['type'] = 'html';
        };
        $error = 'The collection "notes" has items, so it keeps its fields, their types and its "key". Clear it on every ' .
            'board first.';

        foreach ($changes as $name => $change) {
            $this->assertNull($validate($change, $cm->instance), $name);
        }
        boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', 'k1', ['t' => '<b>Hi</b>'], 2));
        foreach ($changes as $name => $change) {
            $this->assertSame($error, $validate($change, $cm->instance), $name);
            $this->assertNull($validate($change, 0), $name);
        }
        $this->assertNull($validate($allowed, $cm->instance));

        // A deleted item keeps its values; clearing the collection removes them.
        boards::change($cm, 0, fn(board_change $change) => $change->set_state(
            $change->get_item('notes', 'k1'),
            constants::ITEM_DELETED,
            2
        ));
        $this->assertSame($error, $validate($changes['type'], $cm->instance));
        boards::change($cm, 0, fn(board_change $change) => $change->clear('notes'));
        foreach ($changes as $name => $change) {
            $this->assertNull($validate($change, $cm->instance), $name);
        }
    }

    /**
     * The form and the web services compare a new configuration with the stored one
     */
    public function test_change_callers(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/miniapp/mod_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enableavailability', 0);
        $config = '{"collections": [{"id": "notes", "fields": {"t": {"type": "rawtext"}}, "visible": ["t"]}]}';
        $changed = str_replace('rawtext', 'html', $config);
        $course = $this->getDataGenerator()->create_course();
        $mod = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'backend' => 'collaboration', 'backendconfig' => $config]);
        $cm = get_fast_modinfo($course)->get_cm($mod->cmid);
        boards::change($cm, 0, fn(board_change $change) => $change->save_item('notes', 'k1', ['t' => 'Hi'], 2));
        $error = 'The collection "notes" has items, so it keeps its fields, their types and its "key". Clear it on every ' .
            'board first.';

        try {
            \mod_miniapp\external\helper::apply_settings(
                (object)['instance' => $mod->id, 'backend' => 'collaboration', 'backendconfig' => $config],
                ['backendconfig' => $changed],
                $course->id
            );
            $this->fail('The web services must refuse the change');
        } catch (\moodle_exception $e) {
            $this->assertSame($error, $e->a);
        }

        $PAGE->set_course($course);
        [$cmrecord, , , $data] = get_moduleinfo_data(get_coursemodule_from_id('miniapp', $mod->cmid), $course);
        \mod_miniapp_mod_form::mock_submit(['backendconfig' => $changed]);
        $form = new \mod_miniapp_mod_form($data, $data->section, $cmrecord, $course);
        $form->set_data($data);
        $form->is_validated();
        $_POST = [];
        $mform = (new \ReflectionProperty($form, '_form'))->getValue($form);
        $this->assertSame($error, $mform->getElementError('backendconfig'));
    }
}
