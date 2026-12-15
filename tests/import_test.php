<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_miniapp;

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_miniapp\import::class)]
/**
 * Tests for the import of the work and the grades of students, with the questionnaire for the work
 *
 * @covers     \mod_miniapp\import
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class import_test extends \advanced_testcase {
    /** @var \stdClass */
    protected \stdClass $course;

    /** @var \stdClass the teacher who imports */
    protected \stdClass $teacher;

    /**
     * Creates the course and the teacher, who may import
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/miniapp:importsubmissions', CAP_ALLOW, $roleid, \context_course::instance($this->course->id));
    }

    /**
     * Creates a questionnaire: a choice with 2 marks, an essay marked by hand out of 4 and an optional file
     *
     * @param array $settings more settings of the configuration
     * @param array $record more fields of the activity
     * @return array [\cm_info, record from the miniapp table]
     */
    protected function create_questionnaire(array $settings = [], array $record = []): array {
        global $DB;
        $config = json_encode(['questions' => [
            ['id' => 'fruit', 'type' => 'choice', 'options' => [['id' => 'a'], ['id' => 'c']],
                'grading' => ['maxgrade' => 2, 'correct' => ['a']]],
            ['id' => 'essay', 'type' => 'text', 'grading' => ['maxgrade' => 4, 'manual' => true]],
            ['id' => 'scan', 'type' => 'file', 'accept' => ['.txt'], 'optional' => true],
        ], 'maxattempts' => 2] + $settings);
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id,
            'backend' => 'questionnaire', 'backendconfig' => $config, 'grade' => 10] + $record);
        return [get_fast_modinfo($this->course)->get_cm($miniapp->cmid), $DB->get_record('miniapp', ['id' => $miniapp->id])];
    }

    /**
     * Creates a file in a new draft area of the current user
     *
     * @param string $filename
     * @return array the file as an answer lists it
     */
    protected static function upload(string $filename): array {
        global $USER;
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid, 'filepath' => '/',
            'filename' => $filename], 'content');
        return ['draftid' => $draftid, 'filename' => $filename];
    }

    /**
     * An entry of the import
     *
     * @param int $userid
     * @param array $data encoded to JSON
     * @param array $more groupid or time
     * @return array
     */
    protected static function entry(int $userid, array $data, array $more = []): array {
        return ['userid' => $userid, 'data' => json_encode($data)] + $more + ['groupid' => 0, 'time' => 0];
    }

    /**
     * The message of the exception of an import that must fail
     *
     * @param \cm_info $cm
     * @param \stdClass $miniapp
     * @param array[] $entries
     * @param array[] $grades
     * @return string
     */
    protected function refused(\cm_info $cm, \stdClass $miniapp, array $entries, array $grades = []): string {
        try {
            import::run($cm, $miniapp, $entries, $grades);
        } catch (\moodle_exception $e) {
            return $e->getMessage();
        }
        $this->fail('The import must fail');
    }

    /**
     * An entry becomes a finished attempt after the user's attempts, graded by the teacher, with its file and time;
     * it triggers its own event and no message, and the gradebook follows
     */
    public function test_import_attempts(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        [$cm, $miniapp] = $this->create_questionnaire();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        backend::create($miniapp)->handle_call(
            $cm,
            constants::VIEW_STUDENT,
            'save',
            ['answers' => ['fruit' => 'c', 'essay' => 'Mine'], 'finish' => true]
        );

        $this->setUser($this->teacher);
        $file = self::upload('scan.txt');
        $data = ['answers' => ['fruit' => 'a', 'essay' => 'On @@PLUGINFILE@@paper', 'scan' => [$file]],
            'marks' => ['essay' => ['mark' => 3, 'comment' => 'Good']], 'comment' => 'Well done'];
        $events = $this->redirectEvents();
        $messages = $this->redirectMessages();
        $result = import::run($cm, $miniapp, [self::entry($student->id, $data, ['time' => 1700000000])], []);
        $this->assertSame(['entries' => 1, 'grades' => 0], $result);

        $attempt = submissions::get_attempt($cm, $student->id, 2);
        $this->assertSame(constants::SUBMISSION_STATUS_FINISHED, $attempt->status);
        $this->assertEquals(1700000000, $attempt->timecreated);
        $this->assertEquals(1700000000, $attempt->timefinished);
        $this->assertEqualsWithDelta(5 / 6, (float)$attempt->rawgrade, 0.00001);
        $this->assertEquals(0, $attempt->needsgrading);
        $this->assertEquals($this->teacher->id, $attempt->graderid);
        $this->assertSame('Well done', $attempt->feedback);
        $stored = json_decode($attempt->data, true);
        $this->assertSame(['fruit' => 'a', 'essay' => 'On paper', 'scan' => [['filename' => 'scan.txt']]], $stored['answers']);
        $this->assertSame(['essay' => ['mark' => 3, 'comment' => 'Good']], $stored['grading']);
        $this->assertSame(['scan.txt'], array_keys(app_files::get_files($cm, (int)$attempt->id)));
        $this->assertNull(app_files::get_draft_file($file['draftid'], 'scan.txt'));

        $names = array_map(fn($event) => $event->eventname, array_filter(
            $events->get_events(),
            fn($event) => $event->component === 'mod_miniapp'
        ));
        $this->assertSame(['\\mod_miniapp\\event\\submission_imported'], array_values($names));
        $event = array_values(array_filter($events->get_events(), fn($e) => $e->component === 'mod_miniapp'))[0];
        $this->assertEquals($attempt->id, $event->objectid);
        $this->assertEquals($student->id, $event->relateduserid);
        $this->assertSame(0, $messages->count());

        $grades = grade_get_grades($this->course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertEqualsWithDelta(8.33333, (float)$grades->items[0]->grades[$student->id]->grade, 0.0001);
    }

    /**
     * Every entry and grade is checked before anything is stored: one problem stores nothing, and the message names
     * the entry or the grade
     */
    public function test_checks_before_storing(): void {
        global $DB;
        [$cm, $miniapp] = $this->create_questionnaire();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($this->teacher);
        $file = self::upload('scan.txt');
        $valid = self::entry($student->id, ['answers' => ['fruit' => 'a', 'essay' => 'x', 'scan' => [$file]]]);
        $count = fn() => $DB->count_records('miniapp_submission', ['miniappid' => $miniapp->id]);

        $error = $this->refused($cm, $miniapp, [$valid, self::entry($other->id, ['answers' => ['nope' => 1]])]);
        $this->assertSame('Entry 2: ' . get_string('unknownquestion', 'miniappbackend_questionnaire', 'nope'), $error);
        $this->assertSame(0, $count());
        $this->assertNotNull(app_files::get_draft_file($file['draftid'], 'scan.txt'));

        $error = $this->refused($cm, $miniapp, [$valid], [['userid' => $other->id, 'grade' => 11.0]]);
        $this->assertSame('Grade 1: ' . get_string('gradeoutofrange', 'mod_miniapp', 10), $error);
        $this->assertSame(0, $count());

        $outsider = $this->getDataGenerator()->create_user();
        $answers = ['answers' => ['fruit' => 'a', 'essay' => 'x']];
        $cases = [
            [self::entry($outsider->id, $answers), get_string('importunknownuser', 'mod_miniapp', $outsider->id)],
            [self::entry($student->id, $answers, ['time' => time() + 100]), get_string('importtime', 'mod_miniapp')],
            [['userid' => $student->id, 'data' => '{"answers"'], get_string('importdatainvalid', 'mod_miniapp')],
            [self::entry($student->id, ['answers' => ['fruit' => 'a']]),
                get_string('answersmissing', 'miniappbackend_questionnaire', 'essay')],
            [self::entry($student->id, ['answers' => ['fruit' => 'a', 'essay' => 'x', 'scan' => [['filename' => 'a.txt']]]]),
                get_string('valuefilenotfound', 'mod_miniapp', 'a.txt')],
            [self::entry($student->id, $answers + ['marks' => ['scan' => ['mark' => 1]]]),
                get_string('gradeunknownquestion', 'miniappbackend_questionnaire', 'scan')],
            [self::entry($student->id, $answers + ['finish' => true]),
                get_string('invalidimportdata', 'miniappbackend_questionnaire')],
        ];
        foreach ($cases as [$entry, $message]) {
            $this->assertSame('Entry 1: ' . $message, $this->refused($cm, $miniapp, [$entry]));
        }

        // The maximum number of attempts counts the entries of the import.
        $error = $this->refused($cm, $miniapp, [$valid, self::entry($student->id, $answers), self::entry($student->id, $answers)]);
        $this->assertSame('Entry 3: ' . get_string('noattemptsleft', 'miniappbackend_questionnaire'), $error);

        // An attempt in progress.
        $this->setUser($student);
        backend::create($miniapp)->handle_call($cm, constants::VIEW_STUDENT, 'save', ['answers' => ['fruit' => 'c']]);
        $this->setUser($this->teacher);
        $error = $this->refused($cm, $miniapp, [self::entry($student->id, $answers)]);
        $this->assertSame('Entry 1: ' . get_string('importinprogress', 'mod_miniapp', $student->id), $error);
        $this->assertSame(1, $count());
    }

    /**
     * The capabilities: the import needs its own, and grades or marks need the one to grade
     */
    public function test_capabilities(): void {
        global $DB;
        [$cm, $miniapp] = $this->create_questionnaire();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($this->teacher);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/miniapp:grade', CAP_PROHIBIT, $roleid, $cm->context);
        $answers = ['answers' => ['fruit' => 'a', 'essay' => 'x']];

        $this->assertSame(['entries' => 1, 'grades' => 0], import::run($cm, $miniapp, [self::entry($student->id, $answers)], []));
        $error = $this->refused($cm, $miniapp, [self::entry($student->id, $answers + ['comment' => 'Hi'])]);
        $capability = get_capability_string('mod/miniapp:grade');
        $this->assertSame('Entry 1: ' . get_string('nopermissions', 'error', $capability), $error);
        $this->expectException(\required_capability_exception::class);
        import::run($cm, $miniapp, [], [['userid' => $student->id, 'grade' => 5.0]]);
    }

    /**
     * Without the capability to import, nothing; an activity whose backend does not support it refuses the entries
     */
    public function test_not_allowed(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $miniapp = $this->getDataGenerator()->create_module('miniapp', ['course' => $this->course->id]);
        $cm = get_fast_modinfo($this->course)->get_cm($miniapp->cmid);
        $miniapp = $DB->get_record('miniapp', ['id' => $miniapp->id]);
        $this->setUser($this->teacher);
        $error = $this->refused($cm, $miniapp, [self::entry($student->id, ['answers' => []])]);
        $this->assertSame('Entry 1: ' . get_string('importnotsupported', 'mod_miniapp'), $error);

        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'teacher'));
        $this->expectException(\required_capability_exception::class);
        import::run($cm, $miniapp, [], []);
    }

    /**
     * Overall grades are saved as the call "setgrades" saves them: a field left out keeps its value, and a released
     * grade goes to the gradebook
     */
    public function test_import_grades(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        [$cm, $miniapp] = $this->create_questionnaire();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($this->teacher);
        grades::save($cm, [['userid' => $other->id, 'feedback' => 'Kept']]);

        $events = $this->redirectEvents();
        $result = import::run($cm, $miniapp, [], [
            ['userid' => $student->id, 'grade' => 7.5, 'comment' => 'Paper @@PLUGINFILE@@test', 'released' => true],
            ['userid' => $other->id, 'studentdata' => '{"rubric": [1, 2], "note": "@@FILEURL@@/x"}'],
        ]);
        $this->assertSame(['entries' => 0, 'grades' => 2], $result);
        $records = grades::get($miniapp->id);
        $this->assertEqualsWithDelta(0.75, (float)$records[$student->id]->grade, 0.00001);
        $this->assertEquals(1, $records[$student->id]->released);
        $this->assertSame('Paper test', $records[$student->id]->feedback);
        $this->assertSame('Kept', $records[$other->id]->feedback);
        $this->assertSame('{"rubric":[1,2],"note":"/x"}', $records[$other->id]->studentdata);
        $updated = array_filter($events->get_events(), fn($event) => $event instanceof event\grade_updated);
        $this->assertCount(2, $updated);
        $grades = grade_get_grades($this->course->id, 'mod', 'miniapp', $miniapp->id, $student->id);
        $this->assertEquals(7.5, (float)$grades->items[0]->grades[$student->id]->grade);

        $error = $this->refused($cm, $miniapp, [], [['userid' => $student->id, 'grade' => 1.0],
            ['userid' => $student->id, 'released' => false]]);
        $this->assertSame('Grade 2: ' . get_string('importgradeduplicate', 'mod_miniapp', $student->id), $error);
        $error = $this->refused($cm, $miniapp, [], [['userid' => $student->id, 'graderdata' => 'x']]);
        $this->assertSame('Grade 1: ' . get_string('importdatainvalid', 'mod_miniapp'), $error);
        $error = $this->refused($cm, $miniapp, [], [['userid' => $student->id, 'graderdata' => '[1]']]);
        $this->assertSame('Grade 1: ' . get_string('gradedatainvalid', 'mod_miniapp'), $error);
        $error = $this->refused($cm, $miniapp, [], [['userid' => $student->id]]);
        $this->assertSame('Grade 1: ' . get_string('invalidgradesdata', 'mod_miniapp'), $error);
    }

    /**
     * The group of an entry must be a group of its user that the teacher can see
     */
    public function test_groups(): void {
        [$cm, $miniapp] = $this->create_questionnaire(['maxattempts' => 0], ['groupmode' => SEPARATEGROUPS]);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $mine = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $notmine = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $mine->id, 'userid' => $student->id]);
        $this->setUser($this->teacher);
        $answers = ['answers' => ['fruit' => 'a', 'essay' => 'x']];

        $error = $this->refused($cm, $miniapp, [self::entry($student->id, $answers, ['groupid' => $notmine->id])]);
        $this->assertSame('Entry 1: ' . get_string('importgroup', 'mod_miniapp', $notmine->id), $error);
        $result = import::run($cm, $miniapp, [self::entry($student->id, $answers, ['groupid' => $mine->id])], []);
        $this->assertSame(1, $result['entries']);
    }
}
