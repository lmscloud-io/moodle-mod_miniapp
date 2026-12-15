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
 * Base class for the Mini app backend subplugins
 *
 * An instance of this class itself is the empty backend: the activity only displays the content
 * without communication with the server, grading or completion. The empty backend is also used
 * when the configured backend subplugin is missing.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backend {
    /**
     * Constructor
     *
     * @param \stdClass $miniapp record from the miniapp table
     */
    public function __construct(
        /** @var \stdClass $miniapp record from the miniapp table */
        protected \stdClass $miniapp,
    ) {
    }

    /**
     * Creates the backend of the mini app
     *
     * @param \stdClass $miniapp record from the miniapp table
     * @return backend the backend subplugin, or the empty backend if none is configured or it is missing
     */
    public static function create(\stdClass $miniapp): backend {
        $classname = self::get_class_name((string)($miniapp->backend ?? '')) ?? self::class;
        return new $classname($miniapp);
    }

    /**
     * Class of the backend subplugin
     *
     * @param string $name name of the subplugin without the type prefix
     * @return string|null class name, or null if the subplugin is missing
     */
    protected static function get_class_name(string $name): ?string {
        $classname = '\\miniappbackend_' . $name . '\\backend';
        if ($name !== '' && class_exists($classname) && is_subclass_of($classname, self::class)) {
            return $classname;
        }
        return null;
    }

    /**
     * Installed backend subplugins
     *
     * @return array name => display name, sorted by display name
     */
    public static function get_installed_backends(): array {
        $backends = [];
        foreach (array_keys(\core_plugin_manager::instance()->get_installed_plugins('miniappbackend')) as $name) {
            $backends[$name] = get_string('pluginname', 'miniappbackend_' . $name);
        }
        \core_collator::asort($backends);
        return $backends;
    }

    /**
     * Installed backend subplugins that are enabled, which new activities can use
     *
     * @return array name => display name, sorted by display name
     */
    public static function get_available_backends(): array {
        $enabled = plugininfo\miniappbackend::get_enabled_plugins();
        return array_filter(
            self::get_installed_backends(),
            fn(string $name) => isset($enabled[$name]) && self::get_class_name($name),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Checks that the backend of an activity is installed and enabled; the activity then works
     *
     * An activity without a backend always works. The view page shows the error in place of the app.
     *
     * @param \stdClass $miniapp record from the miniapp table
     * @throws \moodle_exception activitybackendunavailable if the backend is not installed or is disabled
     */
    public static function check_enabled(\stdClass $miniapp): void {
        $name = (string)($miniapp->backend ?? '');
        if ($name === '') {
            return;
        }
        $installed = self::get_installed_backends();
        if (
            !isset($installed[$name]) || !self::get_class_name($name)
            || !isset(plugininfo\miniappbackend::get_enabled_plugins()[$name])
        ) {
            throw new \moodle_exception('activitybackendunavailable', 'mod_miniapp', '', $installed[$name] ?? $name);
        }
    }

    /**
     * A warning about the backend on this site, for the page that manages the backends and for the editors of its activities
     *
     * For example, that a plugin that the backend uses is missing, so that some of it does not work. By default none.
     *
     * @return string|null null when there is nothing to say
     */
    public static function get_warning(): ?string {
        return null;
    }

    /**
     * Available backend subplugins with their instructions for writing mini apps
     *
     * @return array[] each with name, displayname and instructions, sorted by display name
     */
    public static function get_installed_backends_instructions(): array {
        $result = [];
        foreach (self::get_available_backends() as $name => $displayname) {
            $classname = self::get_class_name($name);
            $result[] = [
                'name' => $name,
                'displayname' => $displayname,
                'instructions' => $classname ? trim($classname::get_instructions()) : '',
            ];
        }
        return $result;
    }

    /**
     * Available backend subplugins that accept the import, with the format of its data, see get_import_format()
     *
     * @return string[] backend name => format
     */
    public static function get_import_formats(): array {
        $result = [];
        foreach (array_keys(self::get_available_backends()) as $name) {
            $classname = self::get_class_name($name);
            $format = $classname ? trim($classname::get_import_format()) : '';
            if ($format !== '') {
                $result[$name] = $format;
            }
        }
        return $result;
    }

    /**
     * Checks that the current user may see the instructions of the backends, in the skill or from mod_miniapp_get_backends
     *
     * Mini app must be enabled, and the user must be a site administrator or able to add or manage activities in
     * some course.
     *
     * @throws \moodle_exception plugin_disabled when Mini app is disabled
     * @throws \required_capability_exception for any other user
     */
    public static function require_can_view_instructions(): void {
        if (!array_key_exists('miniapp', \core\plugininfo\mod::get_enabled_plugins())) {
            throw new \moodle_exception('plugin_disabled', 'core_admin', '', get_string('pluginname', 'mod_miniapp'));
        }
        if (
            !is_siteadmin()
            && !get_user_capability_course('mod/miniapp:addinstance', null, true, '', '', 1)
            && !get_user_capability_course('moodle/course:manageactivities', null, true, '', '', 1)
        ) {
            throw new \required_capability_exception(\context_system::instance(), 'mod/miniapp:addinstance', 'nopermissions', '');
        }
    }

    /**
     * Instructions for writing a mini app that uses this backend
     *
     * They are added to the skill for AI assistants and returned by mod_miniapp_get_backends: in English,
     * in Markdown, about what the backend does, its configuration and how the app sends data to it.
     *
     * @return string empty string if the backend has no instructions
     */
    public static function get_instructions(): string {
        return '';
    }

    /**
     * The format of the data of an entry of an import, see prepare_import_entry()
     *
     * It is added to the description of mod_miniapp_import_submissions: in English, in plain text, what an entry
     * becomes and an example of its JSON with what the example does not show.
     *
     * @return string empty string if the backend refuses the import
     */
    public static function get_import_format(): string {
        return '';
    }

    /**
     * Validates the backend configuration
     *
     * @param string $config configuration as entered in the form
     * @param int $miniappid the activity whose stored configuration it replaces, 0 for a new activity
     * @return string|null error message, or null if the configuration is valid
     */
    public function validate_config(string $config, int $miniappid = 0): ?string {
        if (trim($config) === '') {
            return null;
        }
        json_decode($config);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return 'The configuration is not valid JSON: ' . json_last_error_msg();
        }
        return null;
    }

    /**
     * Initial data for the app, that it receives from miniapp.ready() in its frame
     *
     * It is prepared when the page is rendered, so the app gets it without a request to the server.
     * The placeholder constants::FILES_PLACEHOLDER in its strings is replaced with the URL of the files.
     *
     * @param \cm_info $cm course module of the activity
     * @param string $view the view that displays the app: constants::VIEW_STUDENT, or constants::VIEW_TEACHER for a
     *     user who can view the submissions
     * @return mixed data that JSON can encode, with arrays or \stdClass for objects
     */
    public function get_init_data(\cm_info $cm, string $view): mixed {
        return null;
    }

    /**
     * Whether the backend makes a distinction between the users with and without the capability mod/miniapp:submit
     *
     * With true, the student view tells the user whether they participate or only get a preview,
     * see submissions::can_submit().
     *
     * @return bool
     */
    public function allows_submissions(): bool {
        return false;
    }

    /**
     * Whether the page shows the group selector to the current user, in either view
     *
     * Called only for an activity with a group mode. The selected group is the one that
     * groups_get_activity_group() returns while the backend handles the calls.
     *
     * @param \cm_info $cm course module of the activity
     * @return bool
     */
    public function show_group_selector(\cm_info $cm): bool {
        return false;
    }

    /**
     * The largest file that the app can upload in a view, see app_files::upload()
     *
     * The uploads go to draft areas of the user; the backend decides what to do with them when the app sends their
     * draft ids in a call. The limits of the site and the course apply too.
     *
     * @param \cm_info $cm
     * @param string $view constants::VIEW_STUDENT or constants::VIEW_TEACHER
     * @return int the size in bytes, 0 if the backend accepts no files
     */
    public function get_upload_limit(\cm_info $cm, string $view): int {
        return 0;
    }

    /**
     * Whether the current user can open a file of the app, see app_files::get_served_file()
     *
     * By default only the files of attempts: the owner of the attempt can, and users with
     * mod/miniapp:viewsubmissions who can see the participant. A backend where students see each other's work, or
     * that stores files in its own records, can allow more.
     *
     * @param \cm_info $cm
     * @param string $filearea one of constants::APP_FILEAREAS
     * @param int $itemid the id of a record of this activity in the table of the file area
     * @param string $filename the name of the file, for a record that lists the files it keeps
     * @return bool
     */
    public function can_view_app_file(\cm_info $cm, string $filearea, int $itemid, string $filename): bool {
        global $DB, $USER;
        if ($filearea !== constants::SUBMISSION_FILEAREA) {
            return false;
        }
        $userid = $DB->get_field('miniapp_submission', 'userid', ['id' => $itemid, 'miniappid' => $cm->instance]);
        if ($userid === false) {
            return false;
        }
        return (int)$userid === (int)$USER->id
            || (has_capability('mod/miniapp:viewsubmissions', $cm->context) && submissions::can_see_participant($cm, (int)$userid));
    }

    /**
     * Deletes the data of users in the activity, for the privacy provider
     *
     * By default the attempts of the users with their files. A backend whose users share their work, for example on a
     * board, can keep what they contributed, which is no longer theirs only. The privacy provider deletes the user keys.
     *
     * @param \cm_info $cm
     * @param int[] $userids
     */
    public function delete_user_data(\cm_info $cm, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$usersql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $select = "miniappid = :miniappid AND userid $usersql";
        $params['miniappid'] = $cm->instance;
        app_files::delete_for_attempts($cm->context, $DB->get_fieldset_select('miniapp_submission', 'id', $select, $params));
        $DB->delete_records_select('miniapp_submission', $select, $params);
    }

    /**
     * Checks a record of the user data that a restore brings, before it is stored
     *
     * A backup can be edited, so the restore stores only what the backend could have written itself. It cannot report
     * a problem: the backend drops what does not pass, or leaves the record out. The ids in the record are already
     * mapped. By default the submissions are kept, for the backends that check their data when they read it, and the
     * boards, their items and their log are left out, for the backends that do not use them.
     *
     * @param string $table miniapp_submission, miniapp_board, miniapp_item or miniapp_itemlog
     * @param \stdClass $record the record as the backup has it
     * @return \stdClass|null the record to store, or null to leave it out with what belongs to it
     */
    public function clean_restored_record(string $table, \stdClass $record): ?\stdClass {
        return $table === 'miniapp_submission' ? $record : null;
    }

    /**
     * Checks an entry of an import strictly, and prepares what store_import() stores, see import::run()
     *
     * Every entry is prepared before any is stored, so this stores nothing. The user, the group and the time are
     * checked already. By default the backend refuses the import.
     *
     * @param \cm_info $cm
     * @param array $entry with userid; groupid, a group of the user that the current user can see, or 0; time, when
     *     the user made the work; and data, decoded from JSON with arrays for objects
     * @param array $prepared what this method returned for the entries before this one, to count them in the limits
     * @return array what store_import() receives for this entry
     * @throws \moodle_exception with a message for the caller when the entry is refused
     */
    public function prepare_import_entry(\cm_info $cm, array $entry, array $prepared): array {
        throw new api_exception('The backend of this activity does not support the import of work.');
    }

    /**
     * Stores the prepared entries of an import, inside its transaction
     *
     * @param \cm_info $cm
     * @param array[] $prepared as prepare_import_entry() returned them, in the order of the entries
     * @return callable|null what to run after the commit, such as deleting the drafts of the current user
     */
    public function store_import(\cm_info $cm, array $prepared): ?callable {
        throw new \coding_exception('The backend does not support the import');
    }

    /**
     * Tells the open pages of the activity that their channels have changed, see boards::move_channels()
     *
     * Called after the channel version of the activity rises: at the course reset, at the deletion of all user data,
     * and when new dates change the channels, see dates::changes_channels(). By default nothing.
     *
     * @param \cm_info $cm
     * @param \stdClass $old the record of the activity before the change, with the old channel version
     * @param \stdClass[] $boards the rows of the activity's boards before the change
     */
    public function channels_moved(\cm_info $cm, \stdClass $old, array $boards): void {
    }

    /**
     * Whether a change of the activity's settings moves its open pages to new channels, besides its dates
     *
     * The base plugin then raises the channel version of the activity, see boards::move_channels(). By default no.
     *
     * @param \stdClass $old the record of the activity before the change
     * @param \stdClass $new the record of the activity after the change
     * @return bool
     */
    public function changes_channels(\stdClass $old, \stdClass $new): bool {
        return false;
    }

    /**
     * AMD module on the page that handles the calls of the app
     *
     * The module exports init(frame), where frame has cmid, view, groupid (see get_page_group()), interval, options
     * (see get_page_module_options()), initdata (see get_init_data(), as the app receives it) and post(name, data),
     * which posts a message that the app receives with miniapp.on(name, handler), and returns false when the app has
     * not connected yet, so the message is lost. It returns a function (action, data) that returns the result of the
     * call or a promise of it; an error or a rejection with a message is the error of the call. The module can answer
     * calls itself or send them to the server in any way.
     *
     * @return string name of the module; the default sends the calls to handle_calls() in batches
     */
    public function get_page_module(): string {
        return constants::BRIDGE_DEFAULT_MODULE;
    }

    /**
     * Options for the page module, given to it as frame.options, see get_page_module()
     *
     * Called while the page is rendered, before get_init_data().
     *
     * @param \cm_info $cm
     * @param string $view constants::VIEW_STUDENT or constants::VIEW_TEACHER
     * @return array options that JSON can encode
     */
    public function get_page_module_options(\cm_info $cm, string $view): array {
        return [];
    }

    /**
     * The group that the page fixes while it is rendered; the page sends it with every call, see handle_calls()
     *
     * mod_miniapp_call_backend accepts 0, and a group that the user can see in the activity when it has a group mode.
     *
     * @param \cm_info $cm
     * @return int the group id, 0 when the backend does not work by group
     */
    public function get_page_group(\cm_info $cm): int {
        return 0;
    }

    /**
     * Which finished attempts count in the gradebook, for an activity graded in points
     *
     * @return string constants::GRADE_HIGHEST, GRADE_LAST, GRADE_FIRST or GRADE_AVERAGE
     */
    public function get_grade_method(): string {
        return constants::GRADE_HIGHEST;
    }

    /**
     * Recalculates the scores of the finished attempts after the configuration changed
     *
     * The gradebook is updated afterwards from the scores.
     */
    public function regrade(): void {
    }

    /**
     * Handles a batch of calls of the app, sent with miniapp.call(action, data) in its frame
     *
     * The default transport sends all calls that the app made since its previous request together. This
     * method passes each to handle_call(); a backend can override it to handle them together.
     *
     * @param \cm_info $cm course module of the activity
     * @param string $view the view that made the calls: constants::VIEW_STUDENT, or constants::VIEW_TEACHER for a
     *     user who can view the submissions
     * @param array[] $calls each with action (letters, digits, underscores and hyphens) and data (decoded from
     *     JSON with arrays for objects), in the order the app made them
     * @param int $groupid the group of the page, see get_page_group(): 0, or a group that the user can see in the
     *     activity
     * @return array[] one per call, in the same order: ['result' => data that JSON can encode, with arrays or
     *     \stdClass for objects] or ['error' => message for the app, 'code' => code for the app, see error_codes]
     */
    public function handle_calls(\cm_info $cm, string $view, array $calls, int $groupid = 0): array {
        $results = [];
        foreach ($calls as $call) {
            try {
                $results[] = ['result' => $this->handle_call($cm, $view, $call['action'], $call['data'])];
            } catch (\coding_exception $e) {
                throw $e;
            } catch (\moodle_exception $e) {
                $results[] = ['error' => $e->getMessage(), 'code' => error_codes::get($e)];
            }
        }
        return $results;
    }

    /**
     * Handles a call of the app, sent with miniapp.call(action, data) in its frame
     *
     * @param \cm_info $cm course module of the activity
     * @param string $view the view that made the call: constants::VIEW_STUDENT, or constants::VIEW_TEACHER for a
     *     user who can view the submissions
     * @param string $action name of the action, letters, digits, underscores and hyphens
     * @param mixed $data data of the call, decoded from JSON with arrays for objects
     * @return mixed result for the app, that JSON can encode
     * @throws \moodle_exception the app receives its message as the error of the call
     */
    public function handle_call(\cm_info $cm, string $view, string $action, mixed $data): mixed {
        if ($this->get_name() === '') {
            throw new api_exception('This mini app has no backend to receive the data.');
        }
        throw new api_exception('The backend does not support the action "' . $action . '".');
    }

    /**
     * Name of the backend subplugin
     *
     * @return string name without the type prefix, empty string for the empty backend
     */
    public function get_name(): string {
        if (static::class === self::class) {
            return '';
        }
        return preg_replace('/^miniappbackend_/', '', explode('\\', static::class)[0]);
    }
}
