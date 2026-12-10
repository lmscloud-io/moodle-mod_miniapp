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
 * Callback implementations for Mini app
 *
 * Documentation: {@link https://moodledev.io/docs/apis/plugintypes/mod}
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * List of features supported in module
 *
 * @param string $feature FEATURE_xx constant for requested feature
 * @return mixed True if module supports feature, false if not, null if doesn't know or string for the module purpose.
 */
function miniapp_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
            return true;
        case FEATURE_SHOW_DESCRIPTION:
            return true;
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
            return true;
        case FEATURE_COMPLETION_HAS_RULES:
            return true;
        case FEATURE_GROUPS:
            return true;
        case FEATURE_GROUPINGS:
            return true;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_INTERACTIVECONTENT;
        default:
            return null;
    }
}

/**
 * Add Mini app instance
 *
 * Given an object containing all the necessary data, (defined by the form in mod_form.php)
 * this function will create a new instance and return the id of the instance
 *
 * @param stdClass $moduleinstance form data
 * @param mod_miniapp_mod_form $form the form
 * @return int new instance id
 */
function miniapp_add_instance($moduleinstance, $form = null) {
    global $DB;

    $moduleinstance->timecreated = time();
    $moduleinstance->timemodified = time();
    $moduleinstance->displayconfig = miniapp_encode_displayconfig($moduleinstance);
    miniapp_normalise_line_endings($moduleinstance);

    $id = $DB->insert_record('miniapp', $moduleinstance);
    $moduleinstance->id = $id;
    miniapp_save_files($moduleinstance);
    miniapp_grade_item_update($moduleinstance);
    \mod_miniapp\dates::update_event($DB->get_record('miniapp', ['id' => $id], '*', MUST_EXIST), $moduleinstance->coursemodule);

    $completiontimeexpected = !empty($moduleinstance->completionexpected) ? $moduleinstance->completionexpected : null;
    \core_completion\api::update_completion_date_event(
        $moduleinstance->coursemodule,
        'miniapp',
        $id,
        $completiontimeexpected
    );
    return $id;
}

/**
 * Updates an instance of the Mini app in the database.
 *
 * Given an object containing all the necessary data (defined in mod_form.php),
 * this function will update an existing instance with new data.
 *
 * @param stdClass $moduleinstance An object from the form in mod_form.php
 * @param mod_miniapp_mod_form $form The form
 * @return bool True if successful, false otherwis
 */
function miniapp_update_instance($moduleinstance, $form = null) {
    global $DB;

    $moduleinstance->timemodified = time();
    $moduleinstance->id = $moduleinstance->instance;
    $moduleinstance->displayconfig = miniapp_encode_displayconfig($moduleinstance);
    miniapp_normalise_line_endings($moduleinstance);

    $old = $DB->get_record('miniapp', ['id' => $moduleinstance->id], '*', MUST_EXIST);
    unset($moduleinstance->channelversion);
    $backend = (string)($moduleinstance->backend ?? $old->backend);
    \mod_miniapp\user_data::check_backend_change($old->id, (string)$old->backend, $backend);
    $DB->update_record('miniapp', $moduleinstance);
    miniapp_save_files($moduleinstance);

    // A new configuration may change the scores of the attempts, and a new maximum grade the gradebook grades.
    $record = $DB->get_record('miniapp', ['id' => $moduleinstance->id], '*', MUST_EXIST);
    $record->cmidnumber = $moduleinstance->cmidnumber ?? null;
    if ($old->backend !== $record->backend || $old->backendconfig !== $record->backendconfig) {
        \mod_miniapp\backend::create($record)->regrade();
    }
    miniapp_update_grades($record);

    \mod_miniapp\dates::update_event($record, $moduleinstance->coursemodule);
    $moved = \mod_miniapp\dates::changes_channels($old, $record);
    if ($moved || \mod_miniapp\backend::create($record)->changes_channels($old, $record)) {
        $cm = get_fast_modinfo($record->course)->get_cm($moduleinstance->coursemodule);
        \mod_miniapp\boards::move_channels($cm, $old);
    }

    $completiontimeexpected = !empty($moduleinstance->completionexpected) ? $moduleinstance->completionexpected : null;
    \core_completion\api::update_completion_date_event(
        $moduleinstance->coursemodule,
        'miniapp',
        $moduleinstance->id,
        $completiontimeexpected
    );

    return true;
}

