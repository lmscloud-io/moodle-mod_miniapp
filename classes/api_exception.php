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
 * An error with an English message, which only an app, a web service client or an AI reads
 *
 * Errors of the web services, of the configuration of a backend and of calls that an app cannot make are not
 * translated. The web services rebuild the message of an exception from its string, so the message is the
 * parameter of the string "apierror".
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api_exception extends \moodle_exception {
    /** @var string The code of the error that the app gets, see error_codes */
    public readonly string $appcode;

    /**
     * Constructor
     *
     * @param string $message the message, in English
     * @param string $appcode the code of the error that the app gets, see error_codes
     */
    public function __construct(string $message, string $appcode = error_codes::APPERROR) {
        parent::__construct('apierror', 'mod_miniapp', '', $message);
        $this->appcode = $appcode;
    }

    /**
     * The error of a parameter or a setting whose description says what it takes
     *
     * @param string $name the name of the parameter or the setting
     * @return self
     */
    public static function invalid_value(string $name): self {
        return new self($name . ': ' . get_string('validateerror', 'admin'));
    }
}
