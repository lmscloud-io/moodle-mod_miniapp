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

/**
 * Backs up a course and restores it, for the tests of the restore of the user data
 *
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait backup_helper {
    /**
     * Backs up a course with its users
     *
     * @param \stdClass $course
     * @return \stored_file the backup
     */
    protected function backup(\stdClass $course): \stored_file {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            get_admin()->id
        );
        $bc->get_plan()->get_setting('users')->set_value(true);
        $bc->execute_plan();
        $backup = $bc->get_results()['backup_destination'];
        $bc->destroy();
        return $backup;
    }

    /**
     * Restores a backup with its users into a new course
     *
     * @param \stored_file $backup
     * @param bool $withgroups
     * @param callable|null $edit changes the XML of the mini app before the restore, as a teacher may edit a backup
     * @return \stdClass the new course
     */
    protected function restore(\stored_file $backup, bool $withgroups, ?callable $edit = null): \stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $backupid = 'miniapp_restore_' . random_string(8);
        $dir = make_backup_temp_directory($backupid);
        $backup->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $dir);
        if ($edit) {
            $path = glob($dir . '/activities/miniapp_*/miniapp.xml')[0];
            file_put_contents($path, $edit(file_get_contents($path)));
        }
        $courseid = \restore_dbops::create_new_course('Restored', 'R' . $backupid, \core_course_category::get_default()->id);
        $rc = new \restore_controller(
            $backupid,
            $courseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            get_admin()->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_value(true);
        $rc->get_plan()->get_setting('groups')->set_value($withgroups);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return get_course($courseid);
    }
}