/**
 * Converts the line endings of the HTML documents in the form data to line feeds
 *
 * @param stdClass $moduleinstance form data
 */
function miniapp_normalise_line_endings(stdClass $moduleinstance): void {
    foreach (['content', 'teachercontent'] as $field) {
        if (isset($moduleinstance->$field)) {
            $moduleinstance->$field = str_replace("\r\n", "\n", $moduleinstance->$field);
        }
    }
}

/**
 * Packs the display options from the form data into JSON
 *
 * @param stdClass $moduleinstance form data, the options that are not in it keep the values from its displayconfig
 * @return string
 */
function miniapp_encode_displayconfig(stdClass $moduleinstance): string {
    $displayconfig = json_decode($moduleinstance->displayconfig ?? '', true) ?: [];
    $displayconfig['width'] = $moduleinstance->width ?? $displayconfig['width'] ?? \mod_miniapp\constants::DEFAULT_WIDTH;
    $displayconfig['height'] = $moduleinstance->height ?? $displayconfig['height'] ?? \mod_miniapp\constants::DEFAULT_HEIGHT;
    // The texts of the buttons that switch between the views, left out when they are the default ones.
    foreach (['studentviewlabel', 'teacherviewlabel'] as $key) {
        $label = trim((string)($moduleinstance->$key ?? $displayconfig[$key] ?? ''));
        if ($label === '') {
            unset($displayconfig[$key]);
        } else {
            $displayconfig[$key] = $label;
        }
    }
    return json_encode($displayconfig);
}

/**
 * Saves the files from the file managers in the form
 *
 * @param stdClass $moduleinstance form data, the files and icon properties are the draft item ids of the file managers;
 *     a draft area replaces all files of its file area
 */
function miniapp_save_files(stdClass $moduleinstance): void {
    global $CFG;
    require_once($CFG->libdir . '/filelib.php');
    $context = context_module::instance($moduleinstance->coursemodule);
    if (isset($moduleinstance->files)) {
        file_save_draft_area_files(
            $moduleinstance->files,
            $context->id,
            'mod_miniapp',
            \mod_miniapp\constants::FILEAREA,
            0,
            \mod_miniapp\files::OPTIONS
        );
    }
    if (isset($moduleinstance->icon)) {
        file_save_draft_area_files(
            $moduleinstance->icon,
            $context->id,
            'mod_miniapp',
            \mod_miniapp\constants::ICON_FILEAREA,
            0,
            \mod_miniapp\files::ICON_OPTIONS
        );
    }
}

/**
 * Removes an instance of the Mini app from the database.
 *
 * @param int $id Id of the module instance
 * @return bool True if successful, false otherwise
 */
function miniapp_delete_instance($id) {
    global $DB;

    $record = $DB->get_record('miniapp', ['id' => $id]);
    if (!$record) {
        return false;
    }

    // Delete all calendar events.
    $events = $DB->get_records('event', ['modulename' => 'miniapp', 'instance' => $record->id]);
    foreach ($events as $event) {
        calendar_event::load($event)->delete();
    }

    // Delete the user keys for the files. The files are deleted with the context.
    if ($cm = get_coursemodule_from_instance('miniapp', $id)) {
        \mod_miniapp\files::delete_user_keys($cm->id);
    }

    // Delete the grade item, the user data and the instance.
    miniapp_grade_item_delete($record);
    foreach (\mod_miniapp\constants::USER_DATA_TABLES as $table) {
        $DB->delete_records($table, ['miniappid' => $id]);
    }
    $DB->delete_records('miniapp', ['id' => $id]);

    return true;
}

/**
 * Returns the information about the course module that is cached in the course modinfo
 *
 * @param stdClass $coursemodule record from the course_modules table
 * @return cached_cm_info|false
 */
