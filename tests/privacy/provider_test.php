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

namespace mod_miniapp\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_miniapp\submissions;
use mod_miniapp\constants;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\privacy\provider::class)]
/**
 * Tests for the privacy provider
 *
 * @covers     \mod_miniapp\privacy\provider
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var \stdClass */
    protected $course;
    /** @var \cm_info first activity */
    protected $cm1;
    /** @var \cm_info second activity */
    protected $cm2;
    /** @var \stdClass student with attempts in both activities */
    protected $student1;
    /** @var \stdClass student with an attempt and a key in the first activity */
    protected $student2;
    /** @var \stdClass student with only a key in the second activity */
    protected $student3;
    /** @var \stdClass teacher who graded the first attempt of the first student */
    protected $teacher;

    /**
     * Two activities, the first student has two attempts in the first and one in the second, the second student one
     * attempt in the first activity; a file in the first attempt of each activity of the first student, and in the
     * attempt of the second student; the keys of the files of the first activity for the first two students, and the
     * key of the uploads of the first activity for the first student and of the second activity for the
     * third student; a teacher graded the first attempt of the first student
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $miniapp1 = $generator->create_module('miniapp', ['course' => $this->course->id]);
        $miniapp2 = $generator->create_module('miniapp', ['course' => $this->course->id]);
        $modinfo = get_fast_modinfo($this->course);
        $this->cm1 = $modinfo->get_cm($miniapp1->cmid);
        $this->cm2 = $modinfo->get_cm($miniapp2->cmid);
        $this->student1 = $generator->create_and_enrol($this->course, 'student');
        $this->student2 = $generator->create_and_enrol($this->course, 'student');
        $this->student3 = $generator->create_and_enrol($this->course, 'student');
        $this->teacher = $generator->create_and_enrol($this->course, 'teacher');

        $attempt = submissions::start($this->cm1, $this->student1->id, ['answers' => ['q1' => 'a']]);
        $attempt = submissions::finish($this->cm1, $attempt, ['answers' => ['q1' => 'b']], 0.5);
        $DB->update_record('miniapp_submission', ['id' => $attempt->id, 'feedback' => 'Good',
            'graderid' => $this->teacher->id, 'timegraded' => time()]);
        $this->add_file($this->cm1, $attempt->id, 'one.txt');
        submissions::start($this->cm1, $this->student1->id, ['answers' => ['q1' => 'c']]);
        $this->add_file($this->cm2, submissions::start($this->cm2, $this->student1->id)->id, 'three.txt');
        $two = submissions::start($this->cm1, $this->student2->id, ['answers' => ['q1' => 'd']]);
        $this->add_file($this->cm1, $two->id, 'two.txt');
        create_user_key(constants::FILES_KEY_SCRIPT, $this->student1->id, $this->cm1->id, null, time() + DAYSECS);
        create_user_key(constants::FILES_KEY_SCRIPT, $this->student1->id, $this->cm1->id, null, time() + 2 * DAYSECS);
        create_user_key(constants::FILES_KEY_SCRIPT, $this->student2->id, $this->cm1->id, null, time() + DAYSECS);
        create_user_key(constants::FILES_KEY_SCRIPT, $this->student3->id, $this->cm2->id, null, time() + DAYSECS);
    }

    /**
     * Adds a file to an attempt
     *
     * @param \cm_info $cm
     * @param int $attemptid
     * @param string $filename
     */
    protected function add_file(\cm_info $cm, int $attemptid, string $filename): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $cm->context->id,
            'component' => 'mod_miniapp',
            'filearea' => constants::SUBMISSION_FILEAREA,
            'itemid' => $attemptid,
            'filepath' => '/',
            'filename' => $filename,
        ], $filename);
    }

    /**
     * Names of the files of the attempts of an activity
     *
     * @param \cm_info $cm
     * @return string[]
     */
    protected function get_filenames(\cm_info $cm): array {
        $fs = get_file_storage();
        $files = $fs->get_area_files($cm->context->id, 'mod_miniapp', constants::SUBMISSION_FILEAREA, false, 'filename', false);
        return array_values(array_map(fn($file) => $file->get_filename(), $files));
    }

    /**
     * Number of the keys of file.php in an activity
     *
     * @param \cm_info $cm
     * @param \stdClass|null $user only the keys of this user
     * @return int
     */
    protected function count_keys(\cm_info $cm, ?\stdClass $user = null): int {
        global $DB;
        $params = ['script' => constants::FILES_KEY_SCRIPT, 'instance' => $cm->id];
        return $DB->count_records('user_private_key', $params + ($user ? ['userid' => $user->id] : []));
    }

    /**
     * The attempts and the keys are described in the metadata
     */
    public function test_get_metadata(): void {
        $collection = provider::get_metadata(new collection('mod_miniapp'));
        $tables = [];
        foreach ($collection->get_collection() as $item) {
            $tables[$item->get_name()] = array_keys($item->get_privacy_fields());
        }
        $this->assertEqualsCanonicalizing(['userid', 'attempt', 'status', 'data', 'rawgrade', 'timecreated',
            'timemodified', 'timefinished', 'needsgrading', 'feedback', 'graderid', 'timegraded'], $tables['miniapp_submission']);
        $this->assertEqualsCanonicalizing(['userid', 'grade', 'feedback', 'released', 'graderdata', 'studentdata', 'graderid',
            'timegraded', 'timemodified'], $tables['miniapp_grade']);
        $this->assertArrayHasKey('core_userkey', $tables);
        $this->assertArrayHasKey('core_files', $tables);
    }

    /**
     * The contexts of a user are the activities where they have attempts or keys, or graded attempts
     */
    public function test_get_contexts_for_userid(): void {
        $contextids = provider::get_contexts_for_userid($this->student1->id)->get_contextids();
        $this->assertEqualsCanonicalizing([$this->cm1->context->id, $this->cm2->context->id], $contextids);
        $contextids = provider::get_contexts_for_userid($this->student2->id)->get_contextids();
        $this->assertEquals([$this->cm1->context->id], array_values($contextids));
        $contextids = provider::get_contexts_for_userid($this->student3->id)->get_contextids();
        $this->assertEquals([$this->cm2->context->id], array_values($contextids));
        $contextids = provider::get_contexts_for_userid($this->teacher->id)->get_contextids();
        $this->assertEquals([$this->cm1->context->id], array_values($contextids));
        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->assertEmpty(provider::get_contexts_for_userid($user->id)->get_contextids());
    }

    /**
     * The users of an activity are those with attempts or keys in it, and the graders of the attempts
     */
    public function test_get_users_in_context(): void {
        $userlist = new userlist($this->cm1->context, 'mod_miniapp');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing(
            [$this->student1->id, $this->student2->id, $this->teacher->id],
            $userlist->get_userids()
        );

        $userlist = new userlist($this->cm2->context, 'mod_miniapp');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$this->student1->id, $this->student3->id], $userlist->get_userids());

        $userlist = new userlist(\context_course::instance($this->course->id), 'mod_miniapp');
        provider::get_users_in_context($userlist);
        $this->assertEmpty($userlist->get_userids());
    }

    /**
     * Each attempt is exported with its decoded data, and the key of the user with them
     */
    public function test_export_user_data(): void {
        // The export runs as another user, who has a key too.
        $this->setAdminUser();
        create_user_key(constants::FILES_KEY_SCRIPT, get_admin()->id, $this->cm1->id, null, time() + DAYSECS);
        $this->export_context_data_for_user($this->student1->id, $this->cm1->context, 'mod_miniapp');
        $writer = writer::with_context($this->cm1->context);
        $this->assertTrue($writer->has_any_data());
        $this->assertEquals($this->cm1->name, $writer->get_data([])->name ?? null);

        $path = get_string('privacy:submissions', 'mod_miniapp');
        $first = $writer->get_data([$path, 1]);
        $this->assertEquals(1, $first->attempt);
        $this->assertEquals('finished', $first->status);
        $this->assertEquals(['answers' => ['q1' => 'b']], $first->data);
        $this->assertEquals(0.5, $first->rawgrade);
        $this->assertNotEmpty($first->timefinished);
        $this->assertEquals(get_string('no'), $first->needsgrading);
        $this->assertEquals('Good', $first->feedback);
        $this->assertNotEmpty($first->timegraded);
        $this->assertObjectNotHasProperty('graderid', $first);
        $second = $writer->get_data([$path, 2]);
        $this->assertEquals('inprogress', $second->status);
        $this->assertEquals(['answers' => ['q1' => 'c']], $second->data);
        $this->assertNull($second->rawgrade);
        $this->assertNull($second->timefinished);
        $this->assertNull($second->feedback);
        $this->assertNull($second->timegraded);

        // The other student's attempt is not exported.
        $this->assertEmpty($writer->get_data([$path, 3]));

        // The files of each attempt are with the attempt.
        $this->assertSame(['one.txt'], array_keys($writer->get_files([$path, 1])));
        $this->assertSame([], $writer->get_files([$path, 2]));

        $keys = $writer->get_related_data([], 'userkeys')->keys;
        $this->assertEqualsCanonicalizing(
            [constants::FILES_KEY_SCRIPT, constants::FILES_KEY_SCRIPT],
            array_column($keys, 'script')
        );
        $this->assertEquals([$this->cm1->id, $this->cm1->id], array_column($keys, 'instance'));

        // A user with only a key in the activity.
        $this->export_context_data_for_user($this->student3->id, $this->cm2->context, 'mod_miniapp');
        $writer = writer::with_context($this->cm2->context);
        $this->assertEquals($this->cm2->name, $writer->get_data([])->name ?? null);
        $this->assertCount(1, $writer->get_related_data([], 'userkeys')->keys);
        $this->assertEmpty($writer->get_data([$path, 1]));

        // The teacher gets the attempts they graded, without the answers.
        $attempt = submissions::get_attempt($this->cm1, $this->student1->id, 1);
        writer::reset();
        $this->export_context_data_for_user($this->teacher->id, $this->cm1->context, 'mod_miniapp');
        $writer = writer::with_context($this->cm1->context);
        $graded = $writer->get_data([get_string('privacy:gradedsubmissions', 'mod_miniapp'), $attempt->id]);
        $this->assertEquals(1, $graded->attempt);
        $this->assertEquals('Good', $graded->feedback);
        $this->assertNotEmpty($graded->timegraded);
        $this->assertObjectNotHasProperty('data', $graded);
        $this->assertEmpty($writer->get_data([$path, 1]));
    }

    /**
     * Deleting the data of a grader leaves the grading of the attempts, which belongs to the students
     */
    public function test_delete_grader_keeps_grading(): void {
        $attempt = submissions::get_attempt($this->cm1, $this->student1->id, 1);
        provider::delete_data_for_user(new approved_contextlist($this->teacher, 'mod_miniapp', [$this->cm1->context->id]));
        provider::delete_data_for_users(new approved_userlist($this->cm1->context, 'mod_miniapp', [$this->teacher->id]));
        $record = submissions::get_attempt($this->cm1, $this->student1->id, 1);
        $this->assertEquals($attempt, $record);
        $this->assertEquals($this->teacher->id, $record->graderid);
        $this->assertSame('Good', $record->feedback);
    }

    /**
     * Deleting the data of all users in a context deletes the attempts of that activity only
     */
    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;
        provider::delete_data_for_all_users_in_context($this->cm1->context);
        $this->assertEquals(0, $DB->count_records('miniapp_submission', ['miniappid' => $this->cm1->instance]));
        $this->assertEquals(1, $DB->count_records('miniapp_submission', ['miniappid' => $this->cm2->instance]));
        $this->assertSame([], $this->get_filenames($this->cm1));
        $this->assertSame(['three.txt'], $this->get_filenames($this->cm2));

        $this->assertEquals(0, $this->count_keys($this->cm1));
        $this->assertEquals(1, $this->count_keys($this->cm2));

        // The open pages of the activity move to new channels.
        $this->assertEquals(
            [$this->cm1->instance => 1, $this->cm2->instance => 0],
            $DB->get_records_menu('miniapp', [], 'id', 'id, channelversion')
        );

        // Another context does nothing.
        provider::delete_data_for_all_users_in_context(\context_course::instance($this->course->id));
        $this->assertEquals(1, $DB->count_records('miniapp_submission'));
        $this->assertEquals(1, $this->count_keys($this->cm2));
    }

    /**
     * Deleting the data of a user deletes their attempts and keys in the approved activities only
     */
    public function test_delete_data_for_user(): void {
        global $DB;
        $contextlist = new approved_contextlist($this->student1, 'mod_miniapp', [$this->cm1->context->id]);
        provider::delete_data_for_user($contextlist);
        $this->assertEquals(0, $DB->count_records(
            'miniapp_submission',
            ['miniappid' => $this->cm1->instance, 'userid' => $this->student1->id]
        ));
        $this->assertEquals(1, $DB->count_records(
            'miniapp_submission',
            ['miniappid' => $this->cm2->instance, 'userid' => $this->student1->id]
        ));
        $this->assertEquals(1, $DB->count_records('miniapp_submission', ['userid' => $this->student2->id]));
        $this->assertSame(['two.txt'], $this->get_filenames($this->cm1));
        $this->assertSame(['three.txt'], $this->get_filenames($this->cm2));
        $this->assertEquals(0, $this->count_keys($this->cm1, $this->student1));
        $this->assertEquals(1, $this->count_keys($this->cm1, $this->student2));
        $this->assertEquals(1, $this->count_keys($this->cm2, $this->student3));
    }

    /**
     * Deleting the data of several users in an activity deletes their attempts and keys in that activity only
     */
    public function test_delete_data_for_users(): void {
        global $DB;
        $userlist = new approved_userlist($this->cm1->context, 'mod_miniapp', [$this->student1->id]);
        provider::delete_data_for_users($userlist);
        $this->assertEquals(0, $DB->count_records(
            'miniapp_submission',
            ['miniappid' => $this->cm1->instance, 'userid' => $this->student1->id]
        ));
        $this->assertEquals(1, $DB->count_records(
            'miniapp_submission',
            ['miniappid' => $this->cm2->instance, 'userid' => $this->student1->id]
        ));
        $this->assertEquals(1, $DB->count_records('miniapp_submission', ['userid' => $this->student2->id]));
        $this->assertSame(['two.txt'], $this->get_filenames($this->cm1));
        $this->assertSame(['three.txt'], $this->get_filenames($this->cm2));
        $this->assertEquals(0, $this->count_keys($this->cm1, $this->student1));
        $this->assertEquals(1, $this->count_keys($this->cm1, $this->student2));
        $this->assertEquals(1, $this->count_keys($this->cm2, $this->student3));
    }

    /**
     * A grade from a teacher belongs to the student: it is exported for the student, its comment for the grader, and
     * deleted with the student's data only
     */
    public function test_grades(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $student = $generator->create_and_enrol($this->course, 'student');
        $grader = $generator->create_and_enrol($this->course, 'teacher');
        $this->setUser($grader);
        \mod_miniapp\grades::save($this->cm2, [
            ['userid' => $student->id, 'grade' => 0.6, 'feedback' => 'Fine', 'graderdata' => ['marker' => 1],
                'studentdata' => ['rubric' => [3, 2]]],
            ['userid' => $this->student3->id, 'grade' => 0.4, 'feedback' => 'Hidden'],
        ]);
        $this->setAdminUser();
        $record = $DB->get_record('miniapp_grade', ['miniappid' => $this->cm2->instance, 'userid' => $student->id]);
        $gradepath = [get_string('privacy:grade', 'mod_miniapp')];
        $export = function (\stdClass $user): \core_privacy\tests\request\content_writer {
            writer::reset();
            $this->export_context_data_for_user($user->id, $this->cm2->context, 'mod_miniapp');
            return writer::with_context($this->cm2->context);
        };

        foreach ([$student, $grader] as $user) {
            $contextids = provider::get_contexts_for_userid($user->id)->get_contextids();
            $this->assertEquals([$this->cm2->context->id], array_values($contextids));
        }
        $userlist = new userlist($this->cm2->context, 'mod_miniapp');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing(
            [$this->student1->id, $this->student3->id, $student->id, $grader->id],
            $userlist->get_userids()
        );

        // A draft: the student gets the data for the student only, and nothing without them.
        $exported = $export($student)->get_data($gradepath);
        $this->assertEquals((object)['grade' => null, 'feedback' => null, 'timegraded' => null,
            'studentdata' => (object)['rubric' => [3, 2]]], $exported);
        $this->assertEmpty($export($this->student3)->get_data($gradepath));

        // Released: the grade and the comment too, never the data of the graders.
        $this->setUser($grader);
        \mod_miniapp\grades::save($this->cm2, [['userid' => $student->id, 'released' => true]]);
        $this->setAdminUser();
        $record = $DB->get_record('miniapp_grade', ['id' => $record->id]);
        $exported = $export($student)->get_data($gradepath);
        $this->assertEquals(0.6, $exported->grade);
        $this->assertSame('Fine', $exported->feedback);
        $this->assertNotEmpty($exported->timegraded);
        $this->assertEquals((object)['rubric' => [3, 2]], $exported->studentdata);
        $this->assertSame(['grade', 'feedback', 'timegraded', 'studentdata'], array_keys((array)$exported));

        // The grader gets the grade, the comment and the time of the grades they gave.
        $writer = $export($grader);
        $given = $writer->get_data([get_string('privacy:gradesgiven', 'mod_miniapp'), $record->id]);
        $this->assertEquals(0.6, $given->grade);
        $this->assertSame('Fine', $given->feedback);
        $this->assertNotEmpty($given->timegraded);
        $this->assertSame(['grade', 'feedback', 'timegraded'], array_keys((array)$given));
        $this->assertEmpty($writer->get_data($gradepath));

        // A record without a grade exports no grade, not 0.
        $this->setUser($grader);
        \mod_miniapp\grades::save($this->cm2, [
            ['userid' => $this->student3->id, 'grade' => null, 'feedback' => null, 'studentdata' => ['note' => 'x']],
        ]);
        $this->setAdminUser();
        $exported = $export($this->student3)->get_data($gradepath);
        $this->assertNull($exported->grade);
        $this->assertEquals((object)['note' => 'x'], $exported->studentdata);

        // Deleting the data of the grader keeps the grades.
        provider::delete_data_for_user(new approved_contextlist($grader, 'mod_miniapp', [$this->cm2->context->id]));
        provider::delete_data_for_users(new approved_userlist($this->cm2->context, 'mod_miniapp', [$grader->id]));
        $this->assertEquals($record, $DB->get_record('miniapp_grade', ['id' => $record->id]));

        // Deleting the data of a student deletes their grade.
        provider::delete_data_for_user(new approved_contextlist($student, 'mod_miniapp', [$this->cm2->context->id]));
        $this->assertFalse($DB->record_exists('miniapp_grade', ['id' => $record->id]));
        provider::delete_data_for_users(new approved_userlist($this->cm2->context, 'mod_miniapp', [$this->student1->id]));
        $this->assertEquals(1, $DB->count_records('miniapp_grade'));
        provider::delete_data_for_users(new approved_userlist($this->cm2->context, 'mod_miniapp', [$this->student3->id]));
        $this->assertEquals(0, $DB->count_records('miniapp_grade'));

        // Deleting all the data of an activity deletes its grades.
        $this->setUser($grader);
        \mod_miniapp\grades::save($this->cm2, [['userid' => $student->id, 'grade' => 1.0]]);
        \mod_miniapp\grades::save($this->cm1, [['userid' => $student->id, 'grade' => 1.0]]);
        provider::delete_data_for_all_users_in_context($this->cm2->context);
        $this->assertEquals([$this->cm1->instance], $DB->get_fieldset('miniapp_grade', 'miniappid', []));
    }

    /**
     * The items on a board are found through their creator, their last author, the moderator who hid them and the log;
     * deleting a user takes the user off them and keeps them, also when the backend of the activity is missing
     */
    public function test_board_data(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $a = $generator->create_and_enrol($this->course, 'student');
        $b = $generator->create_and_enrol($this->course, 'student');
        $t = $generator->create_and_enrol($this->course, 'teacher');
        $miniapp = $generator->create_module('miniapp', ['course' => $this->course->id]);
        $missing = $generator->create_module('miniapp', ['course' => $this->course->id]);
        $DB->set_field('miniapp', 'backend', 'nosuchbackend', ['id' => $missing->id]);
        $cm = get_fast_modinfo($this->course->id)->get_cm($miniapp->cmid);
        $cmmissing = get_fast_modinfo($this->course->id)->get_cm($missing->cmid);
        $items = [];
        foreach ([$cm, $cmmissing] as $activity) {
            submissions::prepare_shared($activity, $a->id);
            $write = fn(string $key, \stdClass $user, string $text, string $action, int $time) => \mod_miniapp\boards::change(
                $activity,
                0,
                function (\mod_miniapp\board_change $change) use ($key, $user, $text, $action, $time) {
                    $item = $change->save_item('notes', $key, ['text' => $text], $user->id);
                    $change->add_log($item->id, 'notes', $user->id, $action, $time, ['text' => $text]);
                    return $item;
                }
            );
            $k1 = $write('k1', $a, 'by a', 'create', 100);
            get_file_storage()->create_file_from_string(['contextid' => $activity->context->id, 'component' => 'mod_miniapp',
                'filearea' => constants::ITEM_FILEAREA, 'itemid' => $k1->id, 'filepath' => '/', 'filename' => 'k1.txt',
                'userid' => $a->id], 'k1');
            $write('k1', $b, 'by b', 'update', 200);
            $k2 = $write('k2', $a, 'two', 'create', 300);
            get_file_storage()->create_file_from_string(['contextid' => $activity->context->id, 'component' => 'mod_miniapp',
                'filearea' => constants::ITEM_FILEAREA, 'itemid' => $k2->id, 'filepath' => '/', 'filename' => 'k2.txt',
                'userid' => $a->id], 'k2');
            \mod_miniapp\boards::change($activity, 0, fn(\mod_miniapp\board_change $change) => $change->set_state(
                $k2,
                constants::ITEM_HIDDEN,
                $t->id
            ));
            $items[$activity->id] = [$k1->id, $k2->id];
        }
        $this->setAdminUser();
        \mod_miniapp\grades::save($cm, [['userid' => $a->id, 'grade' => 0.5]]);
        [$k1, $k2] = $items[$cm->id];

        foreach ([$a, $b, $t] as $user) {
            $this->assertEqualsCanonicalizing(
                [$cm->context->id, $cmmissing->context->id],
                provider::get_contexts_for_userid($user->id)->get_contextids()
            );
        }
        $userlist = new userlist($cm->context, 'mod_miniapp');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $t->id, get_admin()->id], $userlist->get_userids());

        // The export of the creator has both items with their files and the log; the moderator's has the state of the
        // hidden item, without its content.
        $itemspath = get_string('privacy:items', 'mod_miniapp');
        $logpath = [get_string('privacy:log', 'mod_miniapp'), 'notes'];
        $this->export_context_data_for_user($a->id, $cm->context, 'mod_miniapp');
        $writer = writer::with_context($cm->context);
        $exported = $writer->get_data([$itemspath, 'notes', $k1]);
        $this->assertEquals((object)['text' => 'by b'], $exported->data);
        $this->assertSame(['active', 'Yes', 'No', 'No'], [$exported->state, $exported->createdbyyou, $exported->lastwrittenbyyou,
            $exported->statechangedbyyou]);
        $this->assertSame(['k1.txt'], array_keys($writer->get_files([$itemspath, 'notes', $k1])));
        $this->assertSame('hidden', $writer->get_data([$itemspath, 'notes', $k2])->state);
        $this->assertEquals((object)['text' => 'two'], $writer->get_data([$itemspath, 'notes', $k2])->data);
        $this->assertSame(['k2.txt'], array_keys($writer->get_files([$itemspath, 'notes', $k2])));
        $log = $writer->get_data($logpath)->entries;
        $this->assertSame(['create', 'create'], array_column($log, 'action'));
        $this->assertEquals([(object)['text' => 'by a'], (object)['text' => 'two']], array_column($log, 'data'));
        writer::reset();
        $this->export_context_data_for_user($t->id, $cm->context, 'mod_miniapp');
        $writer = writer::with_context($cm->context);
        $this->assertSame(['hidden', 'No', 'Yes'], [$writer->get_data([$itemspath, 'notes', $k2])->state,
            $writer->get_data([$itemspath, 'notes', $k2])->createdbyyou,
            $writer->get_data([$itemspath, 'notes', $k2])->statechangedbyyou]);
        $this->assertObjectNotHasProperty('data', $writer->get_data([$itemspath, 'notes', $k2]));
        $this->assertEmpty($writer->get_files([$itemspath, 'notes', $k2]));
        $this->assertEmpty($writer->get_data([$itemspath, 'notes', $k1]));
        $this->assertEmpty($writer->get_data($logpath));

        // Deleting the creator keeps the items, the file and the log, without the user.
        provider::delete_data_for_user(new approved_contextlist($a, 'mod_miniapp', [$cm->context->id,
            $cmmissing->context->id]));
        foreach ([$cm, $cmmissing] as $activity) {
            [$k1, $k2] = $items[$activity->id];
            $item1 = $DB->get_record('miniapp_item', ['id' => $k1]);
            $item2 = $DB->get_record('miniapp_item', ['id' => $k2]);
            $this->assertEquals([0, $b->id, 0, 0, $t->id], [$item1->creatorid, $item1->authorid, $item2->creatorid,
                $item2->authorid, $item2->stateuserid]);
            $this->assertEquals([0, $b->id, 0], $DB->get_fieldset_select(
                'miniapp_itemlog',
                'userid',
                'miniappid = ? ORDER BY id',
                [$activity->instance]
            ));
            $this->assertSame(['{"text":"by a"}', '{"text":"by b"}', '{"text":"two"}'], $DB->get_fieldset_select(
                'miniapp_itemlog',
                'data',
                'miniappid = ? ORDER BY id',
                [$activity->instance]
            ));
            $file = get_file_storage()->get_file(
                $activity->context->id,
                'mod_miniapp',
                constants::ITEM_FILEAREA,
                $k1,
                '/',
                'k1.txt'
            );
            $this->assertNull($file->get_userid());
            $this->assertFalse($DB->record_exists('miniapp_submission', ['miniappid' => $activity->instance]));
        }
        $this->assertFalse($DB->record_exists('miniapp_grade', ['miniappid' => $cm->instance]));
        $this->assertEqualsCanonicalizing(
            [$cm->context->id, $cmmissing->context->id],
            provider::get_contexts_for_userid($t->id)->get_contextids()
        );
        $this->assertEmpty(provider::get_contexts_for_userid($a->id)->get_contextids());
    }
}
