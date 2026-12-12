// Exercise the real message listener with a local, inert iframe.
import {afterEach, beforeEach, expect, it, vi} from 'vitest';
import {open, close} from '../../amd/src/editor_modal.js';
import {strings} from './moodle_core.js';


let source;
let save;
const message = data => window.dispatchEvent(new MessageEvent('message', {source, origin: 'null', data}));
const flush = () => vi.advanceTimersByTimeAsync(0);
const notice = () => document.querySelector('#exeweb-editor-overlay [role="alert"]');
const exported = requestId => ({type: 'EXPORT_FILE', requestId, bytes: new Uint8Array([1])});
/** The failure notice the teacher reads, with what went wrong. */
const failed = detail => `The package could not be saved: ${detail}`;
/** Holds translations back until the returned function is called. */
const holdStrings = () => {
    let release;
    strings.pending = new Promise(resolve => {
        release = resolve;
    });
    return () => {
        strings.pending = null;
        release();
    };
};

async function start() {
    await open(42, 'about:blank', 'Lesson', '/old', '/save', 'token');
    source = {postMessage: vi.fn()};
    Object.defineProperty(document.querySelector('.exeweb-editor-iframe'), 'contentWindow', {value: source});
    save = document.querySelector('#exeweb-editor-save');
    message({type: 'DOCUMENT_LOADED'});
    save.click();
    await flush();
    return source.postMessage.mock.calls[0][0].requestId;
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', vi.fn(() => new Promise(() => {})));
});

afterEach(async () => {
    strings.pending = null;
    await close(true);
    await vi.advanceTimersByTimeAsync(1500);
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

it('consumes an export once and aborts its upload on close', async () => {
    const requestId = await start();
    const reply = {type: 'EXPORT_FILE', requestId, bytes: new Uint8Array([1])};
    message(reply);
    message(reply);
    expect(fetch).toHaveBeenCalledTimes(1);
    const signal = fetch.mock.calls[0][1].signal;
    await close(true);
    expect(signal.aborted).toBe(true);
});

it('unlocks a timed-out save and ignores late replies after retry', async () => {
    const requestId = await start();
    await vi.advanceTimersByTimeAsync(120000);
    expect(save.disabled).toBe(false);
    save.click();
    await flush();
    message({type: 'EXPORT_FILE', requestId, bytes: new Uint8Array([1])});
    expect(fetch).not.toHaveBeenCalled();
    expect(source.postMessage).toHaveBeenCalledTimes(2);
});

it('uploads an export that arrives after its timeout', async () => {
    const requestId = await start();
    await vi.advanceTimersByTimeAsync(120000);
    expect(save.disabled).toBe(false);
    message({type: 'EXPORT_FILE', requestId, bytes: new Uint8Array([1])});
    await flush();
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(save.disabled).toBe(true);
});

it('does not let the teacher close the editor while the package uploads', async () => {
    const requestId = await start();
    message({type: 'EXPORT_FILE', requestId, bytes: new Uint8Array([1])});
    await flush();
    const signal = fetch.mock.calls[0][1].signal;
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));
    document.querySelector('#exeweb-editor-close').click();
    await flush();
    expect(signal.aborted).toBe(false);
    expect(document.querySelector('#exeweb-editor-overlay')).not.toBeNull();
});

// fetch() resolves with the headers: what the server stored is only known from the body.
it('keeps the editor open until the answer of the upload is read', async () => {
    fetch.mockImplementation(() => Promise.resolve({ok: true, status: 200, json: () => new Promise(() => {})}));
    const requestId = await start();
    message({type: 'EXPORT_FILE', requestId, bytes: new Uint8Array([1])});
    await flush();
    const signal = fetch.mock.calls[0][1].signal;
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));
    await flush();
    expect(signal.aborted).toBe(false);
    expect(document.querySelector('#exeweb-editor-overlay')).not.toBeNull();
});

// The label of a new save may still be translating when the earlier export arrives.
it('does not take an earlier export once the teacher saves again', async () => {
    const requestId = await start();
    await vi.advanceTimersByTimeAsync(120000);
    save.click();
    message({type: 'EXPORT_FILE', requestId, bytes: new Uint8Array([1])});
    await flush();
    expect(fetch).not.toHaveBeenCalled();
});

// The timeout notice may still be translating when the late export starts its upload.
it('keeps the save locked while a late export uploads', async () => {
    const requestId = await start();
    vi.advanceTimersByTime(120000);
    message({type: 'EXPORT_FILE', requestId, bytes: new Uint8Array([1])});
    await flush();
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(save.disabled).toBe(true);
});

