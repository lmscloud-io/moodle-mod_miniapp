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
 * Constants used in mod_miniapp
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class constants {
    /** @var string Status of an attempt that is in progress */
    public const ATTEMPT_STATUS_INPROGRESS = 'inprogress';

    /** @var string Status of a finished attempt */
    public const ATTEMPT_STATUS_FINISHED = 'finished';

    /** @var string Default width of the iframe */
    public const DEFAULT_WIDTH = '100%';

    /** @var string Default height of the iframe */
    public const DEFAULT_HEIGHT = '600px';

    /** @var string Allowed format of the iframe width */
    public const WIDTH_REGEX = '/^\d+(\.\d+)?(px|%|vw)$/';

    /** @var string Allowed format of the iframe height */
    public const HEIGHT_REGEX = '/^\d+(\.\d+)?(px|vh)$/';

    /** @var string Value of the sandbox attribute of the iframe */
    public const IFRAME_SANDBOX = 'allow-scripts allow-forms allow-modals allow-popups';

    /** @var string View that displays the content */
    public const VIEW_STUDENT = 'student';

    /** @var string View that displays the teacher content */
    public const VIEW_TEACHER = 'teacher';

    /** @var string File area of the files that the content can use */
    public const FILEAREA = 'files';

    /** @var string Script of the user keys that give the content access to the files */
    public const USER_KEY_SCRIPT = 'mod_miniapp';

    /** @var string Placeholder for the base URL of the files in the content */
    public const FILES_PLACEHOLDER = '@@PLUGINFILE@@';
}
