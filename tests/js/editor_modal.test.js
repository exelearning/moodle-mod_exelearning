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
    expect(document.querySelector('[role="alert"]').textContent).toBe('Export rejected');
});