function miniapp_get_coursemodule_info($coursemodule) {
    global $DB;

    $fields = 'id, name, intro, introformat, completionsubmit, timeopen, timeclose';
    if (!$miniapp = $DB->get_record('miniapp', ['id' => $coursemodule->instance], $fields)) {
        return false;
    }

    $result = new cached_cm_info();
    $result->name = $miniapp->name;

    // The icon of the activity, painted in the colour of the activity type like the standard icons.
    if ($iconurl = \mod_miniapp\files::get_icon_url(context_module::instance($coursemodule->id))) {
        $result->iconurl = $iconurl;
        $result->customdata['filtericon'] = true;
    }

    if ($coursemodule->showdescription) {
        // Convert intro to html. Do not filter cached version, filters run at display time.
        $result->content = format_module_intro('miniapp', $miniapp, $coursemodule->id, false);
    }

    // The dates for the course page and the activity header, see \mod_miniapp\dates.
    foreach (['timeopen', 'timeclose'] as $field) {
        if ($miniapp->$field) {
            $result->customdata[$field] = (int)$miniapp->$field;
        }
    }

    // Populate the custom completion rules as key => value pairs, but only if the completion mode is 'automatic'.
    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $result->customdata['customcompletionrules']['completionsubmit'] = $miniapp->completionsubmit;
    }

    return $result;
}

/**
 * Creates or updates the grade item for the given mini app instance
 *
 * @param stdClass $miniapp record from the miniapp table, may have the extra cmidnumber property
 * @param array|string|null $grades grades to save, 'reset' to reset the grades, null to only update the grade item
 * @return int GRADE_UPDATE_OK, GRADE_UPDATE_FAILED, GRADE_UPDATE_MULTIPLE or GRADE_UPDATE_ITEM_LOCKED
 */
function miniapp_grade_item_update($miniapp, $grades = null) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    $item = ['itemname' => clean_param($miniapp->name, PARAM_NOTAGS)];
    if (isset($miniapp->cmidnumber)) {
        $item['idnumber'] = $miniapp->cmidnumber;
    }

    $grade = (int)($miniapp->grade ?? 0);
    if ($grade > 0) {
        $item['gradetype'] = GRADE_TYPE_VALUE;
        $item['grademax'] = $grade;
        $item['grademin'] = 0;
    } else if ($grade < 0) {
        $item['gradetype'] = GRADE_TYPE_SCALE;
        $item['scaleid'] = -$grade;
    } else {
        $item['gradetype'] = GRADE_TYPE_NONE;
    }

    if ($grades === 'reset') {
        $item['reset'] = true;
        $grades = null;
    }

    return grade_update('mod/miniapp', $miniapp->course, 'mod', 'miniapp', $miniapp->id, 0, $grades, $item);
}

/**
 * Deletes the grade item for the given mini app instance
 *
 * @param stdClass $miniapp record from the miniapp table
 * @return int GRADE_UPDATE_OK or GRADE_UPDATE_FAILED
 */
function miniapp_grade_item_delete($miniapp) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    return grade_update('mod/miniapp', $miniapp->course, 'mod', 'miniapp', $miniapp->id, 0, null, ['deleted' => 1]);
}

/**
 * Updates the grades in the gradebook from the grades that teachers gave, or else the scores of the finished attempts
 *
 * Only an activity graded in points gets grades; with a scale, teachers grade in the gradebook.
 *
 * @param stdClass $miniapp record from the miniapp table, may have the extra cmidnumber property
 * @param int $userid update grade of this user only, 0 for all users
 * @param bool $nullifnone if a single user is specified and $nullifnone is true a grade item with a null rawgrade will be inserted
 */
function miniapp_update_grades($miniapp, $userid = 0, $nullifnone = true) {
    if ($grades = \mod_miniapp\submissions::get_user_grades($miniapp, (int)$userid)) {
        miniapp_grade_item_update($miniapp, $grades);
    } else if ($userid && $nullifnone && (int)($miniapp->grade ?? 0) > 0) {
        miniapp_grade_item_update($miniapp, [$userid => (object)['userid' => $userid, 'rawgrade' => null, 'feedback' => null]]);
    } else {
        miniapp_grade_item_update($miniapp);
    }
}

