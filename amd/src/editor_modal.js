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
 * Embedded eXeLearning editor modal.
 *
 * Opens the editor (served by editor/index.php) in a full-window overlay iframe
 * and drives the postMessage protocol with it: EXELEARNING_READY handshake,
 * DOCUMENT_CHANGED to track unsaved work, and EXPORT_FILE to get the package
 * back before POSTing it to editor/save.php. The editor loads the current .elpx
 * itself from `initialProjectUrl` (editor/index.php), so no OPEN_FILE is sent.
 *
 * @module      mod_exelearning/editor_modal
 * @copyright   2025 eXeLearning
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {get_string as getString} from 'core/str';
import Log from 'core/log';

let overlay = null;
let iframe = null;
let saveBtn = null;
let loadingModal = null;
let editorOrigin = '*';

let isSaving = false;
// Bumped by each change of the error box: a translation that resolves after a newer
// change must not put back what it replaced.
let errorVersion = 0;
let hasUnsavedChanges = false;
let session = null;
let requestCounter = 0;
let errorBox = null;

const FIXED_EXPORT_FORMAT = 'elpx';

/**
 * Resolve the origin of a URL, falling back to a wildcard on failure.
 *
 * @param {string} url The URL to inspect.
 * @returns {string} The resolved origin, or '*' if it cannot be parsed.
 */
const getOrigin = (url) => {
    try {
        return new URL(url, window.location.href).origin;
    } catch {
        return '*';
    }
};

/**
 * Generate a unique request identifier for bridge messages.
 *
 * @param {string} prefix A prefix describing the request type.
 * @returns {string} A unique request identifier.
 */
const nextRequestId = (prefix) => {
    requestCounter += 1;
    return `${prefix}-${Date.now()}-${requestCounter}`;
};

/**
 * Rewrite the revision segment of a package URL and add a cache buster.
 *
 * @param {string} url The original package URL.
 * @param {number|string} revision The new revision number.
 * @returns {string} The updated URL, or the original if it cannot be rewritten.
 */
const updatePackageUrlRevision = (url, revision) => {
    if (!url || !revision) {
        return url;
    }
    const normalizedRevision = String(revision).replace(/[^0-9]/g, '');
    if (!normalizedRevision) {
        return url;
    }
    const updated = url.replace(/(\/mod_exelearning\/package\/)(\d+)(\/)/, `$1${normalizedRevision}$3`);
    if (updated === url) {
        return url;
    }
    const separator = updated.includes('?') ? '&' : '?';
    return `${updated}${separator}v=${normalizedRevision}-${Date.now()}`;
};

/**
 * Persist an updated package URL on the session and the open button dataset.
 *
 * @param {string} newUrl The new package URL to store.
 * @returns {void}
 */
const persistUpdatedPackageUrl = (newUrl) => {
    if (!newUrl || !session) {
        return;
    }
    session.packageUrl = newUrl;
    const selector = `[data-action="mod_exelearning/editor-open"][data-cmid="${String(session.cmid)}"]`;
    const openButton = document.querySelector(selector);
    if (openButton?.dataset) {
        openButton.dataset.packageurl = newUrl;
    }
};

/**
 * Rewrite the revision segment of a content URL and add a cache buster.
 *
 * @param {string} url The original content URL.
 * @param {number|string} revision The new revision number.
 * @returns {string} The updated URL, or the original if it cannot be rewritten.
 */
const updateContentUrlRevision = (url, revision) => {
    if (!url || !revision) {
        return url;
    }
    const normalizedRevision = String(revision).replace(/[^0-9]/g, '');
    if (!normalizedRevision) {
        return url;
    }
    const updated = url.replace(/(\/mod_exelearning\/content\/)(\d+)(\/)/, `$1${normalizedRevision}$3`);
    if (updated === url) {
        return url;
    }
    const separator = updated.includes('?') ? '&' : '?';
    return `${updated}${separator}v=${normalizedRevision}-${Date.now()}`;
};

/**
 * Refresh the activity content iframe so it points at the new revision.
 *
 * @param {number|string} revision The new revision number.
 * @returns {void}
 */
