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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/miniapp/tests/fixtures/backup_helper.php');

#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_add_instance')]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_update_instance')]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_delete_instance')]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_supports')]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_get_coursemodule_info')]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_reset_course_form_definition')]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_reset_course_form_defaults')]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_reset_userdata')]
#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_refresh_events')]
#[\PHPUnit\Framework\Attributes\CoversClass(\backup_miniapp_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_miniapp_activity_structure_step::class)]
/**
 * Tests for Mini app
 *
 * @covers     ::miniapp_add_instance
 * @covers     ::miniapp_update_instance
 * @covers     ::miniapp_delete_instance
 * @covers     ::miniapp_supports
 * @covers     ::miniapp_get_coursemodule_info
 * @covers     ::miniapp_reset_course_form_definition
 * @covers     ::miniapp_reset_course_form_defaults
 * @covers     ::miniapp_reset_userdata
 * @covers     ::miniapp_refresh_events
 * @covers     \backup_miniapp_activity_structure_step
 * @covers     \restore_miniapp_activity_structure_step
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lib_test extends \advanced_testcase {
    use backup_helper;

    /**
     * Test create and delete module
     */
    public function test_create_delete_module(): void {
        global $CFG, $DB;
        $this->resetAfterTest();

        // Disable recycle bin so we are testing module deletion and not backup.
        set_config('coursebinenable', 0, 'tool_recyclebin');

        // Create an instance of a module.
        $course = $this->getDataGenerator()->create_course();
        $mod = $this->getDataGenerator()->create_module(
            'miniapp',
            ['course' => $course->id]
        );
        $cm = get_coursemodule_from_instance('miniapp', $mod->id);

        // Assert it was created.
        $this->assertNotEmpty(\context_module::instance($mod->cmid));
        $this->assertEquals($mod->id, $cm->instance);
        $this->assertEquals('miniapp', $cm->modname);
        $this->assertEquals(1, $DB->count_records('miniapp', ['id' => $mod->id]));
        $this->assertEquals(1, $DB->count_records('course_modules', ['id' => $cm->id]));
        $DB->insert_record('miniapp_grade', ['miniappid' => $mod->id, 'userid' => 2, 'grade' => 1, 'graderid' => 2]);

        // Delete module.
        if ($CFG->branch < 502) {
            course_delete_module($cm->id);
        } else {
            \core_courseformat\formatactions::cm($course->id)->delete($cm->id);
        }
        $this->assertEquals(0, $DB->count_records('miniapp', ['id' => $mod->id]));
        $this->assertEquals(0, $DB->count_records('course_modules', ['id' => $cm->id]));
        $this->assertEquals(0, $DB->count_records('miniapp_grade', ['miniappid' => $mod->id]));
    }

    /**
     * Test module backup and restore by duplicating it
     */
    public function test_backup_restore(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        // Createa a module.
        $course = $this->getDataGenerator()->create_course();
        $mod = $this->getDataGenerator()->create_module(
            'miniapp',
            ['course' => $course->id, 'name' => 'My test module', 'timeopen' => 100000, 'timeclose' => 200000]
        );
        $cm = get_coursemodule_from_instance('miniapp', $mod->id);
        self::add_icon($mod->cmid, 'star.svg');

        // Duplicate the module - it will backup and restore this module.
        if ($CFG->branch < 502) {
            $cmnew = duplicate_module($course, $cm);
        } else {
            $cmnew = \core_courseformat\formatactions::cm($course->id)->duplicate($cm->id);
        }

        $this->assertNotNull($cmnew);
        $this->assertGreaterThan($cm->id, $cmnew->id);
        $this->assertGreaterThan($mod->id, $cmnew->instance);
        $this->assertEquals('miniapp', $cmnew->modname);

        $copy = $DB->get_record('miniapp', ['id' => $cmnew->instance]);
        $this->assertEquals(['My test module (copy)', 100000, 200000], [$copy->name, $copy->timeopen, $copy->timeclose]);
        $this->assertEquals(100000, $DB->get_field('event', 'timestart', ['modulename' => 'miniapp',
            'instance' => $cmnew->instance]));
        $files = get_file_storage()->get_area_files(\context_module::instance($cmnew->id)->id, 'mod_miniapp', 'icon', 0, '', false);
        $this->assertSame(['star.svg'], array_values(array_map(fn($file) => $file->get_filename(), $files)));
    }

    /**
     * A course backup with users keeps the attempts, the grades from teachers, the gradebook and the completion, and one
     * without users keeps only the files
     */
    public function test_backup_restore_userdata(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $student1 = $generator->create_and_enrol($course, 'student');
        $student2 = $generator->create_and_enrol($course, 'student');
        $mod = $generator->create_module('miniapp', [
            'course' => $course->id,
            'grade' => 10,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionsubmit' => 1,
        ]);
        self::add_icon($mod->cmid, 'star.svg');
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($mod->cmid)->id,
            'component' => 'mod_miniapp',
            'filearea' => constants::FILEAREA,
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'words.txt',
        ], 'hello');
        $cm = get_fast_modinfo($course)->get_cm($mod->cmid);
        submissions::finish($cm, submissions::start($cm, $student1->id), ['q1' => 'cat'], 0.5);
        submissions::start($cm, $student1->id, ['q1' => 'dog']);
        $graded = submissions::finish($cm, submissions::start($cm, $student2->id), ['q1' => 'fox'], 1.0);
        submissions::finish($cm, submissions::start($cm, $student2->id), ['q1' => 'owl'], null, true);
        // The grader is not enrolled in the course: the backup includes them because they graded an attempt.
        $grader = $generator->create_user();
        $DB->update_record('miniapp_submission', ['id' => $graded->id, 'feedback' => 'Fine', 'graderid' => $grader->id,
            'timegraded' => 12345]);
        // The grader also gave the first student a grade, which replaces the grade of their attempts.
        $DB->insert_record('miniapp_grade', ['miniappid' => $mod->id, 'userid' => $student1->id, 'grade' => 0.7,
            'feedback' => 'Seven', 'released' => 1, 'graderdata' => '{"marker":1}', 'studentdata' => '{"rubric":[3,2]}',
            'graderid' => $grader->id, 'timegraded' => 23456, 'timemodified' => 34567]);
        // The second student has data without a grade, which leaves the grade of their attempts.
        $DB->insert_record('miniapp_grade', ['miniappid' => $mod->id, 'userid' => $student2->id, 'grade' => null,
            'studentdata' => '{"note":"x"}', 'graderid' => 0, 'timegraded' => 0, 'timemodified' => 45678]);
        miniapp_update_grades($DB->get_record('miniapp', ['id' => $mod->id]), $student1->id);
        get_file_storage()->create_file_from_string([
            'contextid' => $cm->context->id,
            'component' => 'mod_miniapp',
            'filearea' => constants::SUBMISSION_FILEAREA,
            'itemid' => $graded->id,
            'filepath' => '/',
            'filename' => 'fox.jpg',
        ], 'fox');

        // Back up the course with the users, and restore it twice: with and without the users.
        $adminid = get_admin()->id;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $adminid
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $bc->execute_plan();
        $backupfile = $bc->get_results()['backup_destination'];
        $bc->destroy();
        $restore = function (bool $withusers) use ($backupfile, $course, $adminid): \cm_info {
            $backupid = 'miniapp_' . ($withusers ? 'users' : 'nousers');
            $packer = get_file_packer('application/vnd.moodle.backup');
            $backupfile->extract_to_pathname($packer, make_backup_temp_directory($backupid));
            $courseid = \restore_dbops::create_new_course('Restored', 'R' . $backupid, $course->category);
            $rc = new \restore_controller(
                $backupid,
                $courseid,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                $adminid,
                \backup::TARGET_NEW_COURSE
            );
            $rc->get_plan()->get_setting('users')->set_value($withusers);
            $this->assertTrue($rc->execute_precheck());
            $rc->execute_plan();
            $rc->destroy();
            $cms = get_fast_modinfo($courseid)->get_instances_of('miniapp');
            $this->assertCount(1, $cms);
            return reset($cms);
        };
        $files = function (\cm_info $cm): array {
            $areas = [constants::FILEAREA, constants::ICON_FILEAREA];
            $files = get_file_storage()->get_area_files($cm->context->id, 'mod_miniapp', $areas, false, 'itemid', false);
            $names = array_map(fn($file) => $file->get_filearea() . '/' . $file->get_filename(), $files);
            sort($names);
            return $names;
        };
        $attempts = function (\cm_info $cm) use ($DB): array {
            $records = $DB->get_records('miniapp_submission', ['miniappid' => $cm->instance], 'userid, attempt');
            return array_values(array_map(fn($a) => [
                $a->userid, $a->attempt, $a->status, submissions::decode($a->data),
                $a->rawgrade === null ? null : (float)$a->rawgrade, (bool)$a->timefinished,
                $a->needsgrading, $a->feedback, $a->graderid, $a->timegraded,
            ], $records));
        };
        $teachergrades = function (\cm_info $cm) use ($DB): array {
            $records = $DB->get_records('miniapp_grade', ['miniappid' => $cm->instance], 'userid');
            return array_values(array_map(fn($g) => [$g->userid, $g->grade === null ? null : (float)$g->grade, $g->feedback,
                $g->released, $g->graderdata, $g->studentdata, $g->graderid, $g->timegraded, $g->timemodified], $records));
        };
        $grades = function (\cm_info $cm) use ($student1, $student2): array {
            $grades = grade_get_grades($cm->course, 'mod', 'miniapp', $cm->instance, [$student1->id, $student2->id]);
            return array_map(fn($grade) => $grade->grade === null ? null : (float)$grade->grade, $grades->items[0]->grades);
        };
        $completion = function (\cm_info $cm) use ($student1, $student2): array {
            $info = new \completion_info($cm->get_course());
            return array_map(fn($user) => (int)$info->get_data($cm, false, $user->id)->completionstate, [$student1, $student2]);
        };

        $cmusers = $restore(true);
        $this->assertSame(['files/words.txt', 'icon/star.svg'], $files($cmusers));
        $this->assertEquals([
            [$student1->id, 1, constants::SUBMISSION_STATUS_FINISHED, ['q1' => 'cat'], 0.5, true, 0, null, 0, 0],
            [$student1->id, 2, constants::SUBMISSION_STATUS_INPROGRESS, ['q1' => 'dog'], null, false, 0, null, 0, 0],
            [$student2->id, 1, constants::SUBMISSION_STATUS_FINISHED, ['q1' => 'fox'], 1.0, true, 0, 'Fine', $grader->id, 12345],
            [$student2->id, 2, constants::SUBMISSION_STATUS_FINISHED, ['q1' => 'owl'], null, true, 1, null, 0, 0],
        ], $attempts($cmusers));
        $this->assertEquals([
            [$student1->id, 0.7, 'Seven', 1, '{"marker":1}', '{"rubric":[3,2]}', $grader->id, 23456, 34567],
            [$student2->id, null, null, 0, null, '{"note":"x"}', 0, 0, 45678],
        ], $teachergrades($cmusers));
        $this->assertSame([$student1->id => 7.0, $student2->id => 10.0], $grades($cmusers));
        $restored = submissions::get_attempt($cmusers, $student2->id, 1);
        $this->assertSame(['fox.jpg'], array_keys(app_files::get_files($cmusers, $restored->id)));
        $this->assertSame([COMPLETION_COMPLETE, COMPLETION_COMPLETE], $completion($cmusers));

        $cmnousers = $restore(false);
        $this->assertSame(['files/words.txt', 'icon/star.svg'], $files($cmnousers));
        $this->assertSame([], $attempts($cmnousers));
        $this->assertSame([], $teachergrades($cmnousers));
        $fs = get_file_storage();
        $this->assertSame([], $fs->get_area_files($cmnousers->context->id, 'mod_miniapp', constants::SUBMISSION_FILEAREA));
        $this->assertSame([$student1->id => null, $student2->id => null], $grades($cmnousers));
    }

    /**
     * A restore leaves out a second submission of the same user and attempt, a second grade of the same user, and the
     * submissions and grades of users that the backup does not have, as an edited backup may bring them; the display
     * settings keep only their texts
     */
    public function test_restore_edited_userdata(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student1 = $generator->create_and_enrol($course, 'student');
        $student2 = $generator->create_and_enrol($course, 'student');
        $mod = $generator->create_module('miniapp', ['course' => $course->id, 'grade' => 10]);
        $cm = get_fast_modinfo($course)->get_cm($mod->cmid);
        submissions::finish($cm, submissions::start($cm, $student1->id), ['q1' => 'cat'], 0.5);
        submissions::start($cm, $student2->id);
        foreach ([$student1, $student2] as $student) {
            $DB->insert_record('miniapp_grade', ['miniappid' => $mod->id, 'userid' => $student->id, 'grade' => 0.7,
                'feedback' => 'Seven']);
        }
        $displayconfig = '{"width": ["x"], "height": "300px", "studentviewlabel": 5}';
        $DB->set_field('miniapp', 'displayconfig', $displayconfig, ['id' => $mod->id]);

        // Each record of the first student comes twice, the copy with another comment, and the second student is
        // replaced by a user that the backup does not have.
        $edit = fn(string $xml) => preg_replace_callback(
            '~<(submission|grade) id="(\d+)">.*?</\1>(?=\s*(<\1 id=|</\1s>))~s',
            function (array $match) use ($student2): string {
                $student2tag = '<userid>' . $student2->id . '</userid>';
                if (str_contains($match[0], $student2tag)) {
                    return str_replace($student2tag, '<userid>999999</userid>', $match[0]);
                }
                $copy = preg_replace('~<feedback>.*?</feedback>~s', '<feedback>Copy</feedback>', $match[0]);
                return $match[0] . str_replace('id="' . $match[2] . '"', 'id="' . ($match[2] + 1000) . '"', $copy);
            },
            $xml
        );
        $restored = $this->restore($this->backup($course), true, $edit);

        $miniappid = current(get_fast_modinfo($restored)->get_instances_of('miniapp'))->instance;
        $records = fn(string $table) => array_values(array_map(
            fn($record) => [(int)$record->userid, $record->feedback],
            $DB->get_records('miniapp_' . $table, ['miniappid' => $miniappid], 'id', 'id, userid, feedback')
        ));
        $this->assertSame([[(int)$student1->id, null]], $records('submission'));
        $this->assertSame([[(int)$student1->id, 'Seven']], $records('grade'));
        $this->assertSame('{"height":"300px"}', $DB->get_field('miniapp', 'displayconfig', ['id' => $miniappid]));
    }

    /**
     * The HTML is stored with line feeds, whereas a browser sends carriage returns and line feeds
     */
    public function test_line_endings(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $mod = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'content' => "<p>One</p>\r\n<p>Two</p>", 'teachercontent' => "<p>Key</p>\r\n"]);
        $record = $DB->get_record('miniapp', ['id' => $mod->id]);
        $this->assertSame("<p>One</p>\n<p>Two</p>", $record->content);
        $this->assertSame("<p>Key</p>\n", $record->teachercontent);

        [$cm, , , $data] = get_moduleinfo_data(get_coursemodule_from_id('miniapp', $mod->cmid), $course);
        unset($data->gradepass);
        $data->content = "<p>Three</p>\r\n<p>Four</p>";
        update_moduleinfo($cm, $data, $course);
        $this->assertSame("<p>Three</p>\n<p>Four</p>", $DB->get_field('miniapp', 'content', ['id' => $mod->id]));
    }

    /**
     * The backend cannot be changed once the activity has user data; its configuration can
     */
    public function test_update_backend_locked(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $mod = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $update = function (array $changes) use ($course, $mod): void {
            [$cm, , , $data] = get_moduleinfo_data(get_coursemodule_from_id('miniapp', $mod->cmid), $course);
            unset($data->gradepass);
            update_moduleinfo($cm, (object)($changes + (array)$data), $course);
        };
        $stored = fn() => $DB->get_record('miniapp', ['id' => $mod->id], 'backend, backendconfig');

        $update(['backend' => 'questionnaire', 'backendconfig' => '{"questions": []}']);
        $this->assertSame('questionnaire', $stored()->backend);

        submissions::start(get_fast_modinfo($course)->get_cm($mod->cmid), $student->id);
        $update(['backendconfig' => '{"questions":[]}']);
        $this->assertSame('{"questions":[]}', $stored()->backendconfig);
        try {
            $update(['backend' => '']);
            $this->fail('The backend of an activity with user data must not change');
        } catch (\moodle_exception $e) {
            $this->assertSame('backendlocked', $e->errorcode);
        }
        $this->assertSame('questionnaire', $stored()->backend);
    }

    /**
     * Mini apps are interactive content
     */
    public function test_purpose(): void {
        $this->assertSame(MOD_PURPOSE_INTERACTIVECONTENT, plugin_supports('mod', 'miniapp', FEATURE_MOD_PURPOSE));
    }

    /**
     * An activity with its own icon shows it on the course page, painted in the colour of the activity type
     */
    public function test_icon(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $mod = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id]);
        $url = get_fast_modinfo($course)->get_cm($mod->cmid)->get_icon_url();
        $this->assertStringNotContainsString('/mod_miniapp/icon/', $url->out(false));

        $file = self::add_icon($mod->cmid, 'star.svg');
        rebuild_course_cache($course->id, true);
        $url = get_fast_modinfo($course)->get_cm($mod->cmid)->get_icon_url();
        $context = $file->get_contextid();
        $expected = \moodle_url::make_pluginfile_url($context, 'mod_miniapp', 'icon', $file->get_timemodified(), '/', 'star.svg');
        $this->assertSame($expected->out_omit_querystring(), $url->out_omit_querystring());
        $this->assertEquals(1, $url->get_param('filtericon'));
    }

    /**
     * Stores an icon for an activity
     *
     * @param int $cmid
     * @param string $filename
     * @return \stored_file
     */
    private static function add_icon(int $cmid, string $filename): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($cmid)->id,
            'component' => 'mod_miniapp',
            'filearea' => 'icon',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => $filename,
        ], '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8"/></svg>');
    }

    /**
     * The course reset form has the option to delete the attempts, ticked by default
     */
    public function test_reset_course_form(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/miniapp/lib.php');
        require_once($CFG->libdir . '/formslib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $mform = new \MoodleQuickForm('reset', 'post', '');
        miniapp_reset_course_form_definition($mform);
        $this->assertTrue($mform->elementExists('reset_miniapp_submissions'));
        $this->assertSame(['reset_miniapp_submissions' => 1], miniapp_reset_course_form_defaults($course));
    }

    /**
     * Resetting the course deletes the attempts of its mini apps, the grades from teachers and the gradebook grades, and
     * nothing in other courses
     */
    public function test_reset_userdata(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/miniapp/lib.php');
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        $user = $generator->create_and_enrol($course, 'student');
        $generator->enrol_user($user->id, $othercourse->id, 'student');
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id, 'grade' => 10]);
        $other = $generator->create_module('miniapp', ['course' => $othercourse->id, 'grade' => 10]);
        foreach ([[$course, $miniapp], [$othercourse, $other]] as [$c, $m]) {
            $cm = get_fast_modinfo($c)->get_cm($m->cmid);
            $attempt = submissions::finish($cm, submissions::start($cm, $user->id), null, 0.5);
            get_file_storage()->create_file_from_string([
                'contextid' => $cm->context->id,
                'component' => 'mod_miniapp',
                'filearea' => constants::SUBMISSION_FILEAREA,
                'itemid' => $attempt->id,
                'filepath' => '/',
                'filename' => 'a.txt',
            ], 'a');
        }
        $files = fn(\stdClass $m) => count(get_file_storage()->get_area_files(
            \context_module::instance($m->cmid)->id,
            'mod_miniapp',
            constants::SUBMISSION_FILEAREA,
            false,
            'id',
            false
        ));
        $grade = function (\stdClass $c, \stdClass $m) use ($user) {
            $grades = grade_get_grades($c->id, 'mod', 'miniapp', $m->id, $user->id);
            return $grades->items[0]->grades[$user->id]->grade;
        };
        $this->assertEquals(5, $grade($course, $miniapp));
        foreach ([$miniapp, $other] as $m) {
            $DB->insert_record('miniapp_grade', ['miniappid' => $m->id, 'userid' => $user->id, 'grade' => 1, 'graderid' => 2]);
        }

        // Nothing is deleted without the option.
        $this->assertSame([], miniapp_reset_userdata((object)['courseid' => $course->id]));
        $this->assertEquals(2, $DB->count_records('miniapp_submission'));

        $status = miniapp_reset_userdata((object)['courseid' => $course->id, 'reset_miniapp_submissions' => 1]);
        $this->assertCount(1, $status);
        $this->assertFalse($status[0]['error']);
        $this->assertEquals(0, $DB->count_records('miniapp_submission', ['miniappid' => $miniapp->id]));
        $this->assertEquals(0, $DB->count_records('miniapp_grade', ['miniappid' => $miniapp->id]));
        $this->assertEquals(1, $DB->count_records('miniapp_grade', ['miniappid' => $other->id]));
        $this->assertSame(0, $files($miniapp));
        $this->assertSame(1, $files($other));
        $this->assertNull($grade($course, $miniapp));
        $this->assertEquals(1, $DB->count_records('miniapp_submission', ['miniappid' => $other->id]));
        $this->assertEquals(5, $grade($othercourse, $other));

        // The open pages of the reset activity move to new channels.
        $this->assertEquals([$miniapp->id => 1, $other->id => 0], $DB->get_records_menu('miniapp', [], 'id', 'id, channelversion'));
    }

    /**
     * Resetting the course shifts the dates and the calendar events, also when it keeps the user data, and moves the open
     * pages of the activities with dates to new channels
     */
    public function test_reset_dates(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/miniapp/lib.php');
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $dated = $generator->create_module('miniapp', ['course' => $course->id, 'timeopen' => 100000, 'timeclose' => 200000]);
        $undated = $generator->create_module('miniapp', ['course' => $course->id]);

        $status = miniapp_reset_userdata((object)['courseid' => $course->id, 'timeshift' => 5000]);
        $this->assertSame([get_string('date')], array_column($status, 'item'));
        $this->assertEquals([105000, 205000, 1], array_values((array)$DB->get_record(
            'miniapp',
            ['id' => $dated->id],
            'timeopen, timeclose, channelversion'
        )));
        $this->assertEquals([0, 0, 0], array_values((array)$DB->get_record(
            'miniapp',
            ['id' => $undated->id],
            'timeopen, timeclose, channelversion'
        )));
        $this->assertEquals(105000, $DB->get_field('event', 'timestart', ['modulename' => 'miniapp', 'instance' => $dated->id]));

        // With the user data, every activity moves, once.
        miniapp_reset_userdata((object)['courseid' => $course->id, 'timeshift' => 5000, 'reset_miniapp_submissions' => 1]);
        $this->assertEquals([$dated->id => 2, $undated->id => 1], $DB->get_records_menu('miniapp', [], 'id', 'id, channelversion'));
    }

    /**
     * New dates move the open pages to new channels, unless only the closing time moves later while the activity is open
     */
    public function test_update_dates_channels(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $now = time();
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $course->id,
            'timeopen' => $now - 100, 'timeclose' => $now + 100]);
        $update = function (array $settings) use ($course, $miniapp, $DB): int {
            [, , , $data] = \get_moduleinfo_data(get_coursemodule_from_id('miniapp', $miniapp->cmid), $course);
            update_moduleinfo(get_coursemodule_from_id('miniapp', $miniapp->cmid), (object)($settings + (array)$data), $course);
            return (int)$DB->get_field('miniapp', 'channelversion', ['id' => $miniapp->id]);
        };
        $this->assertSame(0, $update(['name' => 'Renamed']));
        $this->assertSame(0, $update(['timeclose' => $now + 200]));
        $this->assertSame(1, $update(['timeclose' => $now + 150]));
        $this->assertSame(2, $update(['timeopen' => $now - 50]));
    }
}