/**
 * Checks if the scale is used by the given mini app instance
 *
 * @param int $miniappid id of the mini app instance
 * @param int $scaleid id of the scale
 * @return bool
 */
function miniapp_scale_used($miniappid, $scaleid) {
    global $DB;
    return $scaleid && $DB->record_exists('miniapp', ['id' => $miniappid, 'grade' => -$scaleid]);
}

/**
 * Checks if the scale is used by any mini app instance
 *
 * @param int $scaleid id of the scale
 * @return bool
 */
function miniapp_scale_used_anywhere($scaleid) {
    global $DB;
    return $scaleid && $DB->record_exists('miniapp', ['grade' => -$scaleid]);
}

/**
 * Adds the option to delete the attempts to the course reset form
 *
 * @param MoodleQuickForm $mform
 */
function miniapp_reset_course_form_definition(&$mform) {
    $mform->addElement('header', 'miniappheader', get_string('modulenameplural', 'mod_miniapp'));
    $mform->addElement('advcheckbox', 'reset_miniapp_submissions', get_string('resetsubmissions', 'mod_miniapp'));
}

/**
 * Defaults of the course reset form
 *
 * @param stdClass $course
 * @return array
 */
function miniapp_reset_course_form_defaults($course) {
    return ['reset_miniapp_submissions' => 1];
}

/**
 * Deletes the user data in the mini apps of the course and their grades, if the course reset asks for it, and shifts
 * their dates
 *
 * The open pages of each activity whose user data or dates change move to new channels.
 *
 * @param stdClass $data the data submitted from the course reset form, with courseid and timeshift
 * @return array status of each step, with component, item and error
 */
function miniapp_reset_userdata($data) {
    global $DB;
    $status = [];
    $miniapps = $DB->get_records('miniapp', ['course' => $data->courseid]);
    $moved = [];
    if (!empty($data->reset_miniapp_submissions)) {
        $moved = $miniapps;
        foreach ($moved as $miniapp) {
            $miniapp->boards = $DB->get_records('miniapp_board', ['miniappid' => $miniapp->id]);
        }
        foreach (get_fast_modinfo($data->courseid)->get_instances_of('miniapp') as $cm) {
            \mod_miniapp\app_files::delete_all($cm->context);
        }
        foreach (\mod_miniapp\constants::USER_DATA_TABLES as $table) {
            $DB->delete_records_select(
                $table,
                'miniappid IN (SELECT id FROM {miniapp} WHERE course = :courseid)',
                ['courseid' => $data->courseid]
            );
        }
        if (empty($data->reset_gradebook_grades)) {
            $graded = $DB->get_records_sql(
                "SELECT m.*, cm.idnumber AS cmidnumber
                   FROM {miniapp} m
                   JOIN {course_modules} cm ON cm.instance = m.id
                   JOIN {modules} md ON md.id = cm.module AND md.name = :modname
                  WHERE m.course = :courseid",
                ['modname' => 'miniapp', 'courseid' => $data->courseid]
            );
            foreach ($graded as $miniapp) {
                miniapp_grade_item_update($miniapp, 'reset');
            }
        }
        $status[] = [
            'component' => get_string('modulenameplural', 'mod_miniapp'),
            'item' => get_string('resetsubmissions', 'mod_miniapp'),
            'error' => false,
        ];
    }
    if (!empty($data->timeshift)) {
        shift_course_mod_dates('miniapp', ['timeopen', 'timeclose'], $data->timeshift, $data->courseid);
        miniapp_refresh_events($data->courseid);
        foreach ($miniapps as $miniapp) {
            if (($miniapp->timeopen || $miniapp->timeclose) && !isset($moved[$miniapp->id])) {
                $moved[$miniapp->id] = $miniapp;
            }
        }
        $status[] = [
            'component' => get_string('modulenameplural', 'mod_miniapp'),
            'item' => get_string('date'),
            'error' => false,
        ];
    }
    $cms = get_fast_modinfo($data->courseid)->get_instances_of('miniapp');
    foreach ($moved as $miniapp) {
        if (isset($cms[$miniapp->id])) {
            \mod_miniapp\boards::move_channels($cms[$miniapp->id], $miniapp, $miniapp->boards ?? null);
        }
    }
    return $status;
}