const refreshActivityIframe = (revision) => {
    const activityIframe = document.getElementById('exelearningobject');
    if (!activityIframe || !activityIframe.src) {
        return;
    }
    const refreshedSrc = updateContentUrlRevision(activityIframe.src, revision);
    if (refreshedSrc && refreshedSrc !== activityIframe.src) {
        activityIframe.src = refreshedSrc;
    }
};

/**
 * Set the save button label from a language string, with a fallback.
 *
 * @param {string} key The language string key.
 * @param {string} fallback The fallback text if the string cannot be loaded.
 * @returns {Promise<void>}
 */
const setSaveLabel = async(key, fallback) => {
    const element = saveBtn;
    if (!saveBtn) {
        return;
    }
    try {
        const text = await getString(key, key === 'closebuttontitle' ? 'core' : 'mod_exelearning');
        element.innerHTML = '<i class="fa fa-graduation-cap mr-1" aria-hidden="true"></i> ' + text;
    } catch {
        element.innerHTML = '<i class="fa fa-graduation-cap mr-1" aria-hidden="true"></i> ' + fallback;
    }
};

/**
 * Build and append the saving loading modal element.
 *
 * @returns {Promise<HTMLElement>} The created modal element.
 */
const createLoadingModal = async() => {
    const modal = document.createElement('div');
    modal.className = 'exeweb-loading-modal';
    modal.id = 'exeweb-loading-modal';
    // Announced: while it shows, the editor cannot be closed (see close()).
    modal.setAttribute('role', 'status');

    let savingText = 'Saving...';
    let waitText = 'Please wait while the file is being saved.';
    try {
        savingText = await getString('saving', 'mod_exelearning');
        waitText = await getString('savingwait', 'mod_exelearning');
    } catch {
        // Use defaults.
    }

    modal.innerHTML = `
        <div class="exeweb-loading-modal__content">
            <div class="exeweb-loading-modal__spinner"></div>
            <h3 class="exeweb-loading-modal__title">${savingText}</h3>
            <p class="exeweb-loading-modal__message">${waitText}</p>
        </div>
    `;


    return modal;
};

/**
 * Show the saving loading modal, creating it if necessary.
 *
 * @returns {Promise<void>}
 */
const showLoadingModal = async() => {
    if (!loadingModal) {
        const current = session;
        const modal = await createLoadingModal();
        if (session !== current) {
            return;
        }
        loadingModal = modal;
        document.body.appendChild(modal);
    }
    loadingModal.classList.add('is-visible');
};

/**
 * Hide the saving loading modal if it exists.
 *
 * @returns {void}
 */
const hideLoadingModal = () => {
    if (loadingModal) {
        loadingModal.classList.remove('is-visible');
    }
};

/**
 * Remove the saving loading modal from the DOM.
 *
 * @returns {void}
 */
const removeLoadingModal = () => {
    if (loadingModal) {
        loadingModal.remove();
        loadingModal = null;
    }
};

/**
 * Ask the user to confirm closing when there are unsaved changes.
 *
 * @returns {Promise<boolean>} True if the close should be cancelled.
 */
const checkUnsavedChanges = async() => {
    if (!hasUnsavedChanges) {
        return false;
    }
    let message = 'You have unsaved changes. Are you sure you want to close?';
    try {
        message = await getString('unsavedchanges', 'mod_exelearning');
    } catch {
        // Use default.
    }
    return !window.confirm(message);
};

/**
 * Post a message to the embedded editor iframe.
 *
 * @param {object} message The message payload to send.
 * @param {Transferable[]} [transfer] Optional transferable objects.
 * @returns {void}
 */
const postToEditor = (message, transfer) => {
    if (!iframe?.contentWindow) {
        return;
    }
    if (transfer && transfer.length) {
        iframe.contentWindow.postMessage(message, editorOrigin, transfer);
    } else {
        iframe.contentWindow.postMessage(message, editorOrigin);
    }
};

/**
 * Toggle the saving state, updating the button and loading modal.
 *
 * @param {boolean} saving Whether a save is in progress.
 * @returns {Promise<void>}
 */
const setSavingState = async(saving) => {
    const current = session;
    isSaving = saving;
    if (!saveBtn) {
        return;
    }
    saveBtn.disabled = saving;
    if (saving) {
        await setSaveLabel('saving', 'Saving...');
        if (session === current) {
            await showLoadingModal();
        }
    } else {
        hideLoadingModal();
        await setSaveLabel('savetomoodle', 'Save to Moodle');
    }
};

