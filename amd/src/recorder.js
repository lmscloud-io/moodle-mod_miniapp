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
 * Dialog in which the page records audio or video for the mini app.
 *
 * Browsers do not let the frame of the app use the camera or the microphone, because its origin is opaque. The bridge
 * opens this dialog when the app asks for a recording, and uploads the recording that the user keeps.
 *
 * @module     mod_miniapp/recorder
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Modal from 'core/modal';
import ModalEvents from 'core/modal_events';
import Templates from 'core/templates';
import {getString} from 'core/str';

// The types to record in, in order of preference, and the extension of each: Moodle knows them as web_audio and
// web_video. Firefox records audio in Ogg, Chrome and Safari in MP4. Chrome hands over MP4 video only when it stops,
// so WebM comes first for video: its size is known while it records.
const TYPES = {
    audio: ['audio/ogg;codecs=opus', 'audio/mp4;codecs=opus', 'audio/mp4', 'audio/webm;codecs=opus', 'audio/webm'],
    video: ['video/webm;codecs=vp8,opus', 'video/webm', 'video/mp4;codecs=avc1,opus', 'video/mp4'],
};
const EXTENSIONS = {
    'audio/ogg': '.ogg',
    'audio/mp4': '.m4a',
    'audio/webm': '.webm',
    'video/mp4': '.mp4',
    'video/webm': '.webm',
};

// Speech, and a small picture, so that a few minutes of video fit in the usual upload limits.
const OPTIONS = {
    audio: {audioBitsPerSecond: 64000},
    video: {audioBitsPerSecond: 64000, videoBitsPerSecond: 1000000},
};
const CONSTRAINTS = {
    audio: {audio: true},
    video: {audio: true, video: {width: {ideal: 640}, height: {ideal: 480}}},
};

// The recorder hands over a piece of the recording every second, so the size is known while it records.
const SLICE = 1000;

/**
 * Format a duration as minutes and seconds.
 *
 * @param {number} milliseconds
 * @returns {string}
 */
const formatTime = (milliseconds) => {
    const seconds = Math.floor(milliseconds / 1000);
    return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
};

/**
 * The message for an error of getUserMedia() or of the MediaRecorder.
 *
 * @param {Error} error
 * @param {string} kind audio or video
 * @returns {Promise<string>}
 */
const errorMessage = (error, kind) => {
    const name = error && error.name;
    if (name === 'NotAllowedError' || name === 'SecurityError') {
        return getString('recordblocked' + kind, 'mod_miniapp');
    }
    if (name === 'NotFoundError' || name === 'OverconstrainedError') {
        return getString('recordnotfound' + kind, 'mod_miniapp');
    }
    if (name === 'NotReadableError' || name === 'AbortError') {
        return getString('recordnotreadable', 'mod_miniapp');
    }
    return getString('recordfailed', 'mod_miniapp', (error && error.message) || String(error));
};

/**
 * Let the user record audio or video in a dialog.
 *
 * The browser asks the user for the microphone and the camera when the dialog opens. The user can record again
 * until they keep a recording or close the dialog. The recording stops at the time limit, and before it gets larger
 * than the size limit.
 *
 * @param {Object} options
 * @param {boolean} options.video Whether to record video with the audio
 * @param {number} options.maxbytes The largest size of the recording in bytes
 * @param {number} options.maxseconds The longest duration of the recording, 0 for no limit
 * @returns {Promise<Object|null>} The recording that the user keeps, {blob, filename}, or null if they close the dialog
 *     without one
 */
