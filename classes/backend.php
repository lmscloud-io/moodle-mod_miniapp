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
        $name = (string)($miniapp->backend ?? '');
        $classname = '\\miniappbackend_' . $name . '\\backend';
        if ($name !== '' && class_exists($classname) && is_subclass_of($classname, self::class)) {
            return new $classname($miniapp);
        }
        return new self($miniapp);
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
