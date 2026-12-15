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
 * Tools of a code textarea of the activity form: load the text of a file dropped on the field or chosen with the link
 * under it, and copy or download the text with the buttons over it.
 *
 * @module     mod_miniapp/code_textarea
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import 'core/copy_to_clipboard';
import Notification from 'core/notification';
import {getString} from 'core/str';
import Templates from 'core/templates';

/** @var {string} The class of the field while files are dragged over it */
const DROPPING = 'mod_miniapp-dropping';

/**
 * Whether a drag carries files
 *
 * @param {DragEvent} e
 * @returns {boolean}
 */
const hasFiles = (e) => Array.from(e.dataTransfer?.types || []).includes('Files');

/**
 * Loads one file of an accepted type into the field, after the user confirms when the field is not empty
 *
 * @param {HTMLTextAreaElement} textarea
 * @param {string[]} accept the extensions, with their dots
 * @param {File[]} files
 */
const load = async(textarea, accept, files) => {
    const file = files.length === 1 ? files[0] : null;
    if (!file || !accept.some((extension) => file.name.toLowerCase().endsWith(extension))) {
        Notification.alert(getString('error'), getString('codefiletype', 'mod_miniapp', accept.join(', ')));
        return;
    }
    if (textarea.value.trim() !== '') {
        const confirmed = await Notification.saveCancelPromise(
            getString('codereplacetitle', 'mod_miniapp'),
            getString('codereplace', 'mod_miniapp', file.name),
            getString('codereplacebutton', 'mod_miniapp'),
            {triggerElement: textarea}
        ).then(() => true, () => false);
        if (!confirmed) {
            return;
        }
    }
    textarea.value = await file.text();
    textarea.dispatchEvent(new Event('input', {bubbles: true}));
    textarea.dispatchEvent(new Event('change', {bubbles: true}));
};

/**
 * Downloads the text of the field as a file
 *
 * @param {HTMLTextAreaElement} textarea
 * @param {string} filename
 */
const download = (textarea, filename) => {
    const types = {html: 'text/html', json: 'application/json'};
    const type = types[filename.split('.').pop()] || 'text/plain';
    const url = URL.createObjectURL(new Blob([textarea.value], {type}));
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 0);
};

/**
 * Adds the buttons over the field and the hint under it, and loads the files that the user drops on the field or chooses
 *
 * @param {Object} context the context of the template mod_miniapp/code_textarea_tools
 */
export const init = async(context) => {
    const textarea = document.getElementById(context.id);
    if (!textarea) {
        return;
    }
    const {html, js} = await Templates.renderForPromise('mod_miniapp/code_textarea_tools', context);
    textarea.insertAdjacentHTML('afterend', html);
    Templates.runTemplateJS(js);
    const focused = document.activeElement === textarea;
    document.getElementById(context.id + '_field').prepend(textarea);
    if (focused) {
        textarea.focus();
    }
    const hint = document.getElementById(context.id + '_hint');
    const buttons = document.getElementById(context.id + '_buttons');
    const input = hint.querySelector('input[type=file]');
    const accept = context.accept.split(',');
    const describedby = textarea.getAttribute('aria-describedby');
    textarea.setAttribute('aria-describedby', describedby ? describedby + ' ' + hint.id : hint.id);

    const update = () => {
        buttons.hidden = textarea.value === '';
    };
    update();
    textarea.addEventListener('input', update);

    const over = (e) => {
        if (hasFiles(e)) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
            textarea.classList.add(DROPPING);
        }
    };
    textarea.addEventListener('dragenter', over);
    textarea.addEventListener('dragover', over);
    textarea.addEventListener('dragleave', () => textarea.classList.remove(DROPPING));
    textarea.addEventListener('drop', (e) => {
        if (hasFiles(e)) {
            e.preventDefault();
            textarea.classList.remove(DROPPING);
            load(textarea, accept, Array.from(e.dataTransfer.files));
        }
    });
    hint.querySelector('[data-action="mod_miniapp-choosefile"]').addEventListener('click', (e) => {
        e.preventDefault();
        input.click();
    });
    input.addEventListener('change', () => {
        const files = Array.from(input.files);
        input.value = '';
        load(textarea, accept, files);
    });
    buttons.querySelector('[data-action="mod_miniapp-download"]').addEventListener('click', () => {
        download(textarea, context.filename);
    });
};