/**
 * Upload an exported package to Moodle and refresh the activity view.
 *
 * @param {object} payload The export payload from the editor.
 * @returns {Promise<void>}
 */
const uploadExportedFile = async(payload) => {
    const current = session;
    const bytes = payload?.bytes;
    if (!bytes) {
        throw new Error('Missing export bytes');
    }

    const filename = payload.filename || 'package.elpx';
    const mimeType = payload.mimeType || 'application/zip';

    const blob = new Blob([bytes], {type: mimeType});
    const formData = new FormData();
    formData.append('package', blob, filename);
    formData.append('format', FIXED_EXPORT_FORMAT);
    formData.append('cmid', String(session.cmid));
    formData.append('sesskey', session.sesskey);

    // The caller holds current.uploading until this returns: fetch() resolves with the
    // headers, before the body says what the server stored, and a close waits for it.
    const response = await fetch(session.saveUrl, {
        method: 'POST',
        signal: current.controller.signal,
        body: formData,
        credentials: 'include',
    });

    // A non-JSON body (e.g. a web server 413 page when the package exceeds
    // post_max_size) is a failure too, not an unreported SyntaxError.
    let result = null;
    try {
        result = await response.json();
    } catch {
        result = null;
    }
    if (session !== current) {
        return;
    }
    if (!response.ok || !result?.success) {
        throw new Error(result?.error || `HTTP ${response.status}`);
    }

    const updatedPackageUrl = updatePackageUrlRevision(session.packageUrl, result.revision);
    persistUpdatedPackageUrl(updatedPackageUrl);
    refreshActivityIframe(result.revision);

    hasUnsavedChanges = false;
    await setSaveLabel('savedsuccess', 'Saved successfully');
    if (session !== current) {
        return;
    }
    close(true);

    // Reload the activity page so the server-rendered blocks (detected gradable
    // iDevices banner, participation summary, gradebook-driven UI) reflect the
    // re-synced gradebook after save.php re-scanned the package. Refreshing only
    // the content iframe would leave those stale (e.g. a removed trueorfalse
    // would still show in "Gradable iDevices detected").
    window.location.reload();
};

/**
 * Show (or clear, with an empty detail) a save failure in the overlay header.
 *
 * Rendered inside the overlay because it sits above Moodle's page notifications
 * and modals (z-index 9999), which would otherwise be hidden behind it.
 *
 * @param {string} detail The error detail, or '' to clear the message.
 * @returns {Promise<void>}
 */
const showSaveError = async(detail) => {
    const element = errorBox;
    const version = ++errorVersion;
    if (!errorBox) {
        return;
    }
    if (!detail) {
        element.hidden = true;
        element.textContent = '';
        return;
    }
    let text = detail;
    try {
        text = await getString('editorsavefailed', 'mod_exelearning', detail);
    } catch {
        // Show the detail alone.
    }
    // A newer message, or the clearing of a late export that is now uploading, wins.
    if (version === errorVersion) {
        element.textContent = text;
        element.hidden = false;
    }
};

/**
 * Report a failed save to the teacher and re-enable the save button.
 *
 * @param {*} error The error or editor-supplied error detail.
 * @returns {Promise<void>}
 */
const handleSaveFailure = async(error) => {
    const current = session;
    Log.error('[editor_modal] Save failed:', error);
    await showSaveError(String(error?.message || error || 'Error'));
    // A late export may have started its upload meanwhile: that keeps the save locked.
    if (session === current && !current.uploading) {
        await setSavingState(false);
    }
};

/**
 * Request the editor to export the current document for saving.
 *
 * @returns {Promise<void>}
 */
const requestExport = async() => {
    if (isSaving || !iframe?.contentWindow) {
        return;
    }

    const current = session;
    // Lock and replace the request synchronously, before translations or a second save
    // shortcut can run: an earlier export arriving meanwhile is no longer answerable.
    current.requestId = nextRequestId('export');
    showSaveError('');
    await setSavingState(true);
    if (session !== current) {
        return;
    }
    current.timer = setTimeout(() => {
        // The request stays answerable: a slow export that still arrives is uploaded,
        // unless a new save request has replaced it.
        handleSaveFailure(new Error('Export timed out'));
    }, 120000);

    postToEditor({
        type: 'REQUEST_EXPORT',
        requestId: current.requestId,
        data: {
            format: FIXED_EXPORT_FORMAT,
            filename: 'package.elpx',
        },
    });
};