export const record = async({video, maxbytes, maxseconds}) => {
    const kind = video ? 'video' : 'audio';
    const modal = await Modal.create({
        title: getString('record' + kind, 'mod_miniapp'),
        body: await Templates.render('mod_miniapp/recorder', {video}),
        large: video,
        removeOnClose: true,
    });
    const root = modal.getRoot()[0];
    const region = (name) => root.querySelector(`[data-region="${name}"]`);
    const button = (action) => root.querySelector(`[data-action="${action}"]`);
    const [loading, preview, playback, timer, dot, time, message] =
        ['loading', 'preview', 'playback', 'timer', 'dot', 'time', 'message'].map(region);

    // A recorder that hands over its data only when it stops gets an estimate of the size from the bit rate.
    const bytesPerSecond = Object.values(OPTIONS[kind]).reduce((sum, bits) => sum + bits, 0) / 8;
    const sizeLimitMessage = getString('recordsizelimit', 'mod_miniapp');
    sizeLimitMessage.catch(() => null);
    const tooLargeMessage = getString('recordtoolarge', 'mod_miniapp');
    tooLargeMessage.catch(() => null);

    let stream = null;
    let recorder = null;
    let chunks = [];
    let size = 0;
    let largest = 0;
    let recording = null;
    let kept = null;
    let url = null;
    let started = 0;
    let ticker = null;
    let closed = false;

    const showButtons = (...actions) => {
        ['retry', 'start', 'stop', 'again', 'use'].forEach((action) => {
            button(action).hidden = !actions.includes(action);
        });
        if (actions.length) {
            button(actions[actions.length - 1]).focus();
        }
    };
    const showMessage = (text) => {
        message.textContent = text;
        message.hidden = !text;
    };
    const fail = async(error) => {
        const text = await errorMessage(error, kind);
        if (!closed) {
            showMessage(text);
            showButtons('retry');
        }
    };
    const stopStream = () => {
        if (stream) {
            stream.getTracks().forEach((track) => track.stop());
            stream = null;
        }
    };
    const clearPlayback = () => {
        playback.hidden = true;
        playback.removeAttribute('src');
        if (url) {
            URL.revokeObjectURL(url);
            url = null;
        }
    };

    // Ready to record: the preview of the camera and the start button.
    const ready = () => {
        clearPlayback();
        showMessage('');
        recording = null;
        timer.hidden = true;
        if (preview) {
            preview.srcObject = stream;
            preview.hidden = false;
        }
        showButtons('start');
    };

    const connect = () => {
        stopStream();
        showMessage('');
        showButtons();
        if (!navigator.mediaDevices || !window.MediaRecorder) {
            loading.hidden = true;
            getString('recordunsupported', 'mod_miniapp').then(showMessage).catch(() => null);
            return;
        }
        loading.hidden = false;
        navigator.mediaDevices.getUserMedia(CONSTRAINTS[kind]).then((result) => {
            loading.hidden = true;
            stream = result;
            if (closed) {
                stopStream();
            } else {
                ready();
            }
            return null;
        }).catch((error) => {
            loading.hidden = true;
            return fail(error);
        });
    };

    const stop = () => {
        clearInterval(ticker);
        dot.hidden = true;
        if (recorder && recorder.state !== 'inactive') {
            recorder.stop();
        }
    };

    // The next piece of the recording, and the last one, which comes after stop(), must still fit.
    const full = () => {
        const expected = Math.max(size, (Date.now() - started) / 1000 * bytesPerSecond);
        return expected + 2 * Math.max(largest, bytesPerSecond) > maxbytes;
    };
    const stopFull = () => {
        stop();
        sizeLimitMessage.then(showMessage).catch(() => null);
    };

    const tick = () => {
        const elapsed = Date.now() - started;
        time.textContent = formatTime(elapsed) + (maxseconds > 0 ? ' / ' + formatTime(maxseconds * 1000) : '');
        if (maxseconds > 0 && elapsed >= maxseconds * 1000) {
            stop();
        } else if (full()) {
            stopFull();
        }
    };

    const start = () => {
        showMessage('');
        const type = TYPES[kind].find((candidate) => MediaRecorder.isTypeSupported(candidate));
        try {
            recorder = new MediaRecorder(stream, type ? {...OPTIONS[kind], mimeType: type} : OPTIONS[kind]);
        } catch (error) {
            fail(error);
            return;
        }
        chunks = [];
        size = 0;
        largest = 0;
        recorder.addEventListener('dataavailable', (event) => {
            if (!event.data.size) {
                return;
            }
            chunks.push(event.data);
            size += event.data.size;
            largest = Math.max(largest, event.data.size);
            if (recorder.state === 'recording' && full()) {
                stopFull();
            }
        });
        // The recorder also stops by itself, for example when the device goes away.
        recorder.addEventListener('stop', () => {
            clearInterval(ticker);
            dot.hidden = true;
            const mimetype = (recorder.mimeType || type || '').split(';')[0] || (video ? 'video/webm' : 'audio/webm');
            const blob = new Blob(chunks, {type: mimetype});
            if (closed) {
                return;
            }
            if (preview) {
                preview.hidden = true;
            }
            // The estimate of the size can be short for a recorder that hands over its data only when it stops.
            if (blob.size > maxbytes) {
                tooLargeMessage.then(showMessage).catch(() => null);
                showButtons('again');
                return;
            }
            recording = {blob, filename: 'recording' + (EXTENSIONS[mimetype] || '.webm')};
            url = URL.createObjectURL(recording.blob);
            playback.src = url;
            playback.hidden = false;
            showButtons('again', 'use');
        });
        recorder.addEventListener('error', (event) => {
            stop();
            fail(event.error);
        });
        recorder.start(SLICE);
        started = Date.now();
        tick();
        ticker = setInterval(tick, 250);
        timer.hidden = false;
        dot.hidden = false;
        showButtons('stop');
    };

    const actions = {
        retry: connect,
        start,
        stop,
        again: ready,
        use: () => {
            kept = recording;
            modal.destroy();
        },
    };
    root.addEventListener('click', (event) => {
        const target = event.target.closest('[data-action]');
        if (target && actions[target.dataset.action]) {
            actions[target.dataset.action]();
        }
    });

    return new Promise((resolve) => {
        modal.getRoot().on(ModalEvents.hidden, () => {
            closed = true;
            stop();
            stopStream();
            clearPlayback();
            resolve(kept);
        });
        modal.show();
        connect();
    });
};
