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
 * data, hands each call of the app to the backend's page module and posts the results back. The page module
 * decides how the calls reach the server; the default is mod_miniapp/transport. A frame with the height auto
 * gets the height of the document that the app reports. The app gets the colour mode of the page when it
 * connects and whenever it changes.
 *
 * @module     mod_miniapp/bridge
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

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
            port.postMessage({type: 'result', id: message.id, error: error.message || String(error)});
        }
    };

    const handle = pagemodule.init({
        cmid: config.cmid,
        view: config.view,
        interval: config.interval,
        post: (name, data) => {
            if (port) {
                port.postMessage({type: 'message', name: String(name), data});
            }
        },
    });

    const receive = (event) => {
        const message = event.data;
        if (config.autoheight && message && message.type === 'height' && Number.isFinite(message.height) &&
                message.height >= 0) {
            frame.style.height = message.height + 'px';
            return;
        }
        if (!message || message.type !== 'call' || !Number.isInteger(message.id) || typeof message.action !== 'string') {
            return;
        }
        Promise.resolve()
            .then(() => handle(message.action, message.data))
            .then((result) => post({type: 'result', id: message.id, result: result === undefined ? null : result}))
            .catch((error) => post({type: 'result', id: message.id, error: (error && error.message) || String(error)}));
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
            colourmode: colourMode()});
        new MutationObserver(() => port.postMessage({type: 'colourmode', mode: colourMode()}))
            .observe(document.documentElement, {attributes: true, attributeFilter: ['data-bs-theme']});
    });
};