/**
 * Check that a postMessage event really comes from the embedded editor frame.
 *
 * Both the editor protocol and the `exeweb-editor` messages of the injected
 * moodle_exe_bridge.js must enforce this source/origin boundary (RIE-010).
 *
 * @param {MessageEvent} event The incoming message event.
 * @returns {boolean} Whether the event belongs to the active editor iframe.
 */
const isEditorBridgeMessage = (event) => {
    if (!iframe?.contentWindow || event.source !== iframe.contentWindow || !event.data) {
        return false;
    }
    if (editorOrigin !== '*' && event.origin !== editorOrigin) {
        return false;
    }
    return true;
};

/**
 * Handle protocol messages received from the embedded editor bridge.
 *
 * @param {MessageEvent} event The incoming message event.
 * @returns {Promise<void>}
 */
const handleBridgeMessage = async(event) => {
    if (!isEditorBridgeMessage(event)) {
        return;
    }

    const data = event.data;

    switch (data.type) {
        case 'EXELEARNING_READY':
            postToEditor({
                type: 'CONFIGURE',
                requestId: nextRequestId('configure'),
                data: {
                    hideUI: {
                        fileMenu: true,
                        saveButton: true,
                        userMenu: true,
                    },
                },
            });
            break;

        case 'DOCUMENT_LOADED':
            if (saveBtn && !isSaving) {
                saveBtn.disabled = false;
            }
            break;

        case 'DOCUMENT_CHANGED':
            hasUnsavedChanges = true;
            break;

        case 'EXPORT_FILE':
        case 'REQUEST_EXPORT_ERROR': {
            const current = session;
            if (!current.requestId || data.requestId !== current.requestId) {
                return;
            }
            // Consume before awaiting the POST so a duplicate cannot start a second upload.
            clearTimeout(current.timer);
            current.requestId = null;
            if (data.type === 'REQUEST_EXPORT_ERROR') {
                await handleSaveFailure(data.error);
                return;
            }
            // The save is this export's from now on, before anything is awaited: a close
            // by the teacher waits for it (see close()), and the notice of a timeout that
            // is still being translated is not shown over it.
            current.uploading = true;
            showSaveError('');
            let failure = null;
            try {
                if (!isSaving) {
                    // The export outlived its timeout: lock the save again for the upload.
                    await setSavingState(true);
                }
                if (session === current) {
                    await uploadExportedFile(data);
                }
            } catch (error) {
                failure = error;
            } finally {
                current.uploading = false;
            }
            if (failure && session === current) {
                await handleSaveFailure(failure);
            }
            break;
        }

        default:
            // Ctrl/Cmd+S inside the editor: moodle_exe_bridge.js forwards it as
            // `request-save`; it is the only message of that bridge still acted on.
            if (data.source === 'exeweb-editor' && data.type === 'request-save') {
                await requestExport();
            }
            break;
    }
};

/**
 * Close the editor overlay when the Escape key is pressed.
 *
 * @param {KeyboardEvent} event The keydown event.
 * @returns {void}
 */
const handleKeydown = (event) => {
    if (event.key === 'Escape') {
        close(false);
    }
};

/**
 * Close the editor overlay and tear down its state and listeners.
 *
 * @param {boolean} skipConfirm Skip the unsaved-changes confirmation when true.
 * @returns {Promise<void>}
 */
