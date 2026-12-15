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
 * Page side of the bridge between the mini app in its sandboxed frame and its backend.
 *
 * The app connects with a MessageChannel (js/miniapp.js in the frame). This module gives the app the initial
 * data, hands each call of the app to the backend's page module and posts the results back. It sends the files
 * that the app uploads to upload.php, with the progress and the result. It records audio or video for the app,
 * which cannot use the camera or the microphone in its frame, and uploads the recording. The page module
 * decides how the calls reach the server; the default is mod_miniapp/transport. A frame with the height auto
 * gets the height of the document that the app reports. The app gets the colour mode of the page when it
 * connects and whenever it changes. The editors of the activity see what the content security policy of the site
 * blocked in the frame.
 *
 * @module     mod_miniapp/bridge
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString} from 'core/str';
import {errorCode} from 'mod_miniapp/transport';

// The most characters of the text that the app shows in the recording dialog.
const MAX_PROMPT = 300;

/**
 * The code for the app of an error: its own, or the one of the exception of the server that it is.
 *
 * @param {*} error
 * @returns {string} See \mod_miniapp\error_codes
 */
const codeOf = (error) => {
    if (error && typeof error.code === 'string') {
        return error.code;
    }
    return error && typeof error.errorcode === 'string' ? errorCode(error) : 'error';
};

/**
 * Connect the mini app in the frame to the backend's page module.
 *
 * @param {string} frameid Id of the iframe, its data-config holds the configuration
 * @param {Object} pagemodule Module of the backend that handles the calls, see backend::get_page_module()
 */
