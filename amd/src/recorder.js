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
 * Dialog in which the page records audio or video, or takes a photo, for the mini app.
 *
 * Browsers do not let the frame of the app use the camera or the microphone, because its origin is opaque. The bridge
 * opens this dialog when the app asks for a recording or a photo, and uploads the one that the user keeps.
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
    photo: {video: {width: {ideal: 1920}, height: {ideal: 1080}}},
};

// A photo is a JPEG image of at most this many pixels on its longest side, as the skill asks of uploaded photos.
const PHOTO_SIZE = 1600;
const PHOTO_QUALITY = 0.85;

// Whether the user wants the preview of the camera mirrored, in the storage of the browser: mirrored by default.
const MIRROR_KEY = 'mod_miniapp_recorder_mirror';

// The recorder hands over a piece of the recording every second, so the size is known while it records.
const SLICE = 1000;

// The meter of the microphone shows the loudness as bars, the newest on the right, with a new bar every 50 ms.
const BARS = 48;
const BAR_INTERVAL = 50;
// Speech has a root mean square of about 0.05 to 0.25, which fills the meter.
const LOUDNESS_SCALE = 4;

// The buttons of the dialog, the last ones in its footer.
const ACTIONS = ['start', 'stop', 'retry', 'again', 'use'];
const FOOTER_ACTIONS = ['retry', 'again', 'use'];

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
 * A size as display_size() shows it, such as 2.0 MB
 *
 * @param {number} bytes
 * @returns {Promise<string>}
 */
const displaySize = async(bytes) => {
    const units = ['sizeb', 'sizekb', 'sizemb', 'sizegb'];
    const magnitude = Math.max(0, Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024))));
    const unit = await getString(units[magnitude], 'core');
    const value = magnitude ? (bytes / 1024 ** magnitude).toFixed(1) : String(Math.round(bytes));
    return `${value}\u00a0${unit}`;
};

/**
 * The message for an error of getUserMedia() or of the MediaRecorder.
 *
 * @param {Error} error
 * @param {string} kind audio, video or photo
 * @returns {Promise<string>}
 */