// The notice of a timeout is still being translated when the late export arrives.
it('does not show a timeout notice over the late export that uploads', async () => {
    const requestId = await start();
    const release = holdStrings();
    vi.advanceTimersByTime(120000);
    message(exported(requestId));
    release();
    await flush();
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(notice().hidden).toBe(true);
    expect(save.disabled).toBe(true);
});

// The save is locked again for a late export, which awaits translations and the loader.
it('keeps a late export when the teacher closes while the save locks again', async () => {
    const requestId = await start();
    await vi.advanceTimersByTimeAsync(120000);
    const release = holdStrings();
    message(exported(requestId));
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));
    release();
    await flush();
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(document.querySelector('#exeweb-editor-overlay')).not.toBeNull();
});

it('keeps an upload that starts while the close confirmation is prepared', async () => {
    vi.stubGlobal('confirm', vi.fn(() => true));
    const requestId = await start();
    message({type: 'DOCUMENT_CHANGED'});
    const release = holdStrings();
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));
    message(exported(requestId));
    release();
    await flush();
    expect(fetch.mock.calls[0][1].signal.aborted).toBe(false);
    expect(document.querySelector('#exeweb-editor-overlay')).not.toBeNull();
});

it.each([
    ['an HTTP error', () => Promise.resolve({ok: false, status: 500, json: () => Promise.resolve({error: 'Boom'})})],
    ['a page that is not JSON', () => Promise.resolve({ok: false, status: 413, json: () => Promise.reject(new SyntaxError())})],
    ['a stored package the answer does not confirm', () => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({})})],
    ['a network failure', () => Promise.reject(new TypeError('Failed to fetch'))],
])('reports %s and lets the teacher save again', async (label, reply) => {
    fetch.mockImplementation(reply);
    const requestId = await start();
    message(exported(requestId));
    await flush();
    expect(notice().hidden).toBe(false);
    expect(save.disabled).toBe(false);
    expect(document.querySelector('#exeweb-editor-overlay')).not.toBeNull();
});

it('closes the editor and reloads the page once a save is stored', async () => {
    const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {});
    fetch.mockImplementation(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({success: true, revision: 3})}));
    const requestId = await start();
    message(exported(requestId));
    message(exported(requestId));
    await flush();
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(reload).toHaveBeenCalledTimes(1);
    expect(document.querySelector('#exeweb-editor-overlay')).toBeNull();
    // The loader stays while the page reloads, and goes if the page is still there.
    expect(document.querySelector('.exeweb-loading-modal.is-visible')).not.toBeNull();
    await vi.advanceTimersByTimeAsync(1500);
    expect(document.querySelector('.exeweb-loading-modal')).toBeNull();
});

it('takes an export error only for the request it answers, and once', async () => {
    const requestId = await start();
    message({type: 'REQUEST_EXPORT_ERROR', requestId: 'another', error: 'Nope'});
    await flush();
    expect(save.disabled).toBe(true);
    message({type: 'REQUEST_EXPORT_ERROR', requestId, error: 'Nope'});
    await flush();
    expect(save.disabled).toBe(false);
    expect(notice().hidden).toBe(false);
    save.click();
    await flush();
    message({type: 'REQUEST_EXPORT_ERROR', requestId, error: 'Nope'});
    await flush();
    expect(save.disabled).toBe(true);
    expect(notice().hidden).toBe(true);
});

it('keeps what a closed editor still had pending out of the next one', async () => {
    await start();
    const release = holdStrings();
    vi.advanceTimersByTime(120000);
    await close(true);
    release();
    await start();
    await flush();
    expect(notice().hidden).toBe(true);
    expect(save.disabled).toBe(true);
});

it('keeps the new loader when the previous session finishes closing', async () => {
    await start();
    await close(true);
    await start();
    await vi.advanceTimersByTimeAsync(1500);
    expect(document.querySelector('#exeweb-loading-modal.is-visible')).not.toBeNull();
});

it('stops the export timer during a slow upload', async () => {
    const requestId = await start();
    message({type: 'EXPORT_FILE', requestId, bytes: new Uint8Array([1])});
    await vi.advanceTimersByTimeAsync(120001);
    expect(save.disabled).toBe(true);
    expect(document.querySelector('[role="alert"]').hidden).toBe(true);
});

