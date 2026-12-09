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
 * Page module of the Collaboration backend: sends the calls of the app, and keeps the app up to date with the board.
 *
 * The page syncs when tool_realtime pings that the board changed, a few seconds after it starts, when the tab becomes
 * visible again and when tool_realtime may have missed pings. A sync asks the server for the changes since the
 * number up to which the page has every change, and posts them to the app as the message "changes". The page knows
 * the numbers of its own changes from their results, so the ping of its own write needs no sync.
 *
 * @module     miniappbackend_collaboration/page
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {addNotification, saveCancelPromise} from 'core/notification';
import {getString} from 'core/str';
import {init as initTransport} from 'mod_miniapp/transport';

/** @var {number} Shortest time between two syncs, in ms */
const MIN_GAP = 3000;
/** @var {number} Longest random wait after a ping, in ms, so that the pages of a class do not all sync at once */
const PING_JITTER = 1000;
/** @var {number} Wait before the first sync, which covers the changes between rendering the page and subscribing */
const START_DELAY = 3000;
/** @var {number} First wait before a sync that failed, or came before the app connected, runs again, in ms; it doubles */
const RETRY_FIRST = 5000;
/** @var {number} Longest wait before a failed sync is tried again, in ms */
const RETRY_MAX = 300000;
/** @var {string[]} Errors after which the page cannot sync any more: the user must log in or lost access */
const STOP_ERRORS = ['requireloginerror', 'servicerequireslogin', 'invalidsesskey', 'nopermissions', 'noboardaccess'];
/** @var {string} Component of the pings */
const COMPONENT = 'miniappbackend_collaboration';

/**
 * The HTML of a text, which the dialog shows as it is
 *
 * @param {string} text
 * @returns {string}
 */
const escapeHTML = (text) => {
    const node = document.createElement('span');
    node.textContent = text;
    return node.innerHTML;
};

/**
 * Asks the user to confirm a call that acts on many items at once
 *
 * The collection comes from the frame, and the dialog shows its strings as HTML: it is escaped.
 *
 * @param {string} action
 * @param {Object} data
 * @returns {Promise} resolved when the user confirms, rejected with an error when they cancel
 */
const confirm = (action, data) => {
    const prefix = action === 'clear' ? 'confirmclear' : 'confirmhideauthor';
    return saveCancelPromise(
        getString(prefix + 'title', COMPONENT),
        getString(prefix, COMPONENT, escapeHTML(String(data.collection))),
        getString(prefix + 'button', COMPONENT),
    ).catch(async() => {
        throw new Error(await getString('cancelled', COMPONENT));
    });
};

/**
 * Start the page module for one mini app.
 *
 * @param {Object} frame The mini app, see backend::get_page_module()
 * @param {number} frame.cmid Course module id
 * @param {number} frame.groupid The group of the board
 * @param {Object} frame.options seq, the board's number when the page was rendered, and live, whether it updates itself
 * @param {Function} frame.post Posts a message to the app; returns false when the app has not connected yet
 * @returns {Function} Takes the action and the data of a call, returns a promise of its result
 */
export const init = (frame) => {
    const send = initTransport(frame);
    const options = frame.options || {};
    // The page has every change up to seq; own holds the numbers of its own changes above it.
    let seq = options.seq || 0;
    const own = new Set();
    // The highest number that a ping announced.
    let announced = 0;
    let timer = null;
    let timerat = 0;
    let running = false;
    let forced = false;
    let lastsync = 0;
    let notbefore = 0;
    let retry = 0;
    let stopped = !options.live;
    let realtime = null;

    const advance = () => {
        while (own.has(seq + 1)) {
            own.delete(seq + 1);
            seq++;
        }
    };

    const stop = async() => {
        if (stopped) {
            return;
        }
        stopped = true;
        clearTimeout(timer);
        addNotification({message: await getString('syncstopped', COMPONENT), type: 'warning'});
    };

    const schedule = (delay, force = false) => {
        if (stopped) {
            return;
        }
        forced = forced || force;
        const at = Math.max(Date.now() + delay, lastsync + MIN_GAP, notbefore);
        if (timer && timerat <= at) {
            return;
        }
        clearTimeout(timer);
        timerat = at;
        timer = setTimeout(run, at - Date.now());
    };

    const backoff = () => {
        retry = retry ? Math.min(retry * 2, RETRY_MAX) : RETRY_FIRST;
        notbefore = Date.now() + retry;
        forced = true;
    };

    /**
     * Syncs once
     *
     * @returns {Promise<boolean>} false when the app has not connected yet: the page keeps its number
     */
    const sync = async() => {
        const since = seq;
        const response = await Ajax.call([{
            methodname: 'miniappbackend_collaboration_sync',
            args: {cmid: frame.cmid, groupid: frame.groupid, since},
        }], true, true, true)[0];
        const changes = JSON.parse(response.result);
        if (changes.seq !== since) {
            const {items, deleted, cleared, locked} = changes;
            if (frame.post('changes', {items, deleted, cleared, locked}) === false) {
                return false;
            }
        }
        if (changes.seq < since) {
            // The board started again from a lower number, after a reset: the numbers above it mean nothing now.
            announced = changes.seq;
            own.clear();
        }
        seq = changes.seq;
        own.forEach((number) => {
            if (number <= seq) {
                own.delete(number);
            }
        });
        advance();
        return true;
    };

    const run = async() => {
        timer = null;
        if (stopped || running || document.hidden) {
            // A hidden tab syncs when it becomes visible again; a running sync schedules the next one.
            return;
        }
        advance();
        if (!forced && announced <= seq) {
            return;
        }
        forced = false;
        running = true;
        lastsync = Date.now();
        try {
            if (await sync()) {
                retry = 0;
                notbefore = 0;
            } else {
                backoff();
            }
        } catch (exception) {
            if (STOP_ERRORS.includes(exception && exception.errorcode)) {
                stop();
                return;
            }
            backoff();
        } finally {
            running = false;
        }
        if (forced || announced > seq) {
            schedule(0);
        }
    };

    const onping = (event) => {
        const context = event.context || {};
        if (event.component !== COMPONENT || event.area !== 'board' || Number(event.itemid) !== frame.groupid ||
                (context.instanceid !== undefined && Number(context.instanceid) !== frame.cmid)) {
            return;
        }
        announced = Math.max(announced, Number((event.payload || {}).seq) || 0);
        schedule(Math.random() * PING_JITTER);
    };

    if (!stopped) {
        Promise.all([import('core/pubsub'), import('tool_realtime/events'), import('tool_realtime/api')])
        .then(([PubSub, RealTimeEvents, api]) => {
            realtime = api;
            PubSub.subscribe(RealTimeEvents.EVENT, onping);
            PubSub.subscribe(RealTimeEvents.RESYNC, () => schedule(0, true));
            PubSub.subscribe(RealTimeEvents.CONNECTION_LOST, stop);
            schedule(START_DELAY, true);
            return null;
        })
        .catch(stop);
        document.addEventListener('visibilitychange', () => {
            if (stopped || !realtime) {
                return;
            }
            if (document.hidden) {
                realtime.pause();
            } else {
                realtime.resume();
                schedule(0, true);
            }
        });
    }

    return async(action, data) => {
        if (action === 'clear' || (action === 'hide' && data && data.author !== undefined)) {
            await confirm(action, data);
        }
        const result = await send(action, data);
        if (result && Number.isInteger(result.seq) && result.seq > seq) {
            own.add(result.seq);
            advance();
        }
        return result;
    };
};
