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
    /** @var string Status of a submission that is in progress */
    public const SUBMISSION_STATUS_INPROGRESS = 'inprogress';

    /** @var string Status of a finished submission */
    public const SUBMISSION_STATUS_FINISHED = 'finished';

    /** @var int needsgrading of an attempt that waits for grading because the configuration changed: unlike 1, the
     * student cannot reopen it */
    public const NEEDSGRADING_LOCKED = 2;

    /** @var string Grade method: the highest score of the finished attempts counts */
    public const GRADE_HIGHEST = 'highest';

    /** @var string Grade method: the score of the last finished attempt counts */
    public const GRADE_LAST = 'last';

    /** @var string Grade method: the score of the first finished attempt counts */
    public const GRADE_FIRST = 'first';

    /** @var string Grade method: the average score of the finished attempts counts */
    public const GRADE_AVERAGE = 'average';

    /** @var string Attempts for the teacher: the last finished attempt of each user and the attempt in progress */
    public const ATTEMPTS_LAST = 'last';

    /** @var string Attempts for the teacher: the finished attempt with the highest score of each user */
    public const ATTEMPTS_BEST = 'best';

    /** @var string Attempts for the teacher: all attempts */
    public const ATTEMPTS_ALL = 'all';

    /** @var string Default width of the iframe */
    public const DEFAULT_WIDTH = '100%';

    /** @var string Height of the iframe that follows the height of the app's document */
    public const HEIGHT_AUTO = 'auto';

    /** @var string Default height of the iframe */
    public const DEFAULT_HEIGHT = self::HEIGHT_AUTO;

    /** @var string Height of an iframe with the height auto until the app reports the height of its document */
    public const INITIAL_HEIGHT = '600px';

    /** @var string Allowed format of the iframe width */
    public const WIDTH_REGEX = '/^\d+(\.\d+)?(px|%|vw)$/';

    /** @var string Allowed format of the iframe height */
    public const HEIGHT_REGEX = '/^(auto|\d+(\.\d+)?(px|vh))$/';

    /** @var string Value of the sandbox attribute of the iframe */
    public const IFRAME_SANDBOX = 'allow-scripts allow-forms allow-modals allow-popups allow-downloads';

    /** @var string View that displays the content */
    public const VIEW_STUDENT = 'student';

    /** @var string View that displays the teacher content */
    public const VIEW_TEACHER = 'teacher';

    /** @var string File area of the files that the content can use */
    public const FILEAREA = 'files';

    /** @var string File area of the icon of the activity, one SVG file */
    public const ICON_FILEAREA = 'icon';

    /** @var string File area of the files of the submissions, with the id of the submission as the item id */
    public const SUBMISSION_FILEAREA = 'submission';

    /** @var string File area of the files of the items on the boards, the item id is the id in miniapp_item */
    public const ITEM_FILEAREA = 'item';

    /** @var int State of an item on a board: on the board */
    public const ITEM_ACTIVE = 0;

    /** @var int State of an item on a board: deleted by a user who could delete it, purged later */
    public const ITEM_DELETED = 1;

    /** @var int State of an item on a board: hidden by a teacher, kept for the teachers, purged later */
    public const ITEM_HIDDEN = 2;

    /** @var string[] File areas of the activity, which do not depend on the backend and are not user data */
    public const ACTIVITY_FILEAREAS = ['intro', self::FILEAREA, self::ICON_FILEAREA];

    /**
     * @var string[] File areas of the app, user data: the file area => the table whose record ids are the item ids
     *
     * Each table is in USER_DATA_TABLES. The course reset, the restore and the deletion of all user data for privacy
     * go through this list; the backup step annotates each file area on the element of its table, and the restore step
     * maps the ids of the table under the name of the table. file.php serves the files of these areas when
     * backend::can_view_app_file() allows it, and backend::delete_user_data() deletes those of single users.
     */
    public const APP_FILEAREAS = [self::SUBMISSION_FILEAREA => 'miniapp_submission', self::ITEM_FILEAREA => 'miniapp_item'];

    /** @var string[] Tables with user data, with the field miniappid: the backend cannot change while one has records */
    public const USER_DATA_TABLES = ['miniapp_submission', 'miniapp_grade', 'miniapp_itemlog', 'miniapp_item', 'miniapp_board'];

    /** @var string Script of the user keys of file.php, which give the content access to the files for a day or two */
    public const FILES_KEY_SCRIPT = 'mod_miniapp_appfiles';

    /** @var string Placeholder for the base URL of the files in the content */
    public const FILES_PLACEHOLDER = '@@PLUGINFILE@@';

    /** @var string Placeholder in stored values for the URL of file.php with the activity and a key, see files::store_urls() */
    public const FILE_URL_PLACEHOLDER = '@@FILEURL@@';

    /** @var int Minimum time between two requests of the default transport with the calls of the app, in ms */
    public const BRIDGE_INTERVAL = 1000;

    /** @var string AMD module on the page that handles the calls of the app, unless the backend has its own */
    public const BRIDGE_DEFAULT_MODULE = 'mod_miniapp/transport';
}