it('reports an editor export error without starting an upload', async () => {
    const requestId = await start();
    message({type: 'REQUEST_EXPORT_ERROR', requestId, error: 'Export rejected'});
    await flush();
    expect(fetch).not.toHaveBeenCalled();
    expect(save.disabled).toBe(false);
    expect(document.querySelector('[role="alert"]').hidden).toBe(false);
    expect(document.querySelector('[role="alert"]').textContent).toBe(failed('Export rejected'));
});

// Behaviour the mutation run found untested (StrykerJS, amd/src/editor_modal.js save cycle).

it('ignores messages from another window or another origin', async () => {
    await open(42, 'https://editor.example/index.html', 'Lesson', '/old', '/save', 'token');
    const frame = {postMessage: vi.fn()};
    Object.defineProperty(document.querySelector('.exeweb-editor-iframe'), 'contentWindow', {value: frame});
    save = document.querySelector('#exeweb-editor-save');
    const send = (from) => window.dispatchEvent(new MessageEvent('message', {data: {type: 'DOCUMENT_LOADED'}, ...from}));
    send({source: {postMessage: vi.fn()}, origin: 'https://editor.example'});
    send({source: frame, origin: 'https://other.example'});
    expect(save.disabled).toBe(true);
    send({source: frame, origin: 'https://editor.example'});
    expect(save.disabled).toBe(false);
});

it('asks the editor to hide its own file menu, save button and user menu when it is ready', async () => {
    await open(42, 'about:blank', 'Lesson', '/old', '/save', 'token');
    source = {postMessage: vi.fn()};
    Object.defineProperty(document.querySelector('.exeweb-editor-iframe'), 'contentWindow', {value: source});
    message({type: 'EXELEARNING_READY'});
    expect(source.postMessage.mock.calls[0][0]).toMatchObject({
        type: 'CONFIGURE',
        data: {hideUI: {fileMenu: true, saveButton: true, userMenu: true}},
    });
});

it('asks the editor for one elpx export however often save is pressed', async () => {
    await start();
    save.click();
    message({source: 'exeweb-editor', type: 'request-save'});
    await flush();
    expect(source.postMessage).toHaveBeenCalledTimes(1);
    expect(source.postMessage.mock.calls[0][0]).toMatchObject({
        type: 'REQUEST_EXPORT',
        data: {format: 'elpx', filename: 'package.elpx'},
    });
});

it('saves on the save shortcut of the editor', async () => {
    await open(42, 'about:blank', 'Lesson', '/old', '/save', 'token');
    source = {postMessage: vi.fn()};
    Object.defineProperty(document.querySelector('.exeweb-editor-iframe'), 'contentWindow', {value: source});
    message({source: 'exeweb-editor', type: 'request-save'});
    await flush();
    expect(source.postMessage.mock.calls[0][0].type).toBe('REQUEST_EXPORT');
});

it('keeps the save locked when the document loads during a save', async () => {
    await start();
    message({type: 'DOCUMENT_LOADED'});
    expect(save.disabled).toBe(true);
});

it.each([
    [{}, 'package.elpx', 'application/zip'],
    [{filename: 'unit.elpx', mimeType: 'application/x-elpx'}, 'unit.elpx', 'application/x-elpx'],
])('posts the package with the activity and the session key to save.php (%o)', async (extra, name, type) => {
    // happy-dom drops the file name a browser takes from the third argument.
    const append = vi.spyOn(FormData.prototype, 'append');
    const requestId = await start();
    message({...exported(requestId), bytes: new Uint8Array([1, 2]), ...extra});
    const [url, request] = fetch.mock.calls[0];
    expect(url).toBe('/save');
    expect(request).toMatchObject({method: 'POST', credentials: 'include'});
    expect(append).toHaveBeenCalledWith('package', expect.any(Blob), name);
    const file = request.body.get('package');
    expect([file.type, file.size]).toEqual([type, 2]);
    expect(request.body.get('format')).toBe('elpx');
    expect(request.body.get('cmid')).toBe('42');
    expect(request.body.get('sesskey')).toBe('token');
});

it.each([
    [{status: 500, ok: false, json: () => Promise.resolve({error: 'Boom'})}, 'Boom'],
    [{status: 413, ok: false, json: () => Promise.reject(new SyntaxError())}, 'HTTP 413'],
    // A login page, say, answered with 200.
    [{status: 200, ok: true, json: () => Promise.reject(new SyntaxError())}, 'HTTP 200'],
])('tells the teacher what the server answered', async (response, text) => {
    fetch.mockImplementation(() => Promise.resolve(response));
    const requestId = await start();
    message(exported(requestId));
    await flush();
    expect(notice().textContent).toBe(failed(text));
});

