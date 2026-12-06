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
     * Installed backend subplugins with their instructions for writing mini apps
     *
     * @return array[] each with name, displayname and instructions, sorted by display name
     */
    public static function get_installed_backends_instructions(): array {
        $result = [];
        foreach (self::get_installed_backends() as $name => $displayname) {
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
     * Validates the backend configuration
     *
     * @param string $config configuration as entered in the form
     * @return string|null error message, or null if the configuration is valid
     */
    public function validate_config(string $config): ?string {
        if (trim($config) === '') {
            return null;
        }
        json_decode($config);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return get_string('invalidbackendconfig', 'mod_miniapp', json_last_error_msg());
        }
        return null;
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
