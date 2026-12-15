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

/**
 * Default page module of the backends: sends the calls of the app to the server in batches.
 *
 * Calls wait in a queue. A request goes as soon as the interval since the previous request has passed, with
 * all calls that are waiting, and only one request is sent at a time. The server passes them to
 * backend::handle_calls().
 *
 * @module     mod_miniapp/transport
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';

// Codes for the app of the errors that fail a whole request, see \mod_miniapp\error_codes.
const REQUEST_ERRORS = {
    servicerequireslogin: 'session',
    requireloginerror: 'session',
    invalidsesskey: 'session',
    nopermissions: 'notallowed',
    groupnotamember: 'notallowed',
    noboardaccess: 'notallowed',
    apierror: 'apperror',
};

/**
 * The code for the app of an error of a request: an exception of the server, or a failure of the network.
 *
 * @param {Object} exception The rejection of core/ajax or the response of the server with the exception
 * @returns {string} See \mod_miniapp\error_codes
 */
export const errorCode = (exception) => {
    if (!exception || typeof exception.errorcode !== 'string') {
        return 'later';
    }
    return REQUEST_ERRORS[exception.errorcode] || 'error';
};

/**
 * An Error with the message and the code for the app.
 *
 * @param {string} message
 * @param {string} code See \mod_miniapp\error_codes
 * @returns {Error}
 */
export const appError = (message, code) => Object.assign(new Error(message), {code});

/**
 * Start the transport for one mini app.
 *
 * @param {Object} frame The mini app, see backend::get_page_module()
 * @param {number} frame.cmid Course module id
 * @param {string} frame.view The view that displays the app, student or teacher
 * @param {number} frame.groupid The group of the page, see backend::get_page_group()
 * @param {number} frame.interval Minimum time between two requests, in ms
 * @returns {Function} Takes the action and the data of a call, returns a promise of its result
 */
export const init = ({cmid, view, groupid, interval}) => {
    const queue = [];
    let lastsent = 0;
    let timer = null;
    let inflight = false;

    const send = () => {
        timer = null;
        const batch = queue.splice(0);
        inflight = true;
        lastsent = Date.now();
        const request = Ajax.call([{
            methodname: 'mod_miniapp_call_backend',
            args: {
                cmid,
                view,
                groupid,
                calls: batch.map((call) => ({action: call.action, data: call.data})),
            },
        }])[0];
        Promise.resolve(request).then((response) => {
            response.results.forEach((result, index) => {
                if (result.error !== '') {
                    batch[index].reject(appError(result.error, result.code || 'error'));
                } else {
                    batch[index].resolve(JSON.parse(result.result));
                }
            });
            return null;
        }).catch((exception) => {
            const error = appError(exception.message || String(exception), errorCode(exception));
            batch.forEach((call) => call.reject(error));
        }).finally(() => {
            inflight = false;
            schedule();
        });
    };

    // Send at once if the previous request was long enough ago, otherwise when the interval since it ends.
    const schedule = () => {
        if (timer || inflight || !queue.length) {
            return;
        }
        timer = setTimeout(send, Math.max(0, lastsent + interval - Date.now()));
    };

    return (action, data) => new Promise((resolve, reject) => {
        queue.push({action, data: JSON.stringify(data === undefined ? null : data), resolve, reject});
        schedule();
    });
};