it('reports an export without its bytes, without uploading', async () => {
    const requestId = await start();
    message({type: 'EXPORT_FILE', requestId});
    await flush();
    expect(fetch).not.toHaveBeenCalled();
    expect(notice().textContent).toBe(failed('Missing export bytes'));
    expect(save.disabled).toBe(false);
});

it('reports an export error that names no detail', async () => {
    const requestId = await start();
    message({type: 'REQUEST_EXPORT_ERROR', requestId});
    await flush();
    expect(notice().textContent).toBe(failed('Error'));
    expect(save.disabled).toBe(false);
});

it('closes on Escape, asking first when there are unsaved changes', async () => {
    const confirm = vi.fn(() => false);
    vi.stubGlobal('confirm', confirm);
    await start();
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Enter'}));
    message({type: 'DOCUMENT_CHANGED'});
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));
    await flush();
    expect(confirm).toHaveBeenCalledTimes(1);
    expect(document.querySelector('#exeweb-editor-overlay')).not.toBeNull();
    confirm.mockReturnValue(true);
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));
    await flush();
    expect(document.querySelector('#exeweb-editor-overlay')).toBeNull();
    expect(document.body.style.overflow).toBe('');
});

it('does not ask to discard changes while the package uploads', async () => {
    const confirm = vi.fn(() => true);
    vi.stubGlobal('confirm', confirm);
    const requestId = await start();
    message({type: 'DOCUMENT_CHANGED'});
    message(exported(requestId));
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));
    await flush();
    expect(confirm).not.toHaveBeenCalled();
});

it('does not carry unsaved changes into the next editor', async () => {
    const confirm = vi.fn(() => false);
    vi.stubGlobal('confirm', confirm);
    await start();
    message({type: 'DOCUMENT_CHANGED'});
    await close(true);
    await open(42, 'about:blank', 'Lesson', '/old', '/save', 'token');
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}));
    await flush();
    expect(confirm).not.toHaveBeenCalled();
    expect(document.querySelector('#exeweb-editor-overlay')).toBeNull();
});

it('stops the export timer of an editor that is closed', async () => {
    await start();
    await close(true);
    await vi.advanceTimersByTimeAsync(60000);
    await start();
    await vi.advanceTimersByTimeAsync(60000);
    expect(save.disabled).toBe(true);
});

it('asks nothing of an editor that was closed while its save was locking', async () => {
    await open(42, 'about:blank', 'Lesson', '/old', '/save', 'token');
    source = {postMessage: vi.fn()};
    Object.defineProperty(document.querySelector('.exeweb-editor-iframe'), 'contentWindow', {value: source});
    message({type: 'DOCUMENT_LOADED'});
    const release = holdStrings();
    document.querySelector('#exeweb-editor-save').click();
    await close(true);
    release();
    await flush();
    expect(source.postMessage).not.toHaveBeenCalled();
    // Nor does it leave a timer behind for the next editor.
    await vi.advanceTimersByTimeAsync(60000);
    await start();
    await vi.advanceTimersByTimeAsync(60000);
    expect(save.disabled).toBe(true);
});

// The notice of the closed editor resolves after the next one opened and started a save.
it('keeps what a closed editor resolves later out of the next one', async () => {
    await start();
    let release;
    strings.pending = new Promise(resolve => {
        release = resolve;
    });
    vi.advanceTimersByTime(120000);
    strings.pending = null;
    await close(true);
    await start();
    release();
    await flush();
    expect(notice().hidden).toBe(true);
    expect(save.disabled).toBe(true);
});

it('removes the loader of a closed editor once it has faded', async () => {
    await start();
    await close(true);
    await vi.advanceTimersByTimeAsync(1500);
    expect(document.querySelector('.exeweb-loading-modal')).toBeNull();
});

it('starts a save only on the save shortcut, not on other editor messages', async () => {
    await open(42, 'about:blank', 'Lesson', '/old', '/save', 'token');
    source = {postMessage: vi.fn()};
    Object.defineProperty(document.querySelector('.exeweb-editor-iframe'), 'contentWindow', {value: source});
    message({source: 'exeweb-editor', type: 'request-close'});
    message({type: 'request-save'});
    message({type: 'SOMETHING_ELSE'});
    await flush();
    expect(source.postMessage).not.toHaveBeenCalled();
});

it('tells the teacher the export timed out', async () => {
    await start();
    await vi.advanceTimersByTimeAsync(120000);
    expect(notice().textContent).toBe(failed('Export timed out'));
});
