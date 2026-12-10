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
 * An open board has a channel of tool_realtime, which changes at each lock and unlock by hand, and when the activity
 * changes in a way that decides who receives the events. The page starts on the channel that it was subscribed to when
 * it was rendered. Every sync answer names the board's current channel: the page leaves a channel that is no longer
 * current, and joins the current one while the board is open, with the web service miniappbackend_collaboration_subscribe.
 * A page that could not join a channel tries it again only when the app calls "refresh".
 *
 * The page syncs when an event says that the board changed or that its channel moved, a few seconds after it starts or
 * joins a channel, when the tab becomes visible again, when tool_realtime may have missed events, when the clock
 * locks or opens the board, and when the app calls "refresh". A sync asks the server for the changes since the number
 * up to which the page has every change. The page posts them to the app as the message "changes", also when only the
 * lock or the live updates changed. The page knows the numbers of its own changes from their results, so the event
 * of its own write needs no sync.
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
/** @var {number} Longest random wait after an event, in ms, so that the pages of a class do not all sync at once */
const PING_JITTER = 1000;
/** @var {number} Longest random wait before the sync after the clock or a channel that moved, in ms */
const CLOCK_JITTER = 5000;
/** @var {number} Wait before the sync after the page starts or joins a channel: it covers the changes before that */
const START_DELAY = 3000;
/** @var {number} First wait before a sync that failed, or came before the app connected, runs again, in ms; it doubles */
const RETRY_FIRST = 5000;
/** @var {number} Longest wait before a failed sync is tried again, in ms */
const RETRY_MAX = 300000;
/** @var {number} Longest wait of the clock's timer, in ms; a longer wait sets it again */
const CLOCK_MAX = 86400000;
/** @var {string[]} Errors after which the page cannot sync any more: the user must log in or lost access */
const STOP_ERRORS = ['requireloginerror', 'servicerequireslogin', 'invalidsesskey', 'nopermissions', 'noboardaccess'];
/** @var {string} Component of the events */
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
 * @param {Object} frame.options see backend::get_page_module_options(): seq, the board's number when the page was
 *     rendered; noboard; locked and live, as the app has them; channel, the details of the board's channel; timer, the
 *     seconds until the clock locks or opens the board; and hash, of the channel that the page is subscribed to
 * @param {Function} frame.post Posts a message to the app; returns false when the app has not connected yet
 * @returns {Function} Takes the action and the data of a call, returns a promise of its result
 */
