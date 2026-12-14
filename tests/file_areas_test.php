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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use mod_miniapp\privacy\provider;

#[\PHPUnit\Framework\Attributes\CoversFunction('miniapp_reset_userdata')]
#[\PHPUnit\Framework\Attributes\CoversClass(\backup_miniapp_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_miniapp_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(app_files::class)]
/**
 * Every file area of the activity is reset, backed up, restored and deleted with the data of the users
 *
 * A new file area must be added to the lists in constants and get a file in add_app_files(), which fails until then.
 *
 * @covers     ::miniapp_reset_userdata
 * @covers     \backup_miniapp_activity_structure_step
 * @covers     \restore_miniapp_activity_structure_step
 * @covers     \mod_miniapp\privacy\provider
 * @covers     \mod_miniapp\app_files
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class file_areas_test extends \advanced_testcase {
    /**
     * The tables of the file areas of the app are user data, and no area is in both lists
     */
    public function test_lists(): void {
        $this->assertSame([], array_diff(constants::APP_FILEAREAS, constants::USER_DATA_TABLES));
        $this->assertSame([], array_intersect(array_keys(constants::APP_FILEAREAS), constants::ACTIVITY_FILEAREAS));
        $this->assertArrayNotHasKey('draft', constants::APP_FILEAREAS);
    }

    /**
     * Resetting the course deletes the files of the app and keeps the files of the activity
     */
    public function test_reset_userdata(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/miniapp/lib.php');
        $this->resetAfterTest();
        [$cm, $student1, $student2] = $this->create_activity();

        $this->assertSame($this->expected_files([$student1, $student2]), $this->get_files($cm));
        miniapp_reset_userdata((object)['courseid' => $cm->course, 'reset_miniapp_submissions' => 1]);
        $this->assertSame($this->expected_files([]), $this->get_files($cm));
    }

    /**
     * A backup with users restores every file, and one without users only the files of the activity
     */
    public function test_backup_restore(): void {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        [$cm, $student1, $student2] = $this->create_activity();
        $adminid = get_admin()->id;

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $cm->course,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $adminid
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $bc->execute_plan();
        $backupfile = $bc->get_results()['backup_destination'];
        $bc->destroy();
        $restore = function (bool $withusers) use ($backupfile, $cm, $adminid): \cm_info {
            $backupid = 'miniapp_fileareas_' . ($withusers ? 'users' : 'nousers');
            $backupfile->extract_to_pathname(
                get_file_packer('application/vnd.moodle.backup'),
                make_backup_temp_directory($backupid)
            );
            $courseid = \restore_dbops::create_new_course('Restored', 'R' . $backupid, $cm->get_course()->category);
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
            return reset($cms);
        };

        $this->assertSame($this->expected_files([$student1, $student2]), $this->get_files($restore(true)));
        $this->assertSame($this->expected_files([]), $this->get_files($restore(false)));
    }

    /**
     * Deleting the data of users deletes the files of their attempts with the default backend and keeps the files of
     * the items they wrote on a board, which are not theirs only; deleting the data of all users deletes every file of
     * the app, and keeps the files of the activity
     */
    public function test_privacy_delete(): void {
        $this->resetAfterTest();
        [$cm, $student1, $student2] = $this->create_activity();

        provider::delete_data_for_user(new approved_contextlist($student1, 'mod_miniapp', [$cm->context->id]));
        $this->assertSame($this->expected_files([$student2], [$student1, $student2]), $this->get_files($cm));
        $this->assertSame(
            [$student1->username . '.txt' => null, $student2->username . '.txt' => (int)$student2->id],
            $this->get_item_file_userids($cm)
        );
        provider::delete_data_for_users(new approved_userlist($cm->context, 'mod_miniapp', [$student2->id]));
        $this->assertSame($this->expected_files([], [$student1, $student2]), $this->get_files($cm));

        $this->add_app_files($cm, $student1);
        provider::delete_data_for_all_users_in_context($cm->context);
        $this->assertSame($this->expected_files([]), $this->get_files($cm));
    }

    /**
     * A course with an activity that has a file in each file area, of the activity and of the app for two students
     *
     * @return array [\cm_info $cm, \stdClass $student1, \stdClass $student2]
     */
    private function create_activity(): array {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student1 = $generator->create_and_enrol($course, 'student');
        $student2 = $generator->create_and_enrol($course, 'student');
        $miniapp = $generator->create_module('miniapp', ['course' => $course->id, 'backend' => 'collaboration',
            'backendconfig' => '{"collections": [{"id": "notes", "fields": {"t": {"type": "text"}}, "visible": ["t"]}]}']);
        $cm = get_fast_modinfo($course)->get_cm($miniapp->cmid);
        foreach (constants::ACTIVITY_FILEAREAS as $area) {
            $this->create_file($cm, $area, 0, 'activity.txt');
        }
        $this->add_app_files($cm, $student1);
        $this->add_app_files($cm, $student2);
        return [$cm, $student1, $student2];
    }

    /**
     * Adds a record and a file to each file area of the app, for a user
     *
     * @param \cm_info $cm
     * @param \stdClass $user
     */
    private function add_app_files(\cm_info $cm, \stdClass $user): void {
        global $DB;
        $boardid = $DB->get_field('miniapp_board', 'id', ['miniappid' => $cm->instance, 'groupid' => 0])
            ?: $DB->insert_record('miniapp_board', ['miniappid' => $cm->instance, 'groupid' => 0, 'timemodified' => time()]);
        $seq = $DB->count_records('miniapp_item') + 1;
        $itemids = [
            constants::SUBMISSION_FILEAREA => submissions::start($cm, $user->id)->id,
            constants::ITEM_FILEAREA => $DB->insert_record('miniapp_item', ['miniappid' => $cm->instance,
                'boardid' => $boardid, 'collection' => 'notes', 'itemkey' => 'k' . $seq, 'data' => '{}',
                'creatorid' => $user->id, 'authorid' => $user->id, 'seq' => $seq, 'timecreated' => time(),
                'timemodified' => time()]),
        ];
        $this->assertEqualsCanonicalizing(
            array_keys(constants::APP_FILEAREAS),
            array_keys($itemids),
            'Each file area of the app needs a file in this test'
        );
        foreach ($itemids as $area => $itemid) {
            $this->create_file($cm, $area, $itemid, $user->username . '.txt', (int)$user->id);
        }
    }

    /**
     * Creates a file of the activity
     *
     * @param \cm_info $cm
     * @param string $area
     * @param int $itemid
     * @param string $filename
     * @param int|null $userid the user who uploaded it
     */
    private function create_file(\cm_info $cm, string $area, int $itemid, string $filename, ?int $userid = null): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $cm->context->id,
            'component' => 'mod_miniapp',
            'filearea' => $area,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
            'userid' => $userid,
        ], $filename);
    }

    /**
     * The users who uploaded the files of the items on the boards of an activity
     *
     * @param \cm_info $cm
     * @return array filename => user id or null, sorted by filename
     */
    private function get_item_file_userids(\cm_info $cm): array {
        $files = get_file_storage()->get_area_files(
            $cm->context->id,
            'mod_miniapp',
            constants::ITEM_FILEAREA,
            false,
            'filename',
            false
        );
        $result = [];
        foreach ($files as $file) {
            $result[$file->get_filename()] = $file->get_userid() === null ? null : (int)$file->get_userid();
        }
        return $result;
    }

    /**
     * The files of the activity, and of the app for the users
     *
     * @param \stdClass[] $users the users whose files of the app are expected
     * @param \stdClass[]|null $itemusers the users whose files of board items are expected, if not $users
     * @return string[] AREA/FILENAME, sorted
     */
    private function expected_files(array $users, ?array $itemusers = null): array {
        $names = array_map(fn($area) => $area . '/activity.txt', constants::ACTIVITY_FILEAREAS);
        foreach (array_keys(constants::APP_FILEAREAS) as $area) {
            foreach ($area === constants::ITEM_FILEAREA ? ($itemusers ?? $users) : $users as $user) {
                $names[] = $area . '/' . $user->username . '.txt';
            }
        }
        sort($names);
        return $names;
    }

    /**
     * The files of an activity, in any file area
     *
     * The item id of each file of the app must be a record of the activity in the table of its area.
     *
     * @param \cm_info $cm
     * @return string[] AREA/FILENAME, sorted
     */
    private function get_files(\cm_info $cm): array {
        global $DB;
        $files = $DB->get_records_select(
            'files',
            "contextid = :contextid AND component = 'mod_miniapp' AND filename <> '.'",
            ['contextid' => $cm->context->id]
        );
        $names = [];
        foreach ($files as $file) {
            if ($table = constants::APP_FILEAREAS[$file->filearea] ?? null) {
                $params = ['id' => $file->itemid, 'miniappid' => $cm->instance];
                $this->assertTrue($DB->record_exists($table, $params), "$file->filearea/$file->filename");
            }
            $names[] = $file->filearea . '/' . $file->filename;
        }
        sort($names);
        return $names;
    }
}
