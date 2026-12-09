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

use mod_miniapp\app_files;
use mod_miniapp\boards;
use mod_miniapp\constants;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/miniapp/backend/collaboration/tests/fixtures/board_calls.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\miniappbackend_collaboration\backend::class)]
/**
 * Tests for the files of the items: the write, the limits, the files that follow their item, and serving them
 *
 * @covers     \miniappbackend_collaboration\backend
 * @package    miniappbackend_collaboration
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class files_test extends \advanced_testcase {
    use board_calls;

    /** @var string A board of notes with small files in two fields, and pins whose files only teachers see; 30 bytes each */
    const CONFIG = '{"userquota": 30, "collections": [
        {"id": "board", "fields": {"t": {"type": "text"},
            "photo": {"type": "file", "accept": [".txt", ".jpg"], "maxfiles": 2, "maxbytes": 10},
            "scan": {"type": "file", "accept": [".txt"], "maxbytes": 10}},
         "edit": "any", "write": ["participants", "contributors"], "visible": ["t", "photo", "scan", "author"]},
        {"id": "pins", "key": ["x"], "fields": {"x": {"type": "int"},
            "doc": {"type": "file", "accept": [".txt"], "maxbytes": 20}},
         "delete": "any", "visible": ["x"]}
    ]}';

    /** @var \stdClass */
    protected \stdClass $course;

    /** @var \cm_info */
    protected \cm_info $cm;

    /** @var backend */
    protected backend $backend;

    /**
     * Skips the tests on a site without tool_realtime 2026120900 or later; creates the activity
     */
    protected function setUp(): void {
        parent::setUp();
        $info = \core_plugin_manager::instance()->get_plugin_info('tool_realtime');
        if (!$info || $info->versiondb < backend::REALTIME_VERSION) {
            $this->markTestSkipped('The collaboration backend needs tool_realtime 2026120900 or later.');
        }
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('enabled', 'phppoll', 'tool_realtime');
        $this->course = $this->getDataGenerator()->create_course();
        $this->create_activity(NOGROUPS);
    }

    /**
     * Creates an activity with the collections of the tests and makes it the one of the calls
     *
     * @param int $groupmode
     */
    protected function create_activity(int $groupmode): void {
        global $DB;
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'backend' => 'collaboration', 'backendconfig' => self::CONFIG, 'groupmode' => $groupmode]);
        $this->cm = get_fast_modinfo($this->course)->get_cm($miniapp->cmid);
        $this->backend = backend::create($DB->get_record('miniapp', ['id' => $miniapp->id]));
    }

    /**
     * Uploads a file into a new draft area of the current user
     *
     * @param string $filename
     * @param string $content
     * @return array the file as the app sends it back
     */
    protected function upload(string $filename, string $content = 'abc'): array {
        global $USER;
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid, 'filepath' => '/',
            'filename' => $filename, 'userid' => $USER->id], $content);
        return ['draftid' => $draftid, 'filename' => $filename];
    }

    /**
     * The names of the files of an item in the storage
     *
     * @param int $itemid
     * @return string[]
     */
    protected function stored(int $itemid): array {
        return array_keys(app_files::get_files($this->cm, $itemid, constants::ITEM_FILEAREA));
    }

    /**
     * The message of a refused value of a field
     *
     * @param string $field
     * @param string $error
     * @return string
     */
    protected static function field_error(string $field, string $error): string {
        return self::str('fieldvalue', ['field' => $field, 'error' => $error]);
    }

    /**
     * A write adds new files and keeps listed ones; an edit that takes a file off deletes it after the commit
     */
    public function test_write_files(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $a = $this->upload('a.txt');
        $item = $this->ok('write', ['collection' => 'board', 'values' => ['t' => 'one', 'photo' => [$a]]]);
        $this->assertSame([['a.txt', 3, 'text/plain']], array_map(fn($file) => [$file['filename'], $file['filesize'],
            $file['mimetype']], $item['values']['photo']));
        $this->assertStringContainsString('/mod/miniapp/file.php/' . $this->cm->id . '/', $item['values']['photo'][0]['url']);
        $this->assertNull(app_files::get_draft_file($a['draftid'], 'a.txt'));
        $this->assertSame(['a.txt'], $this->stored($item['id']));

        // The app sends back the file it got, and a new one.
        $kept = $item['values']['photo'][0];
        $item = $this->ok('write', ['collection' => 'board', 'id' => $item['id'],
            'values' => ['photo' => [$kept, $this->upload('b.txt')]]]);
        $this->assertSame(['a.txt', 'b.txt'], array_column($item['values']['photo'], 'filename'));
        $this->assertSame(['a.txt', 'b.txt'], $this->stored($item['id']));

        // A file with the name of a kept one gets another name, and the file left out goes.
        $item = $this->ok('write', ['collection' => 'board', 'id' => $item['id'],
            'values' => ['photo' => [['filename' => 'b.txt'], $this->upload('b.txt')]]]);
        $this->assertSame(['b.txt', 'b (1).txt'], array_column($item['values']['photo'], 'filename'));
        $this->assertSame(['b (1).txt', 'b.txt'], $this->stored($item['id']));
        $item = $this->ok('write', ['collection' => 'board', 'id' => $item['id'],
            'values' => ['photo' => [$this->upload('b.txt'), ['filename' => 'b.txt']]]]);
        $this->assertSame(['b (2).txt', 'b.txt'], array_column($item['values']['photo'], 'filename'));
        $this->assertSame(['b (2).txt', 'b.txt'], $this->stored($item['id']));

        // A change without the field keeps the files; null removes them all, also when one of them is gone already.
        $this->ok('write', ['collection' => 'board', 'id' => $item['id'], 'values' => ['t' => 'two']]);
        $this->assertSame(['b (2).txt', 'b.txt'], $this->stored($item['id']));
        app_files::get_files($this->cm, $item['id'], constants::ITEM_FILEAREA)['b (2).txt']->delete();
        $item = $this->ok('write', ['collection' => 'board', 'id' => $item['id'], 'values' => ['photo' => null]]);
        $this->assertSame(['t' => 'two'], $item['values']);
        $this->assertSame([], $this->stored($item['id']));
    }

    /**
     * Each refused file fails the write, and the drafts stay for the next try
     */
    public function test_refusals(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($other);
        $othersdraft = $this->upload('o.txt');
        $this->setUser($student);
        $item = $this->ok('write', ['collection' => 'board', 'values' => ['t' => 'one', 'photo' => [$this->upload('a.txt')]]]);
        $write = fn(array $files, ?int $id = null) => $this->refused('write', ['collection' => 'board',
            'values' => ['photo' => $files]] + ($id ? ['id' => $id] : []));
        $draft = $this->upload('c.txt');

        $this->assertSame(
            self::field_error('photo', self::str('valuefilestoomany', 2)),
            $write([$draft, $this->upload('d.txt'), $this->upload('e.txt')])
        );
        $this->assertSame(
            self::field_error('photo', get_string('fieldfiletype', 'mod_miniapp', 'f.png')),
            $write([$this->upload('f.png')])
        );
        $this->assertSame(self::field_error('photo', get_string('fieldfiletoolarge', 'mod_miniapp', ['filename' => 'g.txt',
            'limit' => display_size(10)])), $write([$this->upload('g.txt', '12345678901')]));
        $this->assertSame(
            self::field_error('photo', get_string('fieldfilenotfound', 'mod_miniapp', 'o.txt')),
            $write([$othersdraft])
        );
        $this->assertSame(
            self::field_error('photo', get_string('fieldfilenotfound', 'mod_miniapp', 'zzz.txt')),
            $write([['filename' => 'zzz.txt']], $item['id'])
        );
        $this->assertSame(
            self::field_error('scan', get_string('fieldfilenotfound', 'mod_miniapp', 'a.txt')),
            $this->refused('write', ['collection' => 'board', 'id' => $item['id'],
                'values' => ['scan' => [['filename' => 'a.txt']]]])
        );
        $this->assertSame(
            self::field_error('photo', get_string('fieldfilenotfound', 'mod_miniapp', 'a.txt')),
            $write([['filename' => 'a.txt']])
        );
        $this->assertSame(self::field_error('photo', self::str('valuefiles')), $write(['a.txt']));
        $this->assertNotNull(app_files::get_draft_file($draft['draftid'], 'c.txt'));
        $this->assertSame(['a.txt'], $this->stored($item['id']));
    }

    /**
     * The files of a user in the activity, deleted items included until the purge, are limited by "userquota"
     */
    public function test_quota(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        $note = $this->ok('write', ['collection' => 'board', 'values' => ['photo' => [$this->upload('a.txt', '123456789'),
            $this->upload('b.txt', '123456789')]]]);
        $pin = $this->ok('write', ['collection' => 'pins', 'values' => ['x' => 1, 'doc' => [$this->upload('p.txt', '123456789')]]]);
        $draft = $this->upload('c.txt', '123456789');
        $quota = self::str('quotaexceeded', display_size(30));

        // The write fails after its file was copied: the copy is rolled back and the draft stays.
        $this->assertSame($quota, $this->refused('write', ['collection' => 'board', 'values' => ['photo' => [$draft]]]));
        $select = "component = 'mod_miniapp' AND filearea = 'item' AND filename <> '.'";
        $this->assertSame(3, $DB->count_records_select('files', $select));
        $this->assertNotNull(app_files::get_draft_file($draft['draftid'], 'c.txt'));

        // A file that the write replaces does not count.
        $this->ok('write', ['collection' => 'board', 'id' => $note['id'], 'values' => ['photo' => [['filename' => 'b.txt'],
            $draft]]]);
        $this->assertSame(['b.txt', 'c.txt'], $this->stored($note['id']));
        $draft = $this->upload('d.txt', '123456789');
        $this->assertSame($quota, $this->refused('write', ['collection' => 'board', 'values' => ['photo' => [$draft]]]));

        // A deleted item's file counts until the purge.
        $this->ok('delete', ['collection' => 'pins', 'id' => $pin['id']]);
        $this->assertSame($quota, $this->refused('write', ['collection' => 'board', 'values' => ['photo' => [$draft]]]));
        boards::purge(time() + 1);
        $this->ok('write', ['collection' => 'board', 'values' => ['photo' => [$draft]]]);

        // The quota is for each user.
        $this->setUser($other);
        $this->ok('write', ['collection' => 'board', 'values' => ['photo' => [$this->upload('o.txt', '123456789')]]]);
    }

    /**
     * Two writes to one item that each add a file keep both, and the new file counts for the user who added it
     */
    public function test_two_writes(): void {
        $student1 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $student2 = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student1);
        $item = $this->ok('write', ['collection' => 'board', 'values' => ['photo' => [$this->upload('a.txt')]]]);
        $this->setUser($student2);
        $item = $this->ok('write', ['collection' => 'board', 'id' => $item['id'],
            'values' => ['photo' => [['filename' => 'a.txt'], $this->upload('b.txt')]]]);
        $files = app_files::get_files($this->cm, $item['id'], constants::ITEM_FILEAREA);
        $this->assertSame(['a.txt', 'b.txt'], array_keys($files));
        $this->assertSame([(int)$student1->id, (int)$student2->id], [(int)$files['a.txt']->get_userid(),
            (int)$files['b.txt']->get_userid()]);
    }

    /**
     * Deleting and hiding keep the files; writing to the key of a deleted or hidden item and clearing delete them
     */
    public function test_files_follow_item(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($student);
        $deleted = $this->ok('write', ['collection' => 'pins', 'values' => ['x' => 1, 'doc' => [$this->upload('p.txt')]]]);
        $hidden = $this->ok('write', ['collection' => 'pins', 'values' => ['x' => 2, 'doc' => [$this->upload('q.txt')]]]);
        $this->ok('delete', ['collection' => 'pins', 'id' => $deleted['id']]);
        $this->setUser($teacher);
        $this->ok('hide', ['collection' => 'pins', 'id' => $hidden['id']]);
        $this->assertSame(['p.txt'], $this->stored($deleted['id']));
        $this->assertSame(['q.txt'], $this->stored($hidden['id']));

        $this->setUser($student);
        $new = $this->ok('write', ['collection' => 'pins', 'values' => ['x' => 1, 'doc' => [$this->upload('p.txt')]]]);
        $this->assertSame($deleted['id'], $new['id']);
        $this->assertSame(['p (1).txt'], $this->stored($new['id']));
        $this->ok('write', ['collection' => 'pins', 'values' => ['x' => 2]]);
        $this->assertSame([], $this->stored($hidden['id']));

        $board = $this->ok('write', ['collection' => 'board', 'values' => ['photo' => [$this->upload('b.txt')]]]);
        $this->setUser($teacher);
        $this->ok('clear', ['collection' => 'pins']);
        $this->assertSame([], $this->stored($new['id']));
        $this->assertSame(['b.txt'], $this->stored($board['id']));
    }

    /**
     * A file is served by the board of its item, the state of the item and the visible fields, and to guests
     */
    public function test_serving(): void {
        $this->create_activity(SEPARATEGROUPS);
        $groupa = (int)$this->getDataGenerator()->create_group(['courseid' => $this->course->id])->id;
        $groupb = (int)$this->getDataGenerator()->create_group(['courseid' => $this->course->id])->id;
        $author = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $peer = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $outsider = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa, 'userid' => $author->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa, 'userid' => $peer->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb, 'userid' => $outsider->id]);
        $this->setUser($author);
        $note = $this->ok('write', ['collection' => 'board', 'values' => ['photo' => [$this->upload('a.txt')]]], $groupa);
        $pin = $this->ok('write', ['collection' => 'pins', 'values' => ['x' => 1, 'doc' => [$this->upload('p.txt')]]], $groupa);
        $can = function (\stdClass $user, array $item, string $filename): bool {
            $this->setUser($user);
            return $this->backend->can_view_app_file($this->cm, constants::ITEM_FILEAREA, $item['id'], $filename);
        };

        $this->assertSame([true, false, true], [$can($peer, $note, 'a.txt'), $can($outsider, $note, 'a.txt'),
            $can($teacher, $note, 'a.txt')]);
        $this->assertFalse($can($peer, $note, 'other.txt'));
        $this->assertSame([false, true], [$can($peer, $pin, 'p.txt'), $can($teacher, $pin, 'p.txt')]);
        $this->setUser($peer);
        $this->assertSame('a.txt', app_files::get_served_file($this->cm, 'item/' . $note['id'] . '/a.txt')->get_filename());

        $this->setUser($author);
        $this->ok('delete', ['collection' => 'board', 'id' => $note['id']], $groupa);
        $this->assertSame([false, true], [$can($peer, $note, 'a.txt'), $can($teacher, $note, 'a.txt')]);
        $this->assertFalse($this->backend->can_view_app_file($this->cm, constants::SUBMISSION_FILEAREA, $note['id'], 'a.txt'));

        // A guest reads the files that the visible fields list, in an activity without groups.
        $this->create_activity(NOGROUPS);
        $this->setUser($author);
        $note = $this->ok('write', ['collection' => 'board', 'values' => ['photo' => [$this->upload('a.txt')]]]);
        $pin = $this->ok('write', ['collection' => 'pins', 'values' => ['x' => 1, 'doc' => [$this->upload('p.txt')]]]);
        $guest = guest_user();
        $this->assertSame([true, false], [$can($guest, $note, 'a.txt'), $can($guest, $pin, 'p.txt')]);
    }

    /**
     * The upload limit is the largest of the file fields that the user can write to
     */
    public function test_upload_limit(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $reader = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        $this->assertSame(20, $this->backend->get_upload_limit($this->cm, constants::VIEW_STUDENT));
        $this->setUser($teacher);
        $this->assertSame(10, $this->backend->get_upload_limit($this->cm, constants::VIEW_TEACHER));
        $this->setUser($reader);
        $this->assertSame(0, $this->backend->get_upload_limit($this->cm, constants::VIEW_STUDENT));
    }

    /**
     * A file field cannot be logged, and each preloaded file counts as 300 characters of the initial data, after 150
     * for its item
     */
    public function test_configuration(): void {
        $collection = fn(array $extra) => json_encode(['collections' => [['id' => 'c', 'fields' => ['f' => ['type' => 'file',
            'accept' => ['*'], 'maxfiles' => 20]], 'visible' => ['f']] + $extra]]);
        $this->assertSame(
            self::str('configcollection', ['collection' => '"c"', 'error' => self::str('collectionlogstore')]),
            $this->backend->validate_config($collection(['log' => ['store' => ['f']]]))
        );
        $this->assertSame(
            self::str('configinitialdata', ['size' => 200 * (150 + 20 * 300), 'max' => config::INITIAL_DATA_MAX]),
            $this->backend->validate_config($collection(['preload' => 200]))
        );
        $this->assertNull($this->backend->validate_config($collection(['preload' => 100])));
    }
}