/**
 * Creates, updates or deletes the calendar events of the mini apps, see \mod_miniapp\dates::update_event()
 *
 * @param int $courseid 0 for every course
 * @param int|stdClass|null $instance one activity, by its id or its record
 * @param int|stdClass|null $cm not used
 * @return bool
 */
function miniapp_refresh_events($courseid = 0, $instance = null, $cm = null) {
    global $DB;
    if ($instance !== null) {
        $miniapps = [is_object($instance) ? $instance : $DB->get_record('miniapp', ['id' => $instance], '*', MUST_EXIST)];
    } else {
        $miniapps = $DB->get_records('miniapp', $courseid ? ['course' => $courseid] : []);
    }
    foreach ($miniapps as $miniapp) {
        if ($cm = get_coursemodule_from_instance('miniapp', $miniapp->id, $miniapp->course)) {
            \mod_miniapp\dates::update_event($miniapp, $cm->id);
        }
    }
    return true;
}

/**
 * The action of the opening event on the timeline: opening the activity, until it closes or the user completes it
 *
 * @param calendar_event $event
 * @param \core_calendar\action_factory $factory
 * @param int $userid the user whose timeline it is, 0 for the current user
 * @return \core_calendar\local\event\entities\action_interface|null null when the event has no action for the user
 */
function mod_miniapp_core_calendar_provide_event_action(
    calendar_event $event,
    \core_calendar\action_factory $factory,
    int $userid = 0
) {
    global $CFG, $USER;
    require_once($CFG->libdir . '/completionlib.php');
    $userid = $userid ?: (int)$USER->id;
    $cm = get_fast_modinfo($event->courseid, $userid)->instances['miniapp'][$event->instance] ?? null;
    if (!$cm || !$cm->uservisible) {
        return null;
    }
    if ((new completion_info($cm->get_course()))->get_data($cm, false, $userid)->completionstate != COMPLETION_INCOMPLETE) {
        return null;
    }
    $now = time();
    $dates = (object)['timeopen' => $cm->customdata['timeopen'] ?? 0, 'timeclose' => $cm->customdata['timeclose'] ?? 0];
    if ($dates->timeclose && $now >= $dates->timeclose) {
        return null;
    }
    return $factory->create_instance(
        get_string('calendaraction', 'mod_miniapp'),
        new moodle_url('/mod/miniapp/view.php', ['id' => $cm->id]),
        1,
        \mod_miniapp\dates::is_open($dates, $now)
    );
}

/**
 * Serves the icon of the activity
 *
 * The icon is displayed on the course page, so the user needs access to the course, not to the activity.
 * The URL has the time the icon was saved in place of the item id, so browsers can cache it for long.
 *
 * @param stdClass $course
 * @param stdClass $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool false if the file is not found, otherwise the file is sent and the script ends
 */
function miniapp_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel != CONTEXT_MODULE || $filearea !== \mod_miniapp\constants::ICON_FILEAREA) {
        return false;
    }
    require_course_login($course, true);
    $filename = array_pop($args);
    $file = get_file_storage()->get_file($context->id, 'mod_miniapp', $filearea, 0, '/', $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    send_stored_file($file, YEARSECS, 0, $forcedownload, ['immutable' => true] + $options);
}

/**
 * Check if the module has any update that affects the current user since a given time.
 *
 * @param  cm_info $cm course module data
 * @param  int $from the time to check updates from
 * @param  array $filter  if we need to check only specific updates
 * @return stdClass an object with the different type of areas indicating if they were updated or not
 */
function mod_miniapp_check_updates_since(cm_info $cm, $from, $filter = []) {
    $updates = course_check_module_updates_since($cm, $from, ['content'], $filter);
    return $updates;
}
