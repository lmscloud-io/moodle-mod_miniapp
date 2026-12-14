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

namespace mod_miniapp\plugininfo;

/**
 * Subplugin info class for the Mini app backends
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class miniappbackend extends \core\plugininfo\base {
    /**
     * Backends can be uninstalled; the activities that use them then show an error in place of the app
     *
     * @return bool
     */
    public function is_uninstall_allowed() {
        return true;
    }

    /**
     * Backends can be disabled on the page "Manage mini app backend plugins"
     *
     * @return bool
     */
    public static function plugintype_supports_disabling(): bool {
        return true;
    }

    /**
     * The page "Manage mini app backend plugins"
     *
     * @return \moodle_url
     */
    public static function get_manage_url(): \moodle_url {
        return new \moodle_url('/admin/settings.php', ['section' => 'miniappbackendplugins']);
    }

    /**
     * The installed backends that are enabled; all are enabled until an administrator disables them
     *
     * @return array name => name
     */
    public static function get_enabled_plugins(): array {
        $enabled = [];
        foreach (array_keys(\core_plugin_manager::instance()->get_installed_plugins('miniappbackend')) as $name) {
            if (!get_config('miniappbackend_' . $name, 'disabled')) {
                $enabled[$name] = $name;
            }
        }
        return $enabled;
    }

    /**
     * Enables or disables a backend
     *
     * @param string $pluginname name of the backend without the type prefix
     * @param int $enabled
     * @return bool whether the state changed
     */
    public static function enable_plugin(string $pluginname, int $enabled): bool {
        $component = 'miniappbackend_' . $pluginname;
        $old = (bool)get_config($component, 'disabled');
        $disabled = !$enabled;
        if ($old === $disabled) {
            return false;
        }
        if ($disabled) {
            set_config('disabled', 1, $component);
        } else {
            unset_config('disabled', $component);
        }
        add_to_config_log('disabled', (int)$old, (int)$disabled, $component);
        \core_plugin_manager::reset_caches();
        return true;
    }
}
