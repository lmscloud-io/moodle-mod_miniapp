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

/**
 * Provides all the settings and steps to perform one complete backup of the activity
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_miniapp_activity_structure_step extends backup_activity_structure_step {
    /**
     * Backup structure
     */
    protected function define_structure() {

        // To know if we are including userinfo.
        $userinfo = $this->get_setting_value('userinfo');

        $miniapp = new backup_nested_element(
            'miniapp',
            ['id'],
            [
                'name', 'intro', 'introformat', 'content', 'teachercontent', 'backend', 'backendconfig',
                'displayconfig', 'grade', 'completionsubmit', 'timecreated', 'timemodified',
            ]
        );

        $submissions = new backup_nested_element('submissions');
        $submission = new backup_nested_element(
            'submission',
            ['id'],
            [
                'userid', 'attempt', 'status', 'data', 'rawgrade',
                'timecreated', 'timemodified', 'timefinished', 'needsgrading', 'feedback', 'graderid', 'timegraded',
            ]
        );

        $grades = new backup_nested_element('grades');
        $grade = new backup_nested_element('grade', ['id'], [
            'userid', 'grade', 'feedback', 'released', 'graderdata', 'studentdata', 'graderid', 'timegraded', 'timemodified',
        ]);

        // Build the tree.
        $miniapp->add_child($submissions);
        $submissions->add_child($submission);
        $miniapp->add_child($grades);
        $grades->add_child($grade);

        // Define sources.
        $miniapp->set_source_table('miniapp', ['id' => backup::VAR_ACTIVITYID]);
        if ($userinfo) {
            $submission->set_source_table('miniapp_submission', ['miniappid' => backup::VAR_PARENTID], 'id ASC');
            $grade->set_source_table('miniapp_grade', ['miniappid' => backup::VAR_PARENTID], 'id ASC');
        }

        // Define id annotations.
        $submission->annotate_ids('user', 'userid');
        $submission->annotate_ids('user', 'graderid');
        $grade->annotate_ids('user', 'userid');
        $grade->annotate_ids('user', 'graderid');

        // Define file annotations.
        $miniapp->annotate_files('mod_miniapp', 'intro', null);
        $miniapp->annotate_files('mod_miniapp', \mod_miniapp\constants::FILEAREA, null);
        $miniapp->annotate_files('mod_miniapp', \mod_miniapp\constants::ICON_FILEAREA, null);
        $submission->annotate_files('mod_miniapp', \mod_miniapp\constants::SUBMISSION_FILEAREA, 'id');

        // Return the root element (miniapp), wrapped into standard activity structure.
        return $this->prepare_activity_structure($miniapp);
    }
}