export const close = async(skipConfirm) => {
    if (!overlay) {
        return;
    }
    const current = session;
    // Closing would abort an upload the server may already have stored, and the page
    // would not reload to show it. A close by the teacher waits for the answer;
    // close(true) is the teardown after it.
    if (!skipConfirm && current.uploading) {
        return;
    }
    if (!skipConfirm) {
        const shouldCancel = await checkUnsavedChanges();
        // An upload may have started while the confirmation was being prepared.
        if (shouldCancel || session !== current || current.uploading) {
            return;
        }
    }

    const wasShowingLoader = isSaving || (skipConfirm === true);

    overlay.remove();
    overlay = null;
    iframe = null;
    saveBtn = null;
    errorBox = null;
    session = null;
    clearTimeout(current.timer);
    current.controller.abort();
    isSaving = false;
    hasUnsavedChanges = false;

    document.body.style.overflow = '';
    window.removeEventListener('message', handleBridgeMessage);
    document.removeEventListener('keydown', handleKeydown);

    if (wasShowingLoader && loadingModal) {
        const previous = loadingModal;
        loadingModal = null;
        previous.removeAttribute('id');
        setTimeout(() => previous.remove(), 1500);
    } else {
        removeLoadingModal();
    }
};

/**
 * Open the embedded editor overlay for the given activity.
 *
 * @param {number|string} cmid The course module id.
 * @param {string} editorUrl The URL of the embedded editor.
 * @param {string} activityName The activity name shown in the header.
 * @param {string} packageUrl The URL of the current package file.
 * @param {string} saveUrl The endpoint used to save exported packages.
 * @param {string} sesskey The Moodle session key.
 * @returns {Promise<void>}
 */
export const open = async(cmid, editorUrl, activityName, packageUrl, saveUrl, sesskey) => {
    Log.debug('[editor_modal] Opening editor for cmid:', cmid);

    if (overlay) {
        return;
    }

    editorOrigin = getOrigin(editorUrl);
    session = {
        controller: new AbortController(),
        cmid,
        editorUrl,
        packageUrl: packageUrl || '',
        saveUrl,
        sesskey,
    };

    const current = session;
    overlay = document.createElement('div');
    overlay.id = 'exeweb-editor-overlay';
    overlay.className = 'exeweb-editor-overlay';

    const header = document.createElement('div');
    header.className = 'exeweb-editor-header';

    const title = document.createElement('span');
    title.className = 'exeweb-editor-title';
    title.textContent = activityName || '';
    header.appendChild(title);

    errorBox = document.createElement('div');
    errorBox.className = 'alert alert-danger mb-0 mx-2 py-1 px-2';
    errorBox.setAttribute('role', 'alert');
    errorBox.hidden = true;
    header.appendChild(errorBox);

    const buttonGroup = document.createElement('div');
    buttonGroup.className = 'exeweb-editor-buttons';

    saveBtn = document.createElement('button');
    saveBtn.className = 'btn btn-primary mr-2';
    saveBtn.id = 'exeweb-editor-save';
    saveBtn.disabled = true;
    await setSaveLabel('savetomoodle', 'Save to Moodle');
    if (session !== current) {
        return;
    }
    saveBtn.addEventListener('click', requestExport);

    const closeBtn = document.createElement('button');
    closeBtn.className = 'btn btn-secondary';
    closeBtn.id = 'exeweb-editor-close';
    try {
        closeBtn.textContent = await getString('closebuttontitle', 'core');
    } catch {
        closeBtn.textContent = 'Close';
    }
    if (session !== current) {
        return;
    }
    closeBtn.addEventListener('click', () => close(false));

    buttonGroup.appendChild(saveBtn);
    buttonGroup.appendChild(closeBtn);
    header.appendChild(buttonGroup);
    overlay.appendChild(header);

    iframe = document.createElement('iframe');
    iframe.className = 'exeweb-editor-iframe';
    iframe.src = editorUrl;
    iframe.setAttribute('allow', 'fullscreen');
    iframe.setAttribute('frameborder', '0');
    overlay.appendChild(iframe);

    document.body.appendChild(overlay);
    document.body.style.overflow = 'hidden';

    window.addEventListener('message', handleBridgeMessage);
    document.addEventListener('keydown', handleKeydown);
};

/**
 * Initialise the delegated click handler that opens the editor.
 *
 * @returns {void}
 */
export const init = () => {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-action="mod_exelearning/editor-open"]');
        if (!button) {
            return;
        }

        event.preventDefault();
        open(
            button.dataset.cmid,
            button.dataset.editorurl,
            button.dataset.activityname,
            button.dataset.packageurl,
            button.dataset.saveurl,
            button.dataset.sesskey
        );
    });
};
