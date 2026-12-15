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

namespace mod_miniapp\output;

use mod_miniapp\app_files;
use mod_miniapp\submissions;
use mod_miniapp\backend;
use mod_miniapp\bridge;
use mod_miniapp\constants;
use mod_miniapp\files;

/**
 * Mini app frame with an optional switch between the student and the teacher view
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class view implements \core\output\named_templatable, \renderable {
    /**
     * Constructor
     *
     * @param \stdClass $miniapp record from the miniapp table
     * @param \cm_info $cm course module
     * @param string $view constants::VIEW_STUDENT or constants::VIEW_TEACHER
     * @param bool $canswitch whether to display the switch between the views
     */
    public function __construct(
        /** @var \stdClass $miniapp record from the miniapp table */
        protected \stdClass $miniapp,
        /** @var \cm_info $cm course module */
        protected \cm_info $cm,
        /** @var string $view constants::VIEW_STUDENT or constants::VIEW_TEACHER */
        protected string $view,
        /** @var bool $canswitch whether to display the switch between the views */
        protected bool $canswitch,
    ) {
    }

    /**
     * Export for template
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        try {
            backend::check_enabled($this->miniapp);
        } catch (\moodle_exception $e) {
            [$about, $completion] = $this->export_about($output);
            return ['hasinfo' => $about !== '' || $completion !== '', 'hasabout' => $about !== '', 'about' => $about,
                'completion' => $completion, 'error' => $e->getMessage()];
        }

        $displayconfig = json_decode($this->miniapp->displayconfig ?? '', true) ?: [];
        $width = (string)($displayconfig['width'] ?? '');
        if (!preg_match(constants::WIDTH_REGEX, $width)) {
            $width = constants::DEFAULT_WIDTH;
        }
        $height = (string)($displayconfig['height'] ?? '');
        if (!preg_match(constants::HEIGHT_REGEX, $height)) {
            $height = constants::DEFAULT_HEIGHT;
        }
        $autoheight = $height === constants::HEIGHT_AUTO;

        $views = [];
        if ($this->canswitch) {
            $strings = [constants::VIEW_STUDENT => 'studentview', constants::VIEW_TEACHER => 'teacherview'];
            foreach ($strings as $view => $string) {
                $label = (string)($displayconfig[$string . 'label'] ?? '');
                $views[] = [
                    'url' => (new \moodle_url($this->cm->url, ['view' => $view]))->out(false),
                    'name' => $label !== ''
                        ? format_string($label, true, ['context' => $this->cm->context])
                        : get_string($string, 'mod_miniapp'),
                    'active' => $view === $this->view,
                ];
            }
        }

        // The backend decides who gets the group selector; it then uses the selected group in its data.
        $backend = backend::create($this->miniapp);
        $groupselector = '';
        if (groups_get_activity_groupmode($this->cm) && $backend->show_group_selector($this->cm)) {
            $url = new \moodle_url($this->cm->url, $this->canswitch ? ['view' => $this->view] : []);
            $groupselector = groups_print_activity_menu($this->cm, $url, true);
        }

        [$about, $completion] = $this->export_about($output);
        $note = $this->export_submit_note($backend);

        $content = (string)($this->view === constants::VIEW_TEACHER ? $this->miniapp->teachercontent : $this->miniapp->content);
        $hascontent = trim($content) !== '';
        // Only the data of a backend has user ids.
        $userpictures = $hascontent && get_class($backend) !== backend::class;
        $nonce = random_string(32);
        $pagemoduleoptions = $hascontent ? $backend->get_page_module_options($this->cm, $this->view) : [];
        $initdata = $hascontent ? $backend->get_init_data($this->cm, $this->view) : null;
        // The page records for the app, which cannot use the camera or the microphone in its frame.
        [$uploadlimit, $uploaderror, $uploaderrorcode] = [0, '', ''];
        if ($hascontent) {
            try {
                $uploadlimit = app_files::get_upload_limit($this->cm, $this->view, $backend);
            } catch (\moodle_exception $e) {
                [$uploaderror, $uploaderrorcode] = [$e->getMessage(), \mod_miniapp\error_codes::get($e)];
            }
        }
        $config = [
            'cmid' => (int)$this->cm->id,
            'view' => $this->view,
            'groupid' => $hascontent ? $backend->get_page_group($this->cm) : 0,
            'pagemoduleoptions' => $pagemoduleoptions,
            'nonce' => $nonce,
            'interval' => constants::BRIDGE_INTERVAL,
            'autoheight' => $autoheight,
            'initdata' => files::rewrite_urls_in_data($initdata, $this->cm),
            'uploadlimit' => $uploadlimit,
            'uploaderror' => $uploaderror,
            'uploaderrorcode' => $uploaderrorcode,
            'userpictureurl' => $userpictures ? \moodle_url::make_file_url('/mod/miniapp/file.php', '/' . $this->cm->id . '/'
                . app_files::get_key($this->cm) . '/user/')->out(false) : '',
            // Whether the page warns about what the content security policy of the site blocks, see bridge::get_policy().
            'showblocked' => !get_config('mod_miniapp', 'allowexternal') &&
                has_capability('moodle/course:manageactivities', $this->cm->context),
        ];

        return [
            'hasinfo' => $about !== '' || $completion !== '',
            'hasabout' => $about !== '',
            'about' => $about,
            'completion' => $completion,
            'hasviewbar' => !empty($views) || $note !== '',
            'hasviews' => !empty($views),
            'views' => $views,
            'note' => $note,
            'groupselector' => $groupselector,
            'warning' => $this->get_warning($backend),
            'hascontent' => $hascontent,
            'content' => self::escape_attribute(bridge::inject(files::rewrite_urls($content, $this->cm), $nonce)),
            'config' => self::escape_attribute(json_encode($config)),
            'pagemodule' => $backend->get_page_module(),
            'sandbox' => constants::IFRAME_SANDBOX,
            'width' => $width,
            'height' => $autoheight ? constants::INITIAL_HEIGHT : $height,
            'title' => $this->cm->get_formatted_name(),
        ];
    }

    /**
     * The warning of the backend on this site, see backend::get_warning(), for the users who can edit the activity
     *
     * @param backend $backend
     * @return string the warning, empty if there is none or the user cannot edit the activity
     */
    protected function get_warning(backend $backend): string {
        if (!has_capability('moodle/course:manageactivities', $this->cm->context)) {
            return '';
        }
        return (string)$backend::get_warning();
    }

    /**
     * The description and the completion requirements, which open from the line above the frame, and the completion
     * that stays in view on that line
     *
     * The completion in view is the manual completion button, unless the linear navigation footer has it, or "Done".
     * The page header has neither, see view.php.
     *
     * @param \renderer_base $output
     * @return string[] HTML of the description and the requirements, and HTML of the completion
     */
    protected function export_about(\renderer_base $output): array {
        global $PAGE, $USER;
        $about = '';
        if (!html_is_blank((string)$this->miniapp->intro)) {
            $about = format_module_intro('miniapp', $this->miniapp, $this->cm->id);
        }

        $completion = '';
        $details = \core_completion\cm_completion_details::get_instance($this->cm, $USER->id);
        $data = (array)(new \core_course\output\activity_completion($this->cm, $details))->export_for_template($output);
        if ($data['hascompletion'] && $data['uservisible']) {
            if ($data['isautomatic']) {
                $about .= $output->render_from_template('core_course/activity_info', ['showmanualcompletion' => false] + $data);
            }
            $navigation = '\core_courseformat\local\linearnavigationsettings';
            $footer = class_exists($navigation) && $navigation::show_navigation_footer($PAGE);
            if ($data['showmanualcompletion'] && !$footer) {
                $completion = $output->render_from_template('core_course/completion_manual', $data);
            } else if ($data['istrackeduser']) {
                $completion = $output->render_from_template('mod_miniapp/completion_status', $data);
            }
        }
        return [$about, $completion];
    }

    /**
     * The note in the student view: whether the attempts of the user are stored or are a preview
     *
     * Users who can view the submissions are told about the capability; others who participate get no note.
     *
     * @param backend $backend
     * @return string the note, or an empty string for none
     */
    protected function export_submit_note(backend $backend): string {
        if ($this->view !== constants::VIEW_STUDENT || !$backend->allows_submissions()) {
            return '';
        }
        $capability = get_capability_string('mod/miniapp:submit');
        $teacher = has_capability('mod/miniapp:viewsubmissions', $this->cm->context);
        if (submissions::can_submit($this->cm)) {
            return $teacher ? get_string('submitnote:allowed', 'mod_miniapp', $capability) : '';
        }
        if (!is_enrolled($this->cm->context, null, '', true)) {
            return get_string('submitnote:notenrolled', 'mod_miniapp');
        }
        return $teacher ? get_string('submitnote:nocapability', 'mod_miniapp', $capability)
            : get_string('submitnote:preview', 'mod_miniapp');
    }

    /**
     * Escapes a value for an attribute that the template outputs without escaping
     *
     * Unlike s(), this encodes every ampersand, so the browser gives back exactly the original
     * value when it parses the attribute.
     *
     * @param string $value
     * @return string
     */
    protected static function escape_attribute(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML401 | ENT_SUBSTITUTE);
    }

    /**
     * Get the name of the template to use for this templatable
     *
     * @param \renderer_base $renderer
     * @return string
     */
    public function get_template_name(\renderer_base $renderer): string {
        return 'mod_miniapp/view';
    }
}
