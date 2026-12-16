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
 * Data generator class
 *
 * @package    mod_miniapp
 * @category   test
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_miniapp_generator extends testing_module_generator {
    /**
     * Creates an instance, with the documents of the two views read from files when the record names them
     *
     * @param array|stdClass|null $record as for testing_module_generator, and contentfile and teachercontentfile: paths
     *     from the Moodle root of the files that become content and teachercontent, and activityfiles: comma-separated
     *     paths from the Moodle root of the files that become the files of the activity
     * @param array|null $options
     * @return stdClass
     */
    public function create_instance($record = null, ?array $options = null) {
        global $CFG;
        $record = (array)($record ?? []);
        foreach (['content', 'teachercontent'] as $field) {
            if (isset($record[$field . 'file'])) {
                $record[$field] = file_get_contents($CFG->dirroot . '/' . $record[$field . 'file']);
                unset($record[$field . 'file']);
            }
        }
        $activityfiles = array_filter(array_map('trim', explode(',', $record['activityfiles'] ?? '')));
        unset($record['activityfiles']);
        $instance = parent::create_instance($record, $options);
        $context = context_module::instance($instance->cmid);
        foreach ($activityfiles as $path) {
            get_file_storage()->create_file_from_pathname([
                'contextid' => $context->id,
                'component' => 'mod_miniapp',
                'filearea' => \mod_miniapp\constants::FILEAREA,
                'itemid' => 0,
                'filepath' => '/',
                'filename' => basename($path),
            ], $CFG->dirroot . '/' . $path);
        }
        return $instance;
    }
}
