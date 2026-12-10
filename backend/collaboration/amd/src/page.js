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
 * On a board with "live": "push", the event carries the changes of a request as every user reads them, see
 * items::export_push(). The page applies the changes in the order of their numbers, one "changes" message each, its
 * own changes too. It holds them back while a sync runs, and on a page with "mine" while a call of its own runs, so
 * that it learns its own items from the result first. It syncs instead when a number is missing for a while, when the
 * change names a user whom the page does not know, when an item of the user that was hidden comes back, and on a
 * teacher's page when the change has deleted items, which teachers read with their values. The page fills in what
 * the event lacks: the names of the users, "mine", and its own key in the URLs of files.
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
/** @var {number} Wait for a missing number before the page syncs, in ms */
const GAP_WAIT = 2000;
/** @var {number} Longest random wait added to GAP_WAIT, in ms */
const GAP_JITTER = 1000;
/** @var {string} Component of the events */
const COMPONENT = 'miniappbackend_collaboration';
/** @var {string} Placeholder for the URL of file.php with the key of the user, see files::store_urls() */
const FILE_URL_PLACEHOLDER = '@@FILEURL@@';
/** @var {string} Placeholder for the URL of the files of the activity, see files::rewrite_urls_in_data() */
const FILES_PLACEHOLDER = '@@PLUGINFILE@@';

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
 * Replaces the placeholders of file URLs in every string of a value
 *
 * @param {*} value
 * @param {string} fileurl the URL of file.php with the key of the user
 * @returns {*}
 */
const fillUrls = (value, fileurl) => {
    if (typeof value === 'string') {
        return value.split(FILE_URL_PLACEHOLDER).join(fileurl).split(FILES_PLACEHOLDER).join(fileurl + '/files');
    }
    if (Array.isArray(value)) {
        return value.map((entry) => fillUrls(entry, fileurl));
    }
    if (value && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value).map(([key, entry]) => [key, fillUrls(entry, fileurl)]));
    }
    return value;
};

