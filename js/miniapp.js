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
 * Bridge inside the mini app frame: defines window.miniapp for the app to talk to its backend.
 *
 * It is added to the top of the app's document, in a script tag with the origin of the Moodle site and a
 * nonce of the page. It connects to the page with a MessageChannel; the page checks the nonce, passes the
 * calls to the backend's module (amd/src/bridge.js) and posts the results and messages back. When the
 * frame has the height auto, it also tells the page the height of the document.
 *
 * It keeps the colour mode of the page, "light" or "dark", in the data-colourmode attribute of the app's html
 * element: the script tag has the mode the page starts with, and the page posts every change. It reports to the
 * page what the content security policy of the site blocks, see bridge::get_policy().
 *
 * The frame has no Moodle libraries, so this file is plain JavaScript with native promises.
 *
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
/* eslint-disable promise/avoid-new, promise/no-native */
(() => {
    'use strict';
    const script = document.currentScript;
    const origin = script.getAttribute('data-origin');
    const nonce = script.getAttribute('data-nonce');
    script.removeAttribute('data-nonce');
    const pending = new Map();
    const waiting = [];
    const handlers = new Map();
    let port = null;
    let userpictureurl = null;
    let failed = null;
    let nextid = 1;
    let attempts = 0;

    // An Error with a code for the app, see skills/mod_miniapp_building.md.
    const codedError = (message, code) => Object.assign(new Error(message), {code});

    const setColourMode = (mode) => {
        document.documentElement.setAttribute('data-colourmode', mode === 'dark' ? 'dark' : 'light');
    };
    const startmode = script.getAttribute('data-colourmode');
    setColourMode(startmode === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : startmode);

    let resolveReady = null;
    let rejectReady = null;
    const ready = new Promise((resolve, reject) => {
        resolveReady = resolve;
        rejectReady = reject;
    });
    // An app that never calls ready() should not see an unhandled rejection when the page does not respond.
    ready.catch(() => null);

    const receive = (message) => {
        if (!message) {
            return;
        }
        if (message.type === 'result' && pending.has(message.id)) {
            const call = pending.get(message.id);
            pending.delete(message.id);
            if (typeof message.error === 'string') {
                const error = codedError(message.error, typeof message.code === 'string' ? message.code : 'error');
                // Apps made for version 4.5.0 test cancelled.
                if (error.code === 'cancelled') {
                    error.cancelled = true;
                }
                call.reject(error);
            } else {
                call.resolve(message.result);
            }
        } else if (message.type === 'progress' && pending.has(message.id)) {
            const onprogress = pending.get(message.id).onprogress;
            if (onprogress) {
                try {
                    onprogress(message.loaded, message.total);
                } catch (error) {
                    setTimeout(() => {
                        throw error;
                    });
                }
            }
        } else if (message.type === 'colourmode') {
            setColourMode(message.mode);
        } else if (message.type === 'message' && typeof message.name === 'string') {
            (handlers.get(message.name) || []).forEach((handler) => {
                try {
                    handler(message.data);
                } catch (error) {
                    // Report the error in the console without stopping the other handlers.
                    setTimeout(() => {
                        throw error;
                    });
                }
            });
        }
    };

    const fail = (error) => {
        failed = error;
        rejectReady(error);
        pending.forEach((call) => call.reject(error));
        pending.clear();
        waiting.length = 0;
    };

    // Report the height of the document whenever it changes, for the page to make the frame as high. A document
    // that is as high as the frame, for example with 100vh, grows when the frame grows: a height that changed by
    // exactly as much as the frame since the last change is not reported, or the frame would grow forever.
    const followHeight = () => {
        let reported = null;
        let lastheight = null;
        let frameheight = window.innerHeight;
        new ResizeObserver(() => {
            const height = Math.ceil(document.documentElement.getBoundingClientRect().height);
            const framechange = window.innerHeight - frameheight;
            const followsframe = lastheight !== null && framechange !== 0 && height - lastheight === framechange;
            lastheight = height;
            frameheight = window.innerHeight;
            if (height === reported || followsframe) {
                return;
            }
            reported = height;
            port.postMessage({type: 'height', height});
        }).observe(document.documentElement);
    };

    // The page may not listen yet when the app starts, so offer a new channel until it accepts one.
    const connect = () => {
        if (port) {
            return;
        }
        if (++attempts > 120) {
            fail(codedError('The page does not respond.', 'error'));
            return;
        }
        const channel = new MessageChannel();
        channel.port1.onmessage = (event) => {
            if (port === channel.port1) {
                receive(event.data);
            } else if (!port && event.data && event.data.type === 'connected') {
                port = channel.port1;
                userpictureurl = event.data.userpictureurl || '';
                setColourMode(event.data.colourmode);
                resolveReady(event.data.initdata);
                waiting.splice(0).forEach((message) => port.postMessage(message));
                if (event.data.autoheight) {
                    followHeight();
                }
            }
        };
        window.parent.postMessage({type: 'miniapp:connect', nonce}, origin, [channel.port2]);
        setTimeout(connect, 250);
    };

    // Asks the page to open its dialog for a recording or a photo, see record() and photo().
    const capture = (options, fields) => new Promise((resolve, reject) => {
        if (failed) {
            throw failed;
        }
        const option = (name) => (options ? options[name] : undefined);
        const onprogress = typeof option('onprogress') === 'function' ? option('onprogress') : null;
        const id = nextid++;
        pending.set(id, {resolve, reject, onprogress});
        const message = {type: 'record', id, ...fields(option),
            prompt: typeof option('prompt') === 'string' ? option('prompt') : ''};
        if (port) {
            port.postMessage(message);
        } else {
            waiting.push(message);
        }
    });

    window.miniapp = Object.freeze({
        /**
         * Wait until the app is connected to the page and get the initial data of the backend.
         *
         * @returns {Promise} Resolved with the initial data, null if the backend has none; rejected with an Error
         *     if the page does not respond
         */
        ready: () => ready,

        /**
         * Call the backend of the activity.
         *
         * @param {string} action Name of the action: letters, digits, underscores and hyphens
         * @param {*} data Data for the action, anything that JSON can encode
         * @returns {Promise} Resolved with the result of the backend, rejected with an Error with its message and
         *     its code, see skills/mod_miniapp_building.md
         */
        call: (action, data) => new Promise((resolve, reject) => {
            if (failed) {
                throw failed;
            }
            if (typeof action !== 'string' || !/^[A-Za-z0-9_-]+$/.test(action)) {
                throw codedError('The name of the action can only have letters, digits, underscores and hyphens.',
                    'apperror');
            }
            let json = null;
            try {
                json = JSON.stringify(data === undefined ? null : data);
            } catch (error) {
                throw codedError(error.message, 'apperror');
            }
            const id = nextid++;
            pending.set(id, {resolve, reject});
            const message = {type: 'call', id, action, data: JSON.parse(json)};
            if (port) {
                port.postMessage(message);
            } else {
                waiting.push(message);
            }
        }),

        /**
         * Upload a file, for example a photo or a recording, to send it to the backend in a call.
         *
         * @param {Blob} file A File from a file input, or a Blob, for example from a canvas or a MediaRecorder
         * @param {Object} [options]
         * @param {string} [options.filename] Name of the file, with the extension of its type; a File has its own
         * @param {Function} [options.onprogress] Called with the bytes sent and the size of the upload as it goes
         * @returns {Promise} Resolved with the file: {draftid, filename, filesize, mimetype, url}; rejected with an
         *     Error with its message and its code, for example when the file is too large
         */
        upload: (file, options) => new Promise((resolve, reject) => {
            if (failed) {
                throw failed;
            }
            if (!(file instanceof Blob)) {
                throw codedError('The file must be a File or a Blob.', 'apperror');
            }
            const onprogress = options && typeof options.onprogress === 'function' ? options.onprogress : null;
            const filename = String((options && options.filename) || file.name || '');
            const id = nextid++;
            pending.set(id, {resolve, reject, onprogress});
            // The page cannot read a file that the user chose in the frame, which runs in another process: the frame
            // sends the content.
            file.arrayBuffer().then((data) => {
                const message = {type: 'upload', id, data, mimetype: file.type, filename};
                if (port) {
                    port.postMessage(message, [data]);
                } else {
                    waiting.push(message);
                }
                return null;
            }).catch((error) => {
                pending.delete(id);
                reject(codedError(error.message, 'error'));
            });
        }),

        /**
         * Let the user record audio or video in a dialog of the page, and upload the recording.
         *
         * The frame cannot use the camera or the microphone: the page asks the browser for them and records.
         *
         * @param {Object} [options]
         * @param {boolean} [options.video] Whether to record video with the audio
         * @param {number} [options.maxseconds] Stop the recording after this many seconds
         * @param {number} [options.maxbytes] Stop the recording before it gets larger, within the limit of uploads
         * @param {string} [options.prompt] Plain text that the dialog shows above the recorder, such as the question to
         *     answer, at most 300 characters
         * @param {Function} [options.onprogress] Called with the bytes sent and the size of the upload as it goes
         * @returns {Promise} Resolved with the file as upload() gives it, or null if the user closes the dialog
         *     without a recording or the dialog is already open; rejected with an Error with its message and its
         *     code, for example when the upload fails
         */
        record: (options) => capture(options, (option) => ({video: option('video') === true,
            maxseconds: Number(option('maxseconds')) || 0, maxbytes: Number(option('maxbytes')) || 0})),

        /**
         * Let the user take a photo with the camera in a dialog of the page, and upload it.
         *
         * The frame cannot use the camera: the page asks the browser for it. The photo is a JPEG image of at most
         * 1600 pixels on its longest side.
         *
         * @param {Object} [options]
         * @param {string} [options.prompt] Plain text that the dialog shows above the camera, such as what to take a
         *     photo of, at most 300 characters
         * @param {Function} [options.onprogress] Called with the bytes sent and the size of the upload as it goes
         * @returns {Promise} Resolved with the file as upload() gives it, or null if the user closes the dialog
         *     without a photo or the dialog is already open; rejected with an Error with its message and its code,
         *     for example when the upload fails
         */
        photo: (options) => capture(options, () => ({photo: true})),

        /**
         * Receive the messages that the page posts to the app, for example updates in the teacher view.
         *
         * @param {string} name Name of the message
         * @param {Function} handler Called with the data of each message with this name
         * @returns {Function} Call it to stop receiving the messages
         */
        on: (name, handler) => {
            if (!handlers.has(name)) {
                handlers.set(name, new Set());
            }
            handlers.get(name).add(handler);
            return () => handlers.get(name).delete(handler);
        },

        /**
         * The URL of the profile picture of a user, for an img element in the app; the default picture of the site
         * for a user without one, or whose picture the current user cannot view. Only an app with a backend has it.
         *
         * @param {number} userid Id of a user in the data of the backend
         * @param {string} size "f1" for 100 pixels, "f2" for 35 pixels or "f3" for 512 pixels
         * @returns {string}
         */
        userpicture: (userid, size = 'f1') => {
            if (userpictureurl === null) {
                throw codedError('Call miniapp.userpicture() after miniapp.ready() resolves.', 'apperror');
            }
            if (userpictureurl === '') {
                throw codedError('miniapp.userpicture() needs a backend, which gives the user ids.', 'apperror');
            }
            if (!Number.isInteger(userid) || userid <= 0 || !['f1', 'f2', 'f3'].includes(size)) {
                throw codedError('miniapp.userpicture() needs the id of a user and the size "f1", "f2" or "f3".',
                    'apperror');
            }
            return userpictureurl + userid + '/' + size;
        },
    });

    // Tell the page what the content security policy of the site blocked, for the warning to the editors of the
    // activity. Only the events of the browser count, not the ones that the app dispatches.
    document.addEventListener('securitypolicyviolation', (event) => {
        if (!event.isTrusted || failed) {
            return;
        }
        const message = {type: 'blocked', url: String(event.blockedURI)};
        if (port) {
            port.postMessage(message);
        } else {
            waiting.push(message);
        }
    });

    connect();
})();
