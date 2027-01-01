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

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\app_files::class)]
/**
 * Tests for the files of the attempts
 *
 * @covers     \mod_miniapp\app_files
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class app_files_test extends \advanced_testcase {
    /**
     * Creates a file in a new draft area of the current user
     *
     * @param string $filename
     * @param string $content
     * @param \cm_info|null $cm the activity where the file was uploaded, null for none
     * @return int the draft item id
     */
    protected function create_draft(string $filename, string $content = 'content', ?\cm_info $cm = null): int {
        global $USER;
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => $filename,
            'source' => $cm ? 'mod_miniapp/' . $cm->id : null,
        ], $content);
        return $draftid;
    }

    /**
     * Creates a course with a mini app and a student
     *
     * @param array $record options of the activity
     * @return array [\cm_info, \stdClass the student]
     */
    protected function create_activity(array $record = []): array {
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id] + $record);
        return [get_fast_modinfo($course)->get_cm($miniapp->cmid), $student];
    }

    /**
     * A draft file moves into the attempt, and a second file with the same name gets another name
     */
    public function test_add_from_draft(): void {
        $this->resetAfterTest();
        [$cm, $student] = $this->create_activity();
        $this->setUser($student);
        $attempt = submissions::start($cm, $student->id);

        $draftid = $this->create_draft('photo.jpg', 'one');
        $file = app_files::add_from_draft($cm, $attempt->id, $draftid, 'photo.jpg');
        $this->assertSame('photo.jpg', $file->get_filename());
        $this->assertSame('one', $file->get_content());
        $this->assertSame('mod_miniapp', $file->get_component());
        $this->assertSame(constants::SUBMISSION_FILEAREA, $file->get_filearea());
        $this->assertEquals($attempt->id, $file->get_itemid());
        $this->assertEquals($cm->context->id, $file->get_contextid());
        $this->assertEquals($student->id, $file->get_userid());
        $this->assertNull(app_files::get_draft_file($draftid, 'photo.jpg'));

        $file = app_files::add_from_draft($cm, $attempt->id, $this->create_draft('photo.jpg', 'two'), 'photo.jpg');
        $this->assertSame('photo (1).jpg', $file->get_filename());
        $files = app_files::get_files($cm, $attempt->id);
        $this->assertSame(['photo (1).jpg', 'photo.jpg'], array_keys($files));
        $this->assertSame('two', $files['photo (1).jpg']->get_content());
    }

    /**
     * The draft of another user is not found, and stays where it is
     */
    public function test_add_from_draft_of_other_user(): void {
        $this->resetAfterTest();
        [$cm, $student] = $this->create_activity();
        $other = $this->getDataGenerator()->create_and_enrol($cm->get_course(), 'student');
        $this->setUser($other);
        $draftid = $this->create_draft('secret.txt');

        $this->setUser($student);
        $attempt = submissions::start($cm, $student->id);
        $this->assertNull(app_files::get_draft_file($draftid, 'secret.txt'));
        try {
            app_files::add_from_draft($cm, $attempt->id, $draftid, 'secret.txt');
            $this->fail('The draft of another user must not be found');
        } catch (\moodle_exception $e) {
            $this->assertSame('filenotfound', $e->errorcode);
        }
        $this->assertSame([], app_files::get_files($cm, $attempt->id));
        $this->setUser($other);
        $this->assertNotNull(app_files::get_draft_file($draftid, 'secret.txt'));
    }

    /**
     * Files are copied to another attempt, and the files that are not listed are deleted
     */
    public function test_copy_and_delete_unlisted(): void {
        $this->resetAfterTest();
        [$cm, $student] = $this->create_activity();
        $this->setUser($student);
        $first = submissions::start($cm, $student->id);
        foreach (['a.txt', 'b.txt', 'c.txt'] as $filename) {
            app_files::add_from_draft($cm, $first->id, $this->create_draft($filename, $filename), $filename);
        }
        submissions::finish($cm, $first, null, null);
        $second = submissions::start($cm, $student->id);

        app_files::copy($cm, $first->id, $second->id, ['a.txt', 'b.txt', 'missing.txt']);
        $files = app_files::get_files($cm, $second->id);
        $this->assertSame(['a.txt', 'b.txt'], array_keys($files));
        $this->assertSame('b.txt', $files['b.txt']->get_content());

        app_files::delete_unlisted($cm, $second->id, ['b.txt', 'missing.txt']);
        $this->assertSame(['b.txt'], array_keys(app_files::get_files($cm, $second->id)));
        $this->assertSame(['a.txt', 'b.txt', 'c.txt'], array_keys(app_files::get_files($cm, $first->id)));
    }

    /**
     * A file is exported with its URL for the current user, a draft file also with its draft id
     */
    public function test_export(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [$cm, $student] = $this->create_activity();
        $this->setUser($student);
        $attempt = submissions::start($cm, $student->id);
        $file = app_files::add_from_draft($cm, $attempt->id, $this->create_draft('my photo.jpg', 'abc'), 'my photo.jpg');

        $exported = app_files::export($cm, $file);
        $key = $DB->get_field('user_private_key', 'value', ['script' => constants::FILES_KEY_SCRIPT, 'userid' => $student->id]);
        $base = "{$CFG->wwwroot}/mod/miniapp/file.php/{$cm->id}/{$key}";
        $this->assertSame([
            'filename' => 'my photo.jpg',
            'filesize' => 3,
            'mimetype' => 'image/jpeg',
            'url' => "{$base}/submission/{$attempt->id}/my%20photo.jpg",
        ], $exported);

        $draftid = $this->create_draft('voice.webm', 'abcd');
        $exported = app_files::export($cm, app_files::get_draft_file($draftid, 'voice.webm'));
        $this->assertSame([
            'draftid' => $draftid,
            'filename' => 'voice.webm',
            'filesize' => 4,
            'mimetype' => 'video/webm',
            'url' => "{$base}/draft/{$draftid}/voice.webm",
        ], $exported);
    }

    /**
     * The key of the files of the app is valid until the end of the next day and reused until then, read once in a
     * request; a new key deletes the expired ones
     */
    public function test_get_key(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $this->setUser($other);
        $otherkey = app_files::get_key($cm);
        $this->setUser($student);
        $key = app_files::get_key($cm);
        $record = $DB->get_record('user_private_key', ['value' => $key], '*', MUST_EXIST);
        $this->assertSame(
            [constants::FILES_KEY_SCRIPT, (int)$student->id, (int)$cm->id, (intdiv(time(), DAYSECS) + 2) * DAYSECS],
            [$record->script, (int)$record->userid, (int)$record->instance, (int)$record->validuntil]
        );
        $reads = $DB->perf_get_reads();
        $this->assertSame($key, app_files::get_key($cm));
        $this->assertSame($reads, $DB->perf_get_reads());

        // The key expires before another request.
        $DB->set_field('user_private_key', 'validuntil', time() - 1, ['script' => constants::FILES_KEY_SCRIPT]);
        \cache::make_from_params(\cache_store::MODE_REQUEST, 'mod_miniapp', 'appfileskeys')->purge();
        $newkey = app_files::get_key($cm);
        $this->assertNotEquals($key, $newkey);
        $this->assertSame([$newkey], $DB->get_fieldset('user_private_key', 'value', ['script' => constants::FILES_KEY_SCRIPT]));
        $this->assertFalse($DB->record_exists('user_private_key', ['value' => $otherkey]));
    }

    /**
     * The profile picture of a user, as core serves it to the current user: its size, or none for a user without a
     * picture, an unknown size, or a picture that the site does not let the current user view
     */
    public function test_get_user_picture(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gdlib.php');
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $image = $CFG->dirroot . '/lib/tests/fixtures/gd-logo.png';
        $picture = process_new_icon(\context_user::instance($user->id), 'user', 'icon', 0, $image);
        $DB->set_field('user', 'picture', $picture, ['id' => $user->id]);
        $this->setUser($other);
        foreach (app_files::USER_PICTURE_SIZES as $size) {
            $filename = app_files::get_user_picture($user->id, $size)?->get_filename() ?? '';
            $this->assertMatchesRegularExpression('/^' . $size . '\.(png|jpg)$/', $filename);
        }
        $this->assertNull(app_files::get_user_picture($user->id, 'f4'));
        $this->assertNull(app_files::get_user_picture($other->id, 'f1'));
        $this->assertNull(app_files::get_user_picture($other->id + 100, 'f1'));

        // Behind a login, guests see no pictures, and a user without the capability only their own.
        set_config('forceloginforprofileimage', 1);
        $this->setGuestUser();
        $this->assertNull(app_files::get_user_picture($user->id, 'f1'));
        $role = $DB->get_field('role', 'id', ['shortname' => 'user']);
        assign_capability('moodle/user:viewprofilepictures', CAP_PROHIBIT, $role, \context_system::instance(), true);
        $this->setUser($other);
        $this->assertNull(app_files::get_user_picture($user->id, 'f1'));
        $this->setUser($user);
        $this->assertNotNull(app_files::get_user_picture($user->id, 'f1'));
    }

    /**
     * A backend that accepts no files refuses uploads
     */
    public function test_upload_not_accepted(): void {
        global $CFG;
        $this->resetAfterTest();
        [$cm, $student] = $this->create_activity();
        $this->setUser($student);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('uploadnotaccepted', 'mod_miniapp'));
        app_files::upload($cm, constants::VIEW_STUDENT, $CFG->dirroot . '/mod/miniapp/tests/fixtures/fruit.txt', 'a.txt');
    }

    /**
     * The limit of an upload is that of the backend, the course and the site; a user who cannot upload gets the reason
     */
    public function test_get_upload_limit(): void {
        $this->resetAfterTest();
        $config = json_encode(['questions' => [['id' => 'q', 'type' => 'file', 'accept' => ['*'], 'maxbytes' => 10]]]);
        [$cm, $student] = $this->create_activity(['backend' => 'questionnaire', 'backendconfig' => $config]);
        $this->setUser($student);
        $this->assertSame(10, app_files::get_upload_limit($cm, constants::VIEW_STUDENT));
        try {
            app_files::get_upload_limit($cm, constants::VIEW_TEACHER);
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertSame(get_string('uploadnotaccepted', 'mod_miniapp'), $e->getMessage());
        }
        $this->setGuestUser();
        $this->expectExceptionMessage(get_string('uploadguest', 'mod_miniapp'));
        app_files::get_upload_limit($cm, constants::VIEW_STUDENT);
    }

    /**
     * A backend that accepts files gets them in a new draft area of the user, up to its limit, under a clean name
     */
    public function test_upload_accepted(): void {
        global $CFG;
        $this->resetAfterTest();
        $config = json_encode(['questions' => [['id' => 'q', 'type' => 'file', 'accept' => ['*'], 'maxbytes' => 10]]]);
        [$cm, $student] = $this->create_activity(['backend' => 'questionnaire', 'backendconfig' => $config]);
        $this->setUser($student);
        $path = make_request_directory() . '/upload';
        file_put_contents($path, 'apple');

        $file = app_files::upload($cm, constants::VIEW_STUDENT, $path, 'fruit.txt');
        $this->assertSame(['draftid', 'filename', 'filesize', 'mimetype', 'url'], array_keys($file));
        $this->assertSame(['fruit.txt', 5, 'text/plain'], [$file['filename'], $file['filesize'], $file['mimetype']]);
        $this->assertSame('apple', app_files::get_draft_file($file['draftid'], 'fruit.txt')->get_content());
        $this->assertEquals($student->id, app_files::get_draft_file($file['draftid'], 'fruit.txt')->get_userid());

        // Only the activity that received the file finds it as an upload.
        $othermodule = $this->getDataGenerator()->create_module('miniapp', ['course' => $cm->course]);
        $othercm = get_fast_modinfo($cm->course)->get_cm($othermodule->cmid);
        $this->assertNotNull(app_files::get_uploaded_file($cm, $file['draftid'], 'fruit.txt'));
        $this->assertNull(app_files::get_uploaded_file($othercm, $file['draftid'], 'fruit.txt'));
        $this->assertNull(app_files::get_uploaded_file($cm, $this->create_draft('form.txt'), 'form.txt'));

        $this->assertSame('babb.png', app_files::upload($cm, constants::VIEW_STUDENT, $path, '<b>a</b>"b.png')['filename']);
        $this->assertSame('file', app_files::upload($cm, constants::VIEW_STUDENT, $path, '')['filename']);
        $other = app_files::upload($cm, constants::VIEW_STUDENT, $path, 'fruit.txt');
        $this->assertNotEquals($file['draftid'], $other['draftid']);

        file_put_contents($path, str_repeat('x', 11));
        try {
            app_files::upload($cm, constants::VIEW_STUDENT, $path, 'big.txt');
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertSame(get_string('dndmaxbytes', 'error', ['size' => display_size(10)]), $e->getMessage());
            $this->assertSame(error_codes::INVALID, error_codes::get($e));
        }
        $this->expectExceptionMessage(get_string('uploadnotaccepted', 'mod_miniapp'));
        app_files::upload($cm, constants::VIEW_TEACHER, $CFG->dirroot . '/mod/miniapp/tests/fixtures/fruit.txt', 'a.txt');
    }

    /**
     * The antivirus scans an upload: a file with a virus is refused and deleted, and no draft is created
     */
    public function test_upload_virus(): void {
        global $CFG, $USER;
        require_once($CFG->libdir . '/tests/fixtures/testable_antivirus.php');
        $this->resetAfterTest();
        // The testable scanner finds a virus in a file named FOUND.
        $CFG->antiviruses = 'testable';
        $this->redirectEmails();
        $config = json_encode(['questions' => [['id' => 'q', 'type' => 'file', 'accept' => ['*']]]]);
        [$cm, $student] = $this->create_activity(['backend' => 'questionnaire', 'backendconfig' => $config]);
        $this->setUser($student);
        $path = make_request_directory() . '/upload';
        file_put_contents($path, 'apple');
        $usercontextid = \context_user::instance($USER->id)->id;
        $drafts = fn() => count(get_file_storage()->get_area_files($usercontextid, 'user', 'draft', false, 'id', false));

        try {
            app_files::upload($cm, constants::VIEW_STUDENT, $path, 'FOUND');
            $this->fail('A file with a virus must be refused');
        } catch (\core\antivirus\scanner_exception $e) {
            $this->assertFileDoesNotExist($path);
        }
        $this->assertSame(0, $drafts());
        file_put_contents($path, 'apple');
        $this->assertSame('OK', app_files::upload($cm, constants::VIEW_STUDENT, $path, 'OK')['filename']);
        $this->assertSame(1, $drafts());
    }

    /**
     * Guests cannot upload: all guests share one draft area
     */
    public function test_upload_guest(): void {
        global $CFG;
        $this->resetAfterTest();
        [$cm] = $this->create_activity();
        $this->setGuestUser();
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('uploadguest', 'mod_miniapp'));
        app_files::upload($cm, constants::VIEW_STUDENT, $CFG->dirroot . '/mod/miniapp/tests/fixtures/fruit.txt', 'a.txt');
    }

    /**
     * A file is served to the owner of the attempt and to teachers who can see the participant; a draft file only to
     * its owner, in the activity where it was uploaded
     */
    public function test_get_served_file(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student1 = $generator->create_and_enrol($course, 'student');
        $student2 = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $editingteacher = $generator->create_and_enrol($course, 'editingteacher');
        $group1 = $generator->create_group(['courseid' => $course->id]);
        $group2 = $generator->create_group(['courseid' => $course->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student1->id]);
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $student2->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id, 'groupmode' => SEPARATEGROUPS]);
        $other = $generator->create_module('miniapp', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $othercm = get_fast_modinfo($course)->get_cm($other->cmid);

        $this->setUser($student1);
        $attempt1 = submissions::start($cm, $student1->id);
        app_files::add_from_draft($cm, $attempt1->id, $this->create_draft('a.txt', 'a'), 'a.txt');
        $otherattempt = submissions::start($othercm, $student1->id);
        app_files::add_from_draft($othercm, $otherattempt->id, $this->create_draft('c.txt', 'c'), 'c.txt');
        $draftid = $this->create_draft('d.txt', 'd', $cm);
        $otherdraftid = $this->create_draft('e.txt', 'e', $othercm);
        $formdraftid = $this->create_draft('f.txt', 'f');
        $this->setUser($student2);
        $attempt2 = submissions::start($cm, $student2->id);
        app_files::add_from_draft($cm, $attempt2->id, $this->create_draft('b.txt', 'b'), 'b.txt');

        $paths = [
            'a' => "submission/{$attempt1->id}/a.txt",
            'b' => "submission/{$attempt2->id}/b.txt",
            'c' => "submission/{$otherattempt->id}/c.txt",
            'd' => "draft/{$draftid}/d.txt",
            'e' => "draft/{$otherdraftid}/e.txt",
            'f' => "draft/{$formdraftid}/f.txt",
        ];
        $served = function () use ($cm, $paths): array {
            $result = [];
            foreach ($paths as $name => $path) {
                $file = app_files::get_served_file($cm, $path);
                if ($file) {
                    $result[] = $file->get_content();
                }
            }
            return $result;
        };
        $this->setUser($student1);
        $this->assertSame(['a', 'd'], $served());
        $this->setUser($student2);
        $this->assertSame(['b'], $served());
        $this->setUser($teacher);
        $this->assertSame(['a'], $served());
        $this->setUser($editingteacher);
        $this->assertSame(['a', 'b'], $served());

        $this->setUser($student1);
        $invalid = ["files/{$attempt1->id}/a.txt", "attempt/{$attempt1->id}/a.txt", "submission/x/a.txt",
            "submission/{$attempt1->id}", "submission/{$attempt1->id}/b.txt", '', "draft/{$draftid}/a.txt"];
        foreach ($invalid as $path) {
            $this->assertNull(app_files::get_served_file($cm, $path), $path);
        }
    }

    /**
     * The backend decides on a served file knowing its name; the files of the questionnaire are served as before
     */
    public function test_served_file_filename(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id, 'backend' => 'questionnaire']);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        $this->setUser($student);
        $attempt = submissions::start($cm, $student->id);
        app_files::add_from_draft($cm, $attempt->id, $this->create_draft('a.txt', 'a'), 'a.txt');

        $parameters = (new \ReflectionMethod(backend::class, 'can_view_app_file'))->getParameters();
        $this->assertSame(['cm', 'filearea', 'itemid', 'filename'], array_map(fn($p) => $p->getName(), $parameters));
        $this->assertSame('a', app_files::get_served_file($cm, "submission/{$attempt->id}/a.txt")->get_content());
    }

    /**
     * The files of the listed attempts are deleted, the others are kept
     */
    public function test_delete_for_attempts(): void {
        $this->resetAfterTest();
        [$cm, $student] = $this->create_activity();
        $other = $this->getDataGenerator()->create_and_enrol($cm->get_course(), 'student');
        $this->setUser($student);
        $first = submissions::start($cm, $student->id);
        app_files::add_from_draft($cm, $first->id, $this->create_draft('a.txt'), 'a.txt');
        $this->setUser($other);
        $second = submissions::start($cm, $other->id);
        app_files::add_from_draft($cm, $second->id, $this->create_draft('b.txt'), 'b.txt');

        app_files::delete_for_attempts($cm->context, []);
        $this->assertCount(1, app_files::get_files($cm, $first->id));
        app_files::delete_for_attempts($cm->context, [$first->id]);
        $this->assertSame([], app_files::get_files($cm, $first->id));
        $this->assertCount(1, app_files::get_files($cm, $second->id));
    }

    /**
     * The files of the items on the boards: another area, drafts kept until the commit, and several records at once
     */
    public function test_item_area(): void {
        $this->resetAfterTest();
        [$cm, $student] = $this->create_activity();
        $this->setUser($student);
        $draftid = $this->create_draft('photo.jpg', 'one');
        $file = app_files::add_from_draft($cm, 7, $draftid, 'photo.jpg', constants::ITEM_FILEAREA, false);
        $this->assertSame(
            [constants::ITEM_FILEAREA, 7, (int)$student->id, 'one'],
            [$file->get_filearea(), (int)$file->get_itemid(), (int)$file->get_userid(), $file->get_content()]
        );
        $this->assertNotNull(app_files::get_draft_file($draftid, 'photo.jpg'));
        $this->assertSame('photo (1).jpg', app_files::add_from_draft($cm, 7, $draftid, 'photo.jpg', constants::ITEM_FILEAREA)
            ->get_filename());
        $this->assertNull(app_files::get_draft_file($draftid, 'photo.jpg'));
        app_files::add_from_draft($cm, 8, $this->create_draft('b.txt'), 'b.txt', constants::ITEM_FILEAREA);

        // The default area stays the one of the submissions.
        $this->assertSame([], app_files::get_files($cm, 7));
        $this->assertSame(['photo (1).jpg', 'photo.jpg'], array_keys(app_files::get_files($cm, 7, constants::ITEM_FILEAREA)));
        $this->assertSame(
            [7 => ['photo (1).jpg', 'photo.jpg'], 8 => ['b.txt']],
            array_map('array_keys', app_files::get_files_for_records($cm, constants::ITEM_FILEAREA, [7, 8, 9]))
        );
        $this->assertSame([], app_files::get_files_for_records($cm, constants::ITEM_FILEAREA, []));

        app_files::delete_for_records($cm->context, constants::ITEM_FILEAREA, []);
        app_files::delete_for_records($cm->context, constants::ITEM_FILEAREA, [7]);
        $this->assertSame([], app_files::get_files($cm, 7, constants::ITEM_FILEAREA));
        $this->assertCount(1, app_files::get_files($cm, 8, constants::ITEM_FILEAREA));
    }
}