export const init = (frame) => {
    const send = initTransport(frame);
    const options = frame.options || {};
    const hasboard = !options.noboard;
    // The page has every change up to seq; own holds the numbers of its own changes above it.
    let seq = options.seq || 0;
    const own = new Set();
    // The highest number that an event announced.
    let announced = 0;
    // What the app has.
    let locked = !!options.locked;
    let live = !!options.live;
    // The page is on the channel while hash is not null; failed is the channel that it could not join.
    let channel = options.channel || null;
    let hash = options.hash || null;
    let failed = null;
    // The promise of tool_realtime/api, once the page needs it.
    let api = null;
    let timer = null;
    let timerat = 0;
    let clock = null;
    let running = false;
    let forced = false;
    let lastsync = 0;
    let notbefore = 0;
    let retry = 0;
    // The error after which the page stopped syncing.
    let stopped = null;
    let warned = false;
    // The calls "refresh" that wait for the sync, as [resolve, reject].
    let waiting = [];

    const advance = () => {
        while (own.has(seq + 1)) {
            own.delete(seq + 1);
            seq++;
        }
    };

    const warn = async() => {
        if (warned) {
            return;
        }
        warned = true;
        addNotification({message: await getString('syncstopped', COMPONENT), type: 'warning'});
    };

    /**
     * Posts the message "changes" to the app; the user is warned when the updates stop while the board is open
     *
     * @param {Object} changes
     * @returns {boolean} false when the app has not connected yet
     */
    const tell = (changes) => {
        if (frame.post('changes', changes) === false) {
            return false;
        }
        if (live && !changes.live && !changes.locked) {
            warn();
        }
        locked = changes.locked;
        live = changes.live;
        return true;
    };

    const tellLive = (value) => {
        if (value !== live) {
            tell({items: {}, deleted: {}, cleared: [], locked, live: value});
        }
    };

    const finish = (error) => {
        const calls = waiting;
        waiting = [];
        calls.forEach(([resolve, reject]) => (error ? reject(error) : resolve(null)));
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

    const setClock = (seconds) => {
        clearTimeout(clock);
        clock = null;
        if (stopped || !Number.isFinite(seconds)) {
            return;
        }
        const at = Date.now() + Math.max(seconds * 1000, MIN_GAP);
        const wake = () => {
            const left = at - Date.now();
            if (left > 0) {
                clock = setTimeout(wake, Math.min(left, CLOCK_MAX));
                return;
            }
            clock = null;
            schedule(Math.random() * CLOCK_JITTER, true);
        };
        wake();
    };

    const onevent = (event) => {
        const context = event.context || {};
        if (event.component !== COMPONENT || event.area !== 'board' || Number(event.itemid) !== frame.groupid ||
                (context.instanceid !== undefined && Number(context.instanceid) !== frame.cmid) ||
                hash === null || event.channeldetails !== channel) {
            return;
        }
        const number = Number((event.payload || {}).seq) || 0;
        if (number) {
            announced = Math.max(announced, number);
            schedule(Math.random() * PING_JITTER);
        } else {
            // The board's channel moved.
            schedule(Math.random() * CLOCK_JITTER, true);
        }
    };

    const leave = () => {
        const old = hash;
        hash = null;
        if (old !== null && api) {
            api.then((realtime) => realtime.unsubscribe(old)).catch(() => null);
        }
    };

    const lost = () => {
        if (hash !== null) {
            failed = channel;
            leave();
            tellLive(false);
        }
    };

    const loadApi = () => {
        if (!api) {
            api = Promise.all([import('core/pubsub'), import('tool_realtime/events'), import('tool_realtime/api')])
            .then(([PubSub, RealTimeEvents, realtime]) => {
                PubSub.subscribe(RealTimeEvents.EVENT, onevent);
                PubSub.subscribe(RealTimeEvents.RESYNC, () => hash !== null && schedule(0, true));
                PubSub.subscribe(RealTimeEvents.CONNECTION_LOST, lost);
                return realtime;
            });
        }
        return api;
    };

    /**
     * Joins the board's current channel; the page syncs a few seconds after it joined
     *
     * @param {string} target the details of the channel that the sync named
     */
    const join = async(target) => {
        let joined = null;
        try {
            const result = await Ajax.call([{
                methodname: 'miniappbackend_collaboration_subscribe',
                args: {cmid: frame.cmid, groupid: frame.groupid},
            }])[0];
            const subscription = JSON.parse(result.subscription);
            if (subscription) {
                const realtime = await loadApi();
                if (await realtime.subscribe(subscription)) {
                    joined = result;
                } else {
                    realtime.unsubscribe(result.hash);
                }
            }
        } catch (exception) {
            joined = null;
        }
        if (joined) {
            channel = joined.channel;
            hash = joined.hash;
            failed = null;
            schedule(START_DELAY, true);
        } else {
            failed = target;
        }
        tellLive(hash !== null);
    };

    const backoff = () => {
        retry = retry ? Math.min(retry * 2, RETRY_MAX) : RETRY_FIRST;
        notbefore = Date.now() + retry;
        forced = true;
    };

    /**
     * Syncs once, and follows the board's channel
     *
     * @param {boolean} refreshing whether the app asked for it: the page then joins also a channel that it could not
     * @returns {Promise<boolean>} false when the app has not connected yet: the page keeps its number
     */
    const sync = async(refreshing) => {
        const since = seq;
        const response = await Ajax.call([{
            methodname: 'miniappbackend_collaboration_sync',
            args: {cmid: frame.cmid, groupid: frame.groupid, since},
        }], true, true, true)[0];
        const answer = JSON.parse(response.result);
        // The page should be on the board's current channel while the board is open.
        const target = answer.live ? answer.channel : null;
        if (hash !== null && channel !== target) {
            leave();
        }
        const joining = target !== null && hash === null && (target !== failed || refreshing);
        // While the page joins, the app keeps what it has, and learns the outcome after.
        const nowlive = hash !== null || (joining && live);
        if (answer.seq !== since || answer.locked !== locked || nowlive !== live) {
            const {items, deleted, cleared} = answer;
            if (!tell({items, deleted, cleared, locked: answer.locked, live: nowlive})) {
                return false;
            }
        }
        if (answer.seq < since) {
            // The board started again from a lower number, after a reset: the numbers above it mean nothing now.
            announced = answer.seq;
            own.clear();
        }
        seq = answer.seq;
        own.forEach((number) => {
            if (number <= seq) {
                own.delete(number);
            }
        });
        advance();
        setClock(answer.timer);
        if (joining) {
            await join(target);
        }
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
        const refreshing = waiting.length > 0;
        let error = null;
        try {
            if (await sync(refreshing)) {
                retry = 0;
                notbefore = 0;
            } else {
                backoff();
            }
        } catch (exception) {
            error = exception;
        }
        running = false;
        if (error && STOP_ERRORS.includes(error.errorcode)) {
            stopped = error;
            clearTimeout(timer);
            clearTimeout(clock);
            leave();
            tellLive(false);
            warn();
        } else if (error) {
            backoff();
        }
        finish(error);
        if (forced || announced > seq) {
            schedule(0);
        }
    };

    /**
     * The call "refresh": resolves when the page is up to date
     *
     * It joins a sync that is running, and otherwise syncs as soon as the shortest time between two syncs allows.
     *
     * @returns {Promise<null>}
     */
    const refresh = () => new Promise((resolve, reject) => {
        if (!hasboard) {
            resolve(null);
            return;
        }
        if (stopped) {
            reject(stopped);
            return;
        }
        waiting.push([resolve, reject]);
        if (!running) {
            notbefore = 0;
            schedule(0, true);
        }
    });

    if (hasboard) {
        setClock(options.timer);
        if (hash !== null) {
            loadApi()
            .then(() => schedule(START_DELAY, true))
            .catch(() => {
                hash = null;
                tellLive(false);
            });
        }
        document.addEventListener('visibilitychange', () => {
            if (stopped) {
                return;
            }
            if (document.hidden) {
                if (api) {
                    api.then((realtime) => realtime.pause()).catch(() => null);
                }
                return;
            }
            if (api) {
                api.then((realtime) => realtime.resume()).catch(() => null);
            }
            if (hash !== null || forced) {
                schedule(0, true);
            }
        });
    }

    return async(action, data) => {
        if (action === 'refresh') {
            return refresh();
        }
        if (action === 'clear' || (action === 'hide' && data && data.author !== undefined)) {
            await confirm(action, data);
        }
        const result = await send(action, data);
        if (result && Number.isInteger(result.seq) && result.seq > seq) {
            own.add(result.seq);
            advance();
        }
        if (action === 'lock') {
            // The board has a new channel: the page leaves the old one, or joins the new one after an unlock.
            schedule(0, true);
        }
        return result;
    };
};
