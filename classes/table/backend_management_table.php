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

namespace mod_miniapp\table;

use mod_miniapp\backend;
use mod_miniapp\plugininfo\miniappbackend;

/**
 * The table on the page "Manage mini app backend plugins", which enables and disables them and shows their warnings
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backend_management_table extends \core_admin\table\plugin_management_table {
    /**
     * The plugin type of the table
     *
     * @return string
     */
    protected function get_plugintype(): string {
        return 'miniappbackend';
    }

    /**
     * The page of the table
     */
    public function guess_base_url(): void {
        $this->define_baseurl(miniappbackend::get_manage_url());
    }

    /**
     * The URL of the actions, which is the page itself: enabling and disabling go through a web service
     *
     * @param array $params
     * @return \moodle_url
     */
    protected function get_action_url(array $params = []): \moodle_url {
        return new \moodle_url(miniappbackend::get_manage_url(), $params);
    }

    /**
     * The columns, with the warning of each backend before its settings
     *
     * @return string[]
     */
    protected function get_column_list(): array {
        $columns = [];
        foreach (parent::get_column_list() as $column => $title) {
            if ($column === 'settings') {
                $columns['warning'] = get_string('backendwarning', 'mod_miniapp');
            }
            $columns[$column] = $title;
        }
        return $columns;
    }

    /**
     * The warning of a backend, see backend::get_warning()
     *
     * @param \stdClass $row
     * @return string
     */
    protected function col_warning(\stdClass $row): string {
        $classname = '\\miniappbackend_' . $row->plugininfo->name . '\\backend';
        if (!$row->plugininfo->is_installed_and_upgraded() || !is_subclass_of($classname, backend::class)) {
            return '';
        }
        return s((string)$classname::get_warning());
    }
}