export const init = (frameid, pagemodule) => {
    const frame = document.getElementById(frameid);
    if (!frame) {
        return;
    }
    const config = JSON.parse(frame.dataset.config);
    let port = null;

    // The colour mode that Bootstrap shows the page in; a page without colour modes is light.
    const colourMode = () => (document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light');

    const post = (message) => {
        try {
            port.postMessage(message);
        } catch (error) {
            // The result cannot be cloned, for example it holds a function.
            port.postMessage({type: 'result', id: message.id, error: error.message || String(error), code: 'error'});
        }
    };

    // The upload has the session of the page, which the frame does not have. The parameters go in the URL, so that
    // the server gets them even when the file is larger than it accepts.
    const upload = (id, blob, filename) => {
        const result = (data) => post({type: 'result', id, ...data});
        const fail = () => getString('uploadfailed', 'mod_miniapp')
            .then((error) => result({error, code: 'later'}))
            .catch(() => result({error: 'The file could not be uploaded.', code: 'later'}));
        const params = new URLSearchParams({cmid: config.cmid, view: config.view, sesskey: M.cfg.sesskey});
        const form = new FormData();
        form.append('file', blob, filename || 'file');
        const request = new XMLHttpRequest();
        request.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable) {
                port.postMessage({type: 'progress', id, loaded: event.loaded, total: event.total});
            }
        });
        request.addEventListener('load', () => {
            let response = null;
            try {
                response = JSON.parse(request.responseText);
            } catch (error) {
                response = null;
            }
            if (response && typeof response.error === 'string') {
                // An exception before the upload, such as an expired session, has errorcode in place of code.
                result({error: response.error, code: typeof response.code === 'string' ? response.code : codeOf(response)});
            } else if (response && typeof response.url === 'string') {
                result({result: response});
            } else {
                fail();
            }
        });
        request.addEventListener('error', fail);
        request.open('POST', M.cfg.wwwroot + '/mod/miniapp/upload.php?' + params.toString());
        request.send(form);
    };

    // The dialog does not open for a user who cannot upload the recording, and opens once at a time: another request
    // while it is open gets null, as if the user closed it.
    let recording = false;
    const record = (message) => {
        if (!(config.uploadlimit > 0)) {
            post({type: 'result', id: message.id, error: config.uploaderror, code: config.uploaderrorcode});
            return;
        }
        if (recording) {
            post({type: 'result', id: message.id, result: null});
            return;
        }
        recording = true;
        const positive = (value) => (Number.isFinite(value) && value > 0 ? value : 0);
        let kind = message.video === true ? 'video' : 'audio';
        if (message.photo === true) {
            kind = 'photo';
        }
        import('mod_miniapp/recorder')
            .then((recorder) => recorder.record({
                kind,
                maxbytes: Math.min(positive(message.maxbytes) || config.uploadlimit, config.uploadlimit),
                maxseconds: message.photo === true ? 0 : positive(message.maxseconds),
                prompt: typeof message.prompt === 'string' ? [...message.prompt.trim()].slice(0, MAX_PROMPT).join('') : '',
            }))
            .then((result) => {
                recording = false;
                if (result) {
                    upload(message.id, result.blob, result.filename);
                } else {
                    post({type: 'result', id: message.id, result: null});
                }
                return null;
            })
            .catch((error) => {
                recording = false;
                post({type: 'result', id: message.id, error: (error && error.message) || String(error), code: codeOf(error)});
            });
    };

    const handle = pagemodule.init({
        cmid: config.cmid,
        view: config.view,
        groupid: config.groupid || 0,
        interval: config.interval,
        options: config.pagemoduleoptions || {},
        initdata: config.initdata,
        post: (name, data) => {
            if (!port) {
                return false;
            }
            port.postMessage({type: 'message', name: String(name), data});
            return true;
        },
    });

    // The editors of the activity see the servers that the content security policy of the site blocked.
    const servers = new Set();
    let warning = null;
    const blocked = (url) => {
        let server = url;
        try {
            const parsed = new URL(url);
            server = parsed.origin === 'null' ? parsed.protocol : parsed.origin;
        } catch (error) {
            // Not a URL, such as "inline": show it as it is.
        }
        if (servers.has(server)) {
            return;
        }
        servers.add(server);
        if (!warning) {
            warning = document.createElement('div');
            warning.className = 'alert alert-warning';
            frame.before(warning);
        }
        getString('externalblocked', 'mod_miniapp', [...servers].join(', '))
            .then((text) => {
                warning.textContent = text;
                return null;
            })
            .catch(() => null);
    };

    const receive = (event) => {
        const message = event.data;
        if (!message) {
            return;
        }
        if (config.showblocked && message.type === 'blocked' && typeof message.url === 'string') {
            blocked(message.url);
            return;
        }
        if (config.autoheight && message.type === 'height' && Number.isFinite(message.height) && message.height >= 0) {
            frame.style.height = message.height + 'px';
            return;
        }
        if (message.type === 'upload' && Number.isInteger(message.id) && message.data instanceof ArrayBuffer) {
            upload(message.id, new Blob([message.data], {type: String(message.mimetype || '')}), message.filename);
            return;
        }
        if (message.type === 'record' && Number.isInteger(message.id)) {
            record(message);
            return;
        }
        if (message.type !== 'call' || !Number.isInteger(message.id) || typeof message.action !== 'string') {
            return;
        }
        Promise.resolve()
            .then(() => handle(message.action, message.data))
            .then((result) => post({type: 'result', id: message.id, result: result === undefined ? null : result}))
            .catch((error) => post({
                type: 'result',
                id: message.id,
                error: (error && error.message) || String(error),
                code: codeOf(error),
            }));
    };

    // Only the document that the page rendered in the frame knows the nonce. A page that the frame navigates to
    // later cannot connect, although it is the same window.
    window.addEventListener('message', (event) => {
        const message = event.data;
        if (port || event.source !== frame.contentWindow || !message || message.type !== 'miniapp:connect' ||
                message.nonce !== config.nonce || event.ports.length !== 1) {
            return;
        }
        port = event.ports[0];
        port.onmessage = receive;
        port.postMessage({type: 'connected', initdata: config.initdata, autoheight: config.autoheight,
            colourmode: colourMode(), userpictureurl: config.userpictureurl});
        new MutationObserver(() => port.postMessage({type: 'colourmode', mode: colourMode()}))
            .observe(document.documentElement, {attributes: true, attributeFilter: ['data-bs-theme']});
    });
};
