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
 * The codes of the errors that an app gets, so that it can react to them
 *
 * The app gets the code as error.code. The skill describes each code, see skills/mod_miniapp_building.md.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class error_codes {
    /** @var string The user cancelled */
    public const CANCELLED = 'cancelled';
    /** @var string The user is logged out or the session expired: the page must reload */
    public const SESSION = 'session';
    /** @var string The work no longer takes changes */
    public const CLOSED = 'closed';
    /** @var string The user may not do this here */
    public const NOTALLOWED = 'notallowed';
    /** @var string Someone else changed or deleted what the call is about */
    public const CHANGED = 'changed';
    /** @var string What the user entered is not valid */
    public const INVALID = 'invalid';
    /** @var string A limit was reached, and the same call will not work later either */
    public const LIMIT = 'limit';
    /** @var string The call does not work at the moment, the same call may work later */
    public const LATER = 'later';
    /** @var string The app made a call that it cannot make: a bug of the app */
    public const APPERROR = 'apperror';
    /** @var string A problem of the site */
    public const ERROR = 'error';

    /** @var string[] The code of each translated error that an app can get, by the error code of the exception */
    protected const CODES = [
        'servicerequireslogin' => self::SESSION,
        'requireloginerror' => self::SESSION,
        'invalidsesskey' => self::SESSION,
        'activityclosed' => self::CLOSED,
        'boardlocked' => self::CLOSED,
        'attemptlocked' => self::CLOSED,
        'gradingstarted' => self::CLOSED,
        'gradelocked' => self::CLOSED,
        'nopermissions' => self::NOTALLOWED,
        'groupnotamember' => self::NOTALLOWED,
        'uploadguest' => self::NOTALLOWED,
        'noboard' => self::NOTALLOWED,
        'noboardaccess' => self::NOTALLOWED,
        'nodeleted' => self::NOTALLOWED,
        'nowrite' => self::NOTALLOWED,
        'noedit' => self::NOTALLOWED,
        'nodelete' => self::NOTALLOWED,
        'nohide' => self::NOTALLOWED,
        'nohideauthor' => self::NOTALLOWED,
        'noclear' => self::NOTALLOWED,
        'nolock' => self::NOTALLOWED,
        'nolog' => self::NOTALLOWED,
        'nologaccess' => self::NOTALLOWED,
        'itemchanged' => self::CHANGED,
        'itemnotfound' => self::CHANGED,
        'attemptchanged' => self::CHANGED,
        'attemptfinished' => self::CHANGED,
        'valuenumbermin' => self::INVALID,
        'valuenumbermax' => self::INVALID,
        'valuenumberstep' => self::INVALID,
        'valuetexttoolong' => self::INVALID,
        'valuetexttags' => self::INVALID,
        'valuefiletype' => self::INVALID,
        'valuefiletoolarge' => self::INVALID,
        'valuefilestoomany' => self::INVALID,
        'valuefilenotfound' => self::INVALID,
        'filenotfound' => self::INVALID,
        'grademark' => self::INVALID,
        'gradecomment' => self::INVALID,
        'gradeoutofrange' => self::INVALID,
        'answersmissing' => self::INVALID,
        'uploadnotaccepted' => self::INVALID,
        'dndmaxbytes' => self::INVALID,
        'maxitems' => self::LIMIT,
        'quotaexceeded' => self::LIMIT,
        'noattemptsleft' => self::LIMIT,
        'ratelimited' => self::LATER,
        'uploadlimitreached' => self::LATER,
        'uploadfailed' => self::LATER,
    ];

    /**
     * The code of an error for the app
     *
     * @param \Throwable $e
     * @return string one of the constants of this class
     */
    public static function get(\Throwable $e): string {
        if ($e instanceof api_exception) {
            return $e->appcode;
        }
        if ($e instanceof \moodle_exception) {
            return self::CODES[$e->errorcode] ?? self::ERROR;
        }
        return self::ERROR;
    }
}