const errorMessage = (error, kind) => {
    // Mdlcode assume: kind ['audio', 'video', 'photo'].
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
 * Whether the preview of the camera is mirrored, as the user last chose.
 *
 * @returns {boolean}
 */
const getMirror = () => {
    try {
        return window.localStorage.getItem(MIRROR_KEY) !== '0';
    } catch (error) {
        return true;
    }
};

/**
 * Remember whether the user wants the preview of the camera mirrored.
 *
 * @param {boolean} mirrored
 */
const saveMirror = (mirrored) => {
    try {
        window.localStorage.setItem(MIRROR_KEY, mirrored ? '1' : '0');
    } catch (error) {
        // The browser does not let the page store it: the choice lasts until the dialog closes.
    }
};

/**
 * Let the user record audio or video, or take a photo, in a dialog.
 *
 * The browser asks the user for the microphone and the camera when the dialog opens. The user can record again
 * until they keep a recording or close the dialog. The recording stops at the time limit, and before it gets larger
 * than the size limit. The preview of the camera can be mirrored; the recording and the photo never are.
 *
 * @param {Object} options
 * @param {string} options.kind audio, video, or photo for a JPEG image from the camera
 * @param {number} options.maxbytes The largest size of the recording or the photo in bytes
 * @param {number} options.maxseconds The longest duration of the recording, 0 for no limit
 * @param {string} options.prompt Plain text of the app for the user, such as the question to answer, or empty
 * @returns {Promise<Object|null>} The recording or the photo that the user keeps, {blob, filename}, or null if they
 *     close the dialog without one
 */
export const record = async({kind, maxbytes, maxseconds, prompt}) => {
    const video = kind === 'video';
    const photo = kind === 'photo';
    const camera = video || photo;
    const maxtime = maxseconds > 0 && !photo ? formatTime(maxseconds * 1000) : '';
    const [body, footer] = await Promise.all([
        Templates.render('mod_miniapp/recorder', {audio: !camera, camera, video, photo, prompt, maxtime}),
        Templates.render('mod_miniapp/recorder_footer', {photo}),
    ]);
    const modal = await Modal.create({
        title: getString('record' + kind, 'mod_miniapp'),
        body,
        footer,
        large: camera,
        removeOnClose: true,
    });
    const root = modal.getRoot()[0];
    const region = (name) => root.querySelector(`[data-region="${name}"]`);
    const button = (action) => root.querySelector(`[data-action="${action}"]`);
    const [loading, preview, mirror, playback, meter, message, controls, hint, timer, dot, time, progress, bar] =
        ['loading', 'preview', 'mirror', 'playback', 'meter', 'message', 'controls', 'hint', 'timer', 'dot', 'time',
            'progress', 'bar'].map(region);

    // A recorder that hands over its data only when it stops gets an estimate of the size from the bit rate.
    const bytesPerSecond = Object.values(OPTIONS[kind] || {}).reduce((sum, bits) => sum + bits, 0) / 8;
    const sizeLimitMessage = getString('recordsizelimit', 'mod_miniapp');
    sizeLimitMessage.catch(() => null);
    const tooLargeMessage = displaySize(maxbytes).then((size) => getString('dndmaxbytes', 'core_error', {size}));
    tooLargeMessage.catch(() => null);

    // The preview of the camera, mirrored as the user chose, as in video calls.
    if (mirror) {
        const checkbox = mirror.querySelector('input');
        checkbox.checked = getMirror();
        preview.classList.toggle('mod_miniapp-recorder-mirrored', checkbox.checked);
        checkbox.addEventListener('change', () => {
            preview.classList.toggle('mod_miniapp-recorder-mirrored', checkbox.checked);
            saveMirror(checkbox.checked);
        });
    }
    const showPreview = (shown) => {
        if (preview) {
            preview.hidden = !shown;
            mirror.hidden = !shown;
        }
    };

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

    // The start and stop buttons are in the body, under the meter or the camera; the others in the footer.
    const showButtons = (...actions) => {
        ACTIONS.forEach((action) => {
            button(action).hidden = !actions.includes(action);
        });
        controls.hidden = !actions.includes('start') && !actions.includes('stop');
        if (actions.some((action) => FOOTER_ACTIONS.includes(action))) {
            modal.showFooter();
        } else {
            modal.hideFooter();
        }
        if (actions.length) {
            button(actions[actions.length - 1]).focus();
        }
    };
    const showMessage = (text) => {
        message.textContent = text;
        message.hidden = !text;
    };

    // The meter of the microphone, for audio: the user sees that the microphone hears them before and while they
    // record. Without the Web Audio API, or while the browser keeps the audio suspended, the bars stay low.
    let audioContext = null;
    let analyser = null;
    let samples = null;
    let levels = [];
    let meterTimer = null;
    let meterColour = '';
    const listen = () => {
        analyser = null;
        if (!meter || !window.AudioContext) {
            return;
        }
        try {
            audioContext = audioContext || new AudioContext();
            analyser = audioContext.createAnalyser();
            analyser.fftSize = 1024;
            audioContext.createMediaStreamSource(stream).connect(analyser);
            samples = new Uint8Array(analyser.fftSize);
        } catch (error) {
            analyser = null;
        }
    };
    const drawMeter = () => {
        const ratio = window.devicePixelRatio || 1;
        const width = meter.clientWidth;
        const height = meter.clientHeight;
        if (!width || !height) {
            return;
        }
        if (meter.width !== Math.round(width * ratio) || meter.height !== Math.round(height * ratio)) {
            meter.width = Math.round(width * ratio);
            meter.height = Math.round(height * ratio);
        }
        const context = meter.getContext('2d');
        context.setTransform(ratio, 0, 0, ratio, 0, 0);
        context.clearRect(0, 0, width, height);
        context.fillStyle = meterColour;
        const step = width / BARS;
        const barWidth = Math.max(2, step / 2);
        context.beginPath();
        levels.forEach((level, index) => {
            const barHeight = Math.max(barWidth, level * height);
            const x = index * step + (step - barWidth) / 2;
            const y = (height - barHeight) / 2;
            if (context.roundRect) {
                context.roundRect(x, y, barWidth, barHeight, barWidth / 2);
            } else {
                context.rect(x, y, barWidth, barHeight);
            }
        });
        context.fill();
    };
    const measure = () => {
        analyser.getByteTimeDomainData(samples);
        const sum = samples.reduce((total, value) => total + ((value - 128) / 128) ** 2, 0);
        levels.push(Math.min(1, Math.sqrt(sum / samples.length) * LOUDNESS_SCALE));
        levels.shift();
        drawMeter();
    };
    // Shows the meter, in red while recording, or hides it without a state.
    const showMeter = (state) => {
        clearInterval(meterTimer);
        if (!meter) {
            return;
        }
        meter.hidden = !analyser || !state;
        if (meter.hidden) {
            return;
        }
        meter.classList.toggle('text-danger', state === 'recording');
        meter.classList.toggle('text-muted', state !== 'recording');
        meterColour = getComputedStyle(meter).color;
        audioContext.resume().catch(() => null);
        levels = new Array(BARS).fill(0);
        drawMeter();
        meterTimer = setInterval(measure, BAR_INTERVAL);
    };

    const fail = async(error) => {
        const text = await errorMessage(error, kind);
        if (!closed) {
            showMeter(null);
            showPreview(false);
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

    // Ready to record: the meter of the microphone or the preview of the camera, and the start button.
    const ready = () => {
        clearPlayback();
        showMessage('');
        recording = null;
        timer.hidden = true;
        if (hint) {
            hint.hidden = false;
            progress.hidden = true;
        }
        if (preview) {
            preview.srcObject = stream;
        }
        showPreview(true);
        showMeter('ready');
        showButtons('start');
    };

    const connect = () => {
        stopStream();
        showMeter(null);
        showPreview(false);
        showMessage('');
        showButtons();
        if (!navigator.mediaDevices || (!photo && !window.MediaRecorder)) {
            loading.hidden = true;
            getString(photo ? 'recordunsupportedphoto' : 'recordunsupported', 'mod_miniapp')
                .then(showMessage).catch(() => null);
            return;
        }
        loading.hidden = false;
        navigator.mediaDevices.getUserMedia(CONSTRAINTS[kind]).then((result) => {
            loading.hidden = true;
            stream = result;
            if (closed) {
                stopStream();
            } else {
                listen();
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
        time.textContent = formatTime(elapsed) + (maxtime ? ' / ' + maxtime : '');
        if (bar) {
            bar.style.width = Math.min(100, elapsed / maxseconds / 10) + '%';
        }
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
            showMeter(null);
            showPreview(false);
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
        if (hint) {
            hint.hidden = true;
            progress.hidden = false;
        }
        tick();
        ticker = setInterval(tick, 250);
        timer.hidden = false;
        dot.hidden = false;
        showMeter('recording');
        showButtons('stop');
    };

    // The photo is what the camera sees, not mirrored, so that text on it reads the right way.
    const shoot = () => {
        const width = preview.videoWidth;
        const height = preview.videoHeight;
        if (!width || !height) {
            return;
        }
        const scale = Math.min(1, PHOTO_SIZE / Math.max(width, height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(width * scale);
        canvas.height = Math.round(height * scale);
        canvas.getContext('2d').drawImage(preview, 0, 0, canvas.width, canvas.height);
        showButtons();
        canvas.toBlob((blob) => {
            if (closed) {
                return;
            }
            if (!blob) {
                ready();
                return;
            }
            showPreview(false);
            if (blob.size > maxbytes) {
                tooLargeMessage.then(showMessage).catch(() => null);
                showButtons('again');
                return;
            }
            recording = {blob, filename: 'photo.jpg'};
            url = URL.createObjectURL(blob);
            playback.src = url;
            playback.hidden = false;
            showButtons('again', 'use');
        }, 'image/jpeg', PHOTO_QUALITY);
    };

    const actions = {
        retry: connect,
        start: photo ? shoot : start,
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
            showMeter(null);
            stopStream();
            clearPlayback();
            if (audioContext) {
                audioContext.close().catch(() => null);
            }
            resolve(kept);
        });
        modal.show();
        connect();
    });
};