/**
 * Start the page module for one mini app.
 *
 * @param {Object} frame The mini app, see backend::get_page_module()
 * @param {number} frame.cmid Course module id
 * @param {number} frame.groupid The group of the board
 * @param {Object} frame.options see backend::get_page_module_options(): seq, the board's number when the page was
 *     rendered; noboard; locked and live, as the app has them; push, whether the events carry the changes; channel,
 *     the details of the board's channel; timer, the seconds until the clock locks or opens the board; board, its id;
 *     fileurl, for the placeholders; hash, of the channel that the page is subscribed to; userid; viewall, whether the
 *     user reads deleted items; and mine, the collections whose changes have "mine"
 * @param {Object} frame.initdata The initial data of the app, see backend::get_init_data()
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
    // The highest number that an event or a result of the page's own call announced.
    let announced = 0;
    // The pushed changes that wait for the numbers before them: number => payload.
    const queue = new Map();
    // The calls of the page that run: on a page with "mine", the pushed changes wait for their results.
    let pending = 0;
    let push = !!options.push;
    let board = options.board || null;
    let fileurl = options.fileurl || null;
    // The page loads the whole board again at the next sync, after the board was reset.
    let reload = false;
    const userid = options.userid;
    const viewall = !!options.viewall;
    const mine = new Set(options.mine || []);
    // The names of the users that the page has seen: id => name.
    const names = new Map();
    // The items that the user created, in the collections of mine: id => collection, or null while it is hidden.
    const ownitems = new Map();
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

    /**
     * Learns the names of the users of an item, and whether the user created it
     *
     * @param {string|null} collection
     * @param {Object} item an item, a marker, or an entry of the log
     */
    const learnItem = (collection, item) => {
        if (!item || typeof item !== 'object') {
            return;
        }
        ['author', 'creator', 'stateuser'].forEach((key) => {
            const user = item[key];
            if (user && Number.isInteger(user.id) && typeof user.name === 'string') {
                names.set(user.id, user.name);
            }
        });
        if (!mine.has(collection) || !Number.isInteger(item.id)) {
            return;
        }
        if (item.mine === true && !item.deleted) {
            ownitems.set(item.id, collection);
        } else if (item.deleted && item.hidden && ownitems.has(item.id)) {
            // Shown again, the item is the user's; written again under its key by another user, it is not.
            ownitems.set(item.id, null);
        } else if (item.mine === false || item.deleted) {
            ownitems.delete(item.id);
        }
    };

    /**
     * Learns from changes as the app receives them
     *
     * @param {Object} changes with items and deleted (collection => items) and cleared (collections)
     */
    const learnChanges = (changes) => {
        (changes.cleared || []).forEach((collection) => {
            ownitems.forEach((owner, id) => owner === collection && ownitems.delete(id));
        });
        [changes.deleted || {}, changes.items || {}].forEach((bycollection) => {
            Object.entries(bycollection).forEach(([collection, items]) => {
                (Array.isArray(items) ? items : []).forEach((item) => learnItem(collection, item));
            });
        });
    };

    /**
     * Learns from the result of a call of the app
     *
     * @param {string} action
     * @param {Object} data
     * @param {*} result
     */
    const learnResult = (action, data, result) => {
        const collection = data && typeof data.collection === 'string' ? data.collection : null;
        if (action === 'clear') {
            learnChanges({cleared: [collection]});
        }
        if (!result || typeof result !== 'object') {
            return;
        }
        if (Number.isInteger(result.id)) {
            learnItem(collection, result);
        }
        ['items', 'entries', 'counts'].forEach((key) => {
            (Array.isArray(result[key]) ? result[key] : []).forEach((item) => learnItem(collection, item));
        });
    };

    /**
     * A pushed item as the app receives it, with the names of its users and "mine", or null for an unknown user
     *
     * @param {string} collection
     * @param {Object} pushed the item with user ids, see items::export_push()
     * @returns {Object|null}
     */
    const prepareItem = (collection, pushed) => {
        const item = {...pushed};
        for (const key of ['author', 'creator']) {
            if (pushed[key] === undefined) {
                continue;
            }
            if (!names.has(pushed[key])) {
                return null;
            }
            item[key] = {id: pushed[key], name: names.get(pushed[key])};
        }
        if (mine.has(collection)) {
            if (pushed.creator === undefined && ownitems.get(item.id) === null) {
                return null;
            }
            item.mine = pushed.creator !== undefined ? pushed.creator === userid : ownitems.has(item.id);
        }
        return item;
    };

    /**
     * A pushed change as the app receives it, or null when the page must load it with a sync
     *
     * @param {Object} payload see backend::get_push()
     * @returns {Object|null}
     */
    const prepare = (payload) => {
        const deleted = payload.deleted || {};
        if (!payload.items || fileurl === null || (viewall && Object.keys(deleted).length)) {
            return null;
        }
        const items = {};
        for (const [collection, list] of Object.entries(payload.items)) {
            items[collection] = list.map((pushed) => prepareItem(collection, pushed));
            if (items[collection].includes(null)) {
                return null;
            }
        }
        return {items: fillUrls(items, fileurl), deleted, cleared: payload.cleared || [], locked: !!payload.locked};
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
        const payload = event.payload || {};
        // The changes of one request come in one event.
        const changes = Array.isArray(payload.changes) ? payload.changes : [payload];
        const last = Number((changes[changes.length - 1] || {}).seq) || 0;
        if (!last) {
            // The board's channel moved.
            schedule(Math.random() * CLOCK_JITTER, true);
            return;
        }
        announced = Math.max(announced, last);
        if (changes.every((change) => change.items)) {
            changes.forEach((change) => change.seq > seq && queue.set(change.seq, change));
            deliver();
        } else {
            schedule(Math.random() * PING_JITTER);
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

    /**
     * Applies the pushed changes that follow the page's number, unless a sync or a call of the page runs
     *
     * A change that the page cannot apply leads to a sync at once, a missing number to a sync after a while.
     */
    const deliver = () => {
        if (running || (pending && mine.size) || stopped) {
            return;
        }
        [...queue.keys()].filter((number) => number <= seq).forEach((number) => queue.delete(number));
        while (queue.has(seq + 1)) {
            const payload = queue.get(seq + 1);
            queue.delete(seq + 1);
            const changes = prepare(payload);
            if (!changes) {
                schedule(Math.random() * PING_JITTER, true);
                return;
            }
            if (!tell({...changes, live: live && !changes.locked})) {
                backoff();
                schedule(0, true);
                return;
            }
            seq++;
            learnChanges(changes);
            setClock(payload.timer);
            if (changes.locked) {
                // The lock is the last event on the channel.
                leave();
            }
        }
        if (announced > seq) {
            schedule(GAP_WAIT + Math.random() * GAP_JITTER);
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
     * Takes the board's id and how it updates from a sync answer
     *
     * @param {Object} answer
     * @returns {boolean} false when the board was reset and its numbers started again: the page loads it again
     */
    const adopt = (answer) => {
        if (board !== null && answer.board !== null && answer.board !== board) {
            board = answer.board;
            reload = true;
            forced = true;
            return false;
        }
        reload = false;
        board = answer.board;
        push = !!answer.push;
        fileurl = answer.fileurl || null;
        return true;
    };

    /**
     * Syncs once, and follows the board's channel
     *
     * @param {boolean} refreshing whether the app asked for it: the page then joins also a channel that it could not
     * @returns {Promise<boolean>} false when the app has not connected yet: the page keeps its number
     */
    const sync = async(refreshing) => {
        const reloading = reload;
        const since = reloading ? -1 : seq;
        const response = await Ajax.call([{
            methodname: 'miniappbackend_collaboration_sync',
            args: {cmid: frame.cmid, groupid: frame.groupid, since},
        }], true, true, true)[0];
        const answer = JSON.parse(response.result);
        if (!adopt(answer)) {
            return true;
        }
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
        learnChanges(answer);
        if (reloading || answer.seq < since) {
            // The board started again, after a reset: the numbers above it mean nothing now.
            announced = answer.seq;
            own.clear();
            queue.clear();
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
        deliver();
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

    Object.entries((frame.initdata || {}).collections || {}).forEach(([collection, loaded]) => {
        ((loaded && loaded.items) || []).forEach((item) => learnItem(collection, item));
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
        let result = null;
        pending++;
        try {
            result = await send(action, data);
        } catch (error) {
            pending--;
            deliver();
            throw error;
        }
        pending--;
        learnResult(action, data, result);
        if (result && Number.isInteger(result.seq) && result.seq > seq) {
            if (push && hash !== null) {
                // The change comes as an event, as the changes of the others: the page applies it in its order.
                announced = Math.max(announced, result.seq);
            } else {
                own.add(result.seq);
                advance();
            }
        }
        deliver();
        if (action === 'lock') {
            // The board has a new channel: the page leaves the old one, or joins the new one after an unlock.
            schedule(0, true);
        }
        return result;
    };
};
