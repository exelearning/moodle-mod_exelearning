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
 * Vitest unit tests for the Moodle-page relay of the content domain (js/content_relay.js).
 *
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import '../../js/content_relay.js';
import '../../js/scorm_tracker.js';

const { init, SCORING, IDENTITY } = window.exeContentRelay;
const CONTENT = 'https://m0123456789abcdef0123456789abcdef01234567.content.example';
const CONFIG = {
    iframeid: 'exelearningobject',
    noticeid: 'notice',
    contentorigin: CONTENT,
    cmid: 42,
    trackurl: 'https://moodle.example/mod/exelearning/track.php?id=42&mode=grading',
    session: 'tok',
    sesskey: 'KEY',
};
const CMI = { 'cmi.core.score.raw': '80' };

/** Starts a relay on a page with the activity iframe and the hidden error notice. */
function start({ ok = true, body = '{"ok":true}', beaconed = true, config = {} } = {}) {
    const player = { postMessage: vi.fn() };
    const frame = { hidden: false, contentWindow: player };
    const notice = { hidden: true };
    const listeners = {};
    const win = {
        document: {
            getElementById: (id) => ({ exelearningobject: frame, notice })[id] || null,
            addEventListener: (type, fn) => { listeners['document.' + type] = fn; },
        },
        addEventListener: (type, fn) => { listeners[type] = fn; },
        setTimeout: (fn, ms) => setTimeout(fn, ms),
        clearTimeout: (id) => clearTimeout(id),
        AbortController,
    };
    const outcome = { ok, body };
    // What track.php answers to a recorded commit, unless the test says otherwise.
    const text = vi.fn(() => Promise.resolve(outcome.body));
    const fetch = vi.fn(() => Promise.resolve({ ok: outcome.ok, text }));
    const sendBeacon = vi.fn(() => beaconed);
    // Synchronous requests, as {async, body}.
    const sent = [];
    const xhr = () => ({
        open: (method, url, async) => { sent.push({ async }); },
        setRequestHeader: () => {},
        send: (data) => { sent[sent.length - 1].body = data; },
    });
    init({ ...CONFIG, ...config }, { window: win, fetch, sendBeacon, xhr });
    const message = (data, from = {}) => listeners.message({
        data,
        source: 'source' in from ? from.source : player,
        origin: 'origin' in from ? from.origin : CONTENT,
    });
    return { frame, notice, listeners, fetch, text, sendBeacon, sent, message, outcome, player };
}

/** The bodies of the requests made so far, decoded. */
const bodies = (page) => page.fetch.mock.calls.map(([, request]) => JSON.parse(request.body));

const track = (extra = {}) => ({ type: 'mod_exelearning', action: 'track', cmi: CMI, ...extra });

describe('content relay', () => {
    beforeEach(() => { vi.useFakeTimers(); });
    afterEach(() => { vi.useRealTimers(); });

    it('saves what the player posts, with this page\'s identity and session key', () => {
        const page = start();
        page.message(track({ itemscores: { 'ide-q': { scorepct: 80 } }, answered: ['ide-q'], id: 999, sesskey: 'FORGED' }));
        expect(page.fetch).not.toHaveBeenCalled();
        vi.advanceTimersByTime(500);
        expect(page.fetch).toHaveBeenCalledTimes(1);
        const [url, request] = page.fetch.mock.calls[0];
        expect(url).toBe(CONFIG.trackurl);
        expect(request).toMatchObject({ method: 'POST', credentials: 'same-origin' });
        // An ordinary save is not kept alive: the browser refuses a kept-alive body
        // over 64 KiB, and what a cancelled save carried goes with the beacon anyway.
        expect(request.keepalive).toBeUndefined();
        expect(JSON.parse(request.body)).toEqual({
            id: 42,
            session: 'tok',
            cmi: CMI,
            itemscores: { 'ide-q': { scorepct: 80 } },
            answered: ['ide-q'],
            sesskey: 'KEY',
        });
    });

    // The content origin is not trusted: the package's scripts can post what the
    // player posts. They hand over what the learner did; who and what it is for is
    // this page's (the activity, the viewer session, the session key, the package).
    it('sends the scoring fields of the contract and this page\'s identity, nothing else', () => {
        const page = start({ config: { package: 'PKG' } });
        page.message(track({
            flush: true,
            answeredat: { 'ide-q': 5 },
            location: 'html/p2.html',
            session: 'FORGED',
            package: 'OTHER',
            mode: 'preview',
            sesskey: 'FORGED',
            id: 7,
            ...JSON.parse('{"__proto__": {"polluted": true}}'),
        }));
        expect(JSON.parse(page.fetch.mock.calls[0][1].body)).toEqual({
            id: 42,
            session: 'tok',
            cmi: CMI,
            itemscores: {},
            answeredat: { 'ide-q': 5 },
            package: 'PKG',
            sesskey: 'KEY',
        });
        expect({}.polluted).toBeUndefined();
    });

    it.each([
        ['CMI data as a list', { cmi: ['x'] }, null],
        ['CMI data as a string', { cmi: 'x' }, null],
        ['scores as a string', { itemscores: 'x' }, { itemscores: {} }],
        ['scores as a list', { itemscores: [1] }, { itemscores: {} }],
        ['answers as an object', { answered: { 0: 'ide-q' } }, { itemscores: {} }],
        ['answer times as a list', { answeredat: [5] }, { itemscores: {} }],
        ['answer times as null', { answeredat: null }, { itemscores: {} }],
    ])('does not send %s', async (label, fields, expected) => {
        const page = start();
        page.message(track({ flush: true, ...fields }));
        await vi.advanceTimersByTimeAsync(0);
        if (expected === null) {
            expect(page.fetch).not.toHaveBeenCalled();
        } else {
            expect(bodies(page)[0]).toEqual({ id: 42, session: 'tok', cmi: CMI, sesskey: 'KEY', ...expected });
        }
    });

    // A field the tracker adds to its commit must be added to the contract, or the
    // relay would drop it without a word.
    it('knows every field the tracker sends', () => {
        document.body.innerHTML = '<div class="idevice_node" id="ide-q"><button id="b">B</button></div>';
        const frame = { contentDocument: document, addEventListener() {} };
        const byId = document.getElementById.bind(document);
        vi.spyOn(document, 'getElementById').mockImplementation((id) => (id === 'exelearningobject' ? frame : byId(id)));
        // Sent without a transport, as track.php receives it.
        let payload = null;
        const xhr = { status: 200, open() {}, setRequestHeader() {}, send(body) { payload = JSON.parse(body); } };
        const tracker = window.exeScormTracker.createScormApi({
            cmid: 1, trackurl: '/t', session: 's', sesskey: 'k', bindUnload: false, xhrFactory: () => xhr,
        });
        tracker.noteInteraction(document.getElementById('b'));
        tracker.api.LMSSetValue('cmi.suspend_data', '1. "Quiz"; score: 80%; weighted: 100%');
        tracker.api.LMSSetValue('cmi.core.score.raw', '80');
        tracker.api.LMSCommit('');
        vi.restoreAllMocks();
        expect(payload).not.toBeNull();
        const known = Object.keys(SCORING).concat(IDENTITY);
        expect(Object.keys(payload).filter((key) => !known.includes(key))).toEqual([]);
    });

    // After the last answer on a page nothing else writes: a failed save would wait
    // for the page to be left.
    it('sends a failed save again by itself, a few times', async () => {
        const page = start({ ok: false });
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        expect(page.fetch).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(5000);
        expect(page.fetch).toHaveBeenCalledTimes(2);
        await vi.advanceTimersByTimeAsync(10000);
        expect(page.fetch).toHaveBeenCalledTimes(4);
        await vi.advanceTimersByTimeAsync(60000);
        expect(page.fetch).toHaveBeenCalledTimes(4);
        // Still pending, for the beacon.
        page.listeners.pagehide();
        expect(page.sendBeacon).toHaveBeenCalledTimes(1);
    });

    it('gives a new commit its own tries once the earlier ones ran out', async () => {
        const page = start({ ok: false });
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(20000);
        expect(page.fetch).toHaveBeenCalledTimes(4);
        page.message(track({ flush: true, cmi: { 'cmi.core.score.raw': '90' } }));
        await vi.advanceTimersByTimeAsync(0);
        expect(page.fetch).toHaveBeenCalledTimes(5);
        await vi.advanceTimersByTimeAsync(5000);
        expect(page.fetch).toHaveBeenCalledTimes(6);
    });

    // The package may commit again once the tries ran out, as when the learner presses
    // a save button: that commit is sent, whatever the earlier ones were. Each explicit
    // commit sends the data once more, so the requests stay as many as its commits.
    it('sends the same data again when the package commits it once the tries ran out', async () => {
        const page = start({ ok: false });
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(20000);
        expect(page.fetch).toHaveBeenCalledTimes(4);
        page.message(track());
        await vi.advanceTimersByTimeAsync(1000);
        expect(page.fetch).toHaveBeenCalledTimes(4);
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(60000);
        expect(page.fetch).toHaveBeenCalledTimes(5);
        page.outcome.ok = true;
        page.message(track({ flush: true }));
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        expect(page.fetch).toHaveBeenCalledTimes(6);
        // Recorded at last: nothing is left for the beacon.
        page.listeners.pagehide();
        expect(page.sendBeacon).not.toHaveBeenCalled();
    });

    // Reading the answer can fail after the status arrived (the connection drops). The
    // request is over: its time limit must not cancel it later, and its failure must not
    // touch a newer commit, which goes as soon as it is over.
    it('ends a save whose answer could not be read, without touching a newer commit', async () => {
        const page = start({ config: { requesttimeout: 10000 } });
        let fail;
        page.text.mockImplementationOnce(() => new Promise((resolve, reject) => { fail = reject; }));
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        const signal = page.fetch.mock.calls[0][1].signal;
        page.message(track({ flush: true, cmi: { 'cmi.core.score.raw': '90' } }));
        fail(new TypeError('network error'));
        await vi.advanceTimersByTimeAsync(10000);
        expect(signal.aborted).toBe(false);
        expect(bodies(page).map((b) => b.cmi['cmi.core.score.raw'])).toEqual(['80', '90']);
        await vi.advanceTimersByTimeAsync(60000);
        expect(page.fetch).toHaveBeenCalledTimes(2);
    });

    // Answered in another order, an older commit would put its scores back.
    it('sends one save at a time, and then the newest one', async () => {
        const page = start();
        let answer;
        page.fetch.mockImplementationOnce(() => new Promise((resolve) => { answer = resolve; }));
        page.message(track({ flush: true }));
        page.message(track({ flush: true, cmi: { 'cmi.core.score.raw': '85' } }));
        page.message(track({ flush: true, cmi: { 'cmi.core.score.raw': '90' } }));
        await vi.advanceTimersByTimeAsync(0);
        expect(page.fetch).toHaveBeenCalledTimes(1);
        answer({ ok: true, text: page.text });
        await vi.advanceTimersByTimeAsync(0);
        expect(page.fetch).toHaveBeenCalledTimes(2);
        expect(JSON.parse(page.fetch.mock.calls[1][1].body).cmi['cmi.core.score.raw']).toBe('90');
        await vi.advanceTimersByTimeAsync(10000);
        expect(page.fetch).toHaveBeenCalledTimes(2);
    });

    it('sends a newer commit once the earlier save has been read to its end', async () => {
        const page = start();
        let body;
        page.text.mockImplementationOnce(() => new Promise((resolve) => { body = resolve; }));
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        page.message(track({ flush: true, cmi: { 'cmi.core.score.raw': '90' } }));
        await vi.advanceTimersByTimeAsync(0);
        expect(page.fetch).toHaveBeenCalledTimes(1);
        body('{"ok":true}');
        await vi.advanceTimersByTimeAsync(0);
        expect(bodies(page).map((b) => b.cmi['cmi.core.score.raw'])).toEqual(['80', '90']);
    });

    it('does not send an older commit again when it fails after a newer one arrived', async () => {
        const page = start();
        let answer;
        page.fetch.mockImplementationOnce(() => new Promise((resolve) => { answer = resolve; }));
        page.message(track({ flush: true }));
        page.message(track({ flush: true, cmi: { 'cmi.core.score.raw': '90' } }));
        answer({ ok: false, text: page.text });
        await vi.advanceTimersByTimeAsync(30000);
        expect(bodies(page).map((b) => b.cmi['cmi.core.score.raw'])).toEqual(['80', '90']);
    });

    it('sends the same data once, however often the package writes it', async () => {
        const page = start();
        for (let i = 0; i < 5; i++) {
            page.message(track());
            await vi.advanceTimersByTimeAsync(200);
        }
        // Written every 200 ms, the same data does not hold the save back.
        await vi.advanceTimersByTimeAsync(500);
        page.message(track());
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(1000);
        expect(page.fetch).toHaveBeenCalledTimes(1);
    });

    // A request may never answer (a proxy holding it, a network gone quiet). It is
    // cancelled after a while and taken as failed, so later saves are not held back.
    it('gives up on a save that never answers and sends the data again', async () => {
        const page = start({ config: { requesttimeout: 10000 } });
        page.fetch.mockImplementationOnce((url, request) => new Promise((resolve, reject) => {
            request.signal.addEventListener('abort', () => reject(new Error('aborted')));
        }));
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(9999);
        page.message(track({ flush: true, cmi: { 'cmi.core.score.raw': '90' } }));
        expect(page.fetch).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(1);
        expect(bodies(page).map((b) => b.cmi['cmi.core.score.raw'])).toEqual(['80', '90']);
    });

    // Leaving the page while an older save travels: the beacon carries the newer data,
    // and the two may reach the server in either order. Each answer carries when it
    // was given, and track.php keeps the later one (DEC-193-01), so the newer one wins
    // whichever arrives last.
    it('leaves with the newer data while an older save travels, each with its answer times', async () => {
        const page = start();
        page.fetch.mockImplementationOnce(() => new Promise(() => {}));
        page.message(track({ flush: true, itemscores: { 'ide-q': { scorepct: 40 } }, answeredat: { 'ide-q': 1000 } }));
        await vi.advanceTimersByTimeAsync(0);
        page.message(track({ itemscores: { 'ide-q': { scorepct: 90 } }, answeredat: { 'ide-q': 2000 } }));
        page.listeners.pagehide();
        const beacon = JSON.parse(await page.sendBeacon.mock.calls[0][1].text());
        expect(bodies(page)[0]).toMatchObject({ itemscores: { 'ide-q': { scorepct: 40 } }, answeredat: { 'ide-q': 1000 } });
        expect(beacon).toMatchObject({ itemscores: { 'ide-q': { scorepct: 90 } }, answeredat: { 'ide-q': 2000 } });
    });

    // A beacon the browser took is no proof that the server stored it.
    it('sends what was pending again when the page comes back from the back-forward cache', async () => {
        const page = start({ ok: false });
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        page.listeners.pagehide();
        expect(page.sendBeacon).toHaveBeenCalledTimes(1);
        page.outcome.ok = true;
        page.listeners.pageshow({ persisted: false });
        await vi.advanceTimersByTimeAsync(0);
        expect(page.fetch).toHaveBeenCalledTimes(1);
        page.listeners.pageshow({ persisted: true });
        await vi.advanceTimersByTimeAsync(0);
        expect(page.fetch).toHaveBeenCalledTimes(2);
        page.listeners.pagehide();
        expect(page.sendBeacon).toHaveBeenCalledTimes(1);
    });

    // The player starts the package only once it knows what the visit resumes.
    it('tells the player what the visit resumes, and nothing that says who it is', () => {
        const resume = { cmi: { 'cmi.suspend_data': 'S' }, itemscores: { 'ide-q': { scorepct: 80 } }, location: 'html/p2.html' };
        const page = start({ config: { ...resume, package: 'PKG', contentbase: 'https://moodle.example/pluginfile.php/' } });
        page.message({ type: 'mod_exelearning', action: 'ready' });
        expect(page.player.postMessage).toHaveBeenCalledTimes(1);
        expect(page.player.postMessage).toHaveBeenCalledWith({ type: 'mod_exelearning', action: 'init', ...resume }, CONTENT);
        const sent = JSON.stringify(page.player.postMessage.mock.calls);
        for (const secret of ['KEY', 'tok', 'PKG', 'pluginfile']) {
            expect(sent).not.toContain(secret);
        }
    });

    it('sends the page the learner moves to in its own request, one at a time', async () => {
        const page = start({ body: '{"ok":true,"noop":true,"location":"stored"}', config: { location: 'index.html' } });
        let answer;
        page.fetch.mockImplementationOnce(() => new Promise((resolve) => { answer = resolve; }));
        const locate = (path) => page.message({ type: 'mod_exelearning', action: 'location', path });
        page.message(track());
        locate('html/p2.html');
        locate('html/p3.html');
        locate('html/p4.html');
        expect(bodies(page)).toEqual([{ id: 42, sesskey: 'KEY', cmi: {}, location: 'html/p2.html' }]);
        answer({ ok: true, text: page.text });
        await vi.advanceTimersByTimeAsync(0);
        expect(bodies(page)[1]).toEqual({ id: 42, sesskey: 'KEY', cmi: {}, location: 'html/p4.html' });
        // The scores waiting to go are still there, and go as they would have.
        await vi.advanceTimersByTimeAsync(500);
        expect(bodies(page)[2]).toMatchObject({ cmi: CMI, session: 'tok' });
        expect(page.fetch).toHaveBeenCalledTimes(3);
    });

    it.each([
        ['a Moodle error', '{"error":"expired","errorcode":"sessionerroruser"}', 4],
        ['an answer that says nothing of the page', '{"ok":true,"noop":true}', 4],
        ['a page outside the package', '{"ok":true,"noop":true,"location":"invalid"}', 1],
    ])('sends a page again only while the answer may change: %s', async (label, body, requests) => {
        const page = start({ body, config: { location: 'index.html' } });
        page.message({ type: 'mod_exelearning', action: 'location', path: 'html/p2.html' });
        await vi.advanceTimersByTimeAsync(60000);
        expect(page.fetch).toHaveBeenCalledTimes(requests);
    });

    // Leaving the page cancels a location request in flight. The page may come back
    // from the back-forward cache, its timers resumed: the page is sent again then.
    it('sends the page again once the page comes back, when leaving it cancelled the request', async () => {
        const page = start({ body: '{"ok":true,"noop":true,"location":"stored"}', config: { location: 'index.html' } });
        let cancel;
        page.fetch.mockImplementationOnce(() => new Promise((resolve, reject) => { cancel = reject; }));
        page.message({ type: 'mod_exelearning', action: 'location', path: 'html/p2.html' });
        page.listeners.pagehide();
        cancel(new TypeError('Load failed'));
        page.listeners.pageshow({ persisted: true });
        await vi.advanceTimersByTimeAsync(5000);
        expect(bodies(page).map((b) => b.location)).toEqual(['html/p2.html', 'html/p2.html']);
        await vi.advanceTimersByTimeAsync(60000);
        expect(page.fetch).toHaveBeenCalledTimes(2);
    });

    // A preview, the guest and a site without resume have no page to remember.
    it.each([
        ['a viewer that resumes nothing', {}, 'html/p2.html'],
        ['a path that is not a string', { location: 'index.html' }, ['html/p2.html']],
        ['an empty path', { location: 'index.html' }, ''],
        ['a path too long', { location: 'index.html' }, 'x'.repeat(1025)],
    ])('sends no page for %s', async (label, config, path) => {
        const page = start({ config });
        page.message({ type: 'mod_exelearning', action: 'location', path });
        await vi.advanceTimersByTimeAsync(0);
        expect(page.fetch).not.toHaveBeenCalled();
    });

    // Browsers refuse a beacon over 64 KiB; Firefox and Safari still send a synchronous
    // request while the page is left.
    it('sends a body too large for a beacon synchronously on leaving the page', () => {
        const page = start();
        page.message(track({ cmi: { 'cmi.suspend_data': 'x'.repeat(70 * 1024) } }));
        page.listeners.pagehide();
        expect(page.sendBeacon).not.toHaveBeenCalled();
        expect(page.sent).toHaveLength(1);
        expect(page.sent[0].async).toBe(false);
        expect(JSON.parse(page.sent[0].body).sesskey).toBe('KEY');
    });

    it('sends synchronously what the browser refused to beacon', () => {
        const page = start({ beaconed: false });
        page.message(track());
        page.listeners.pagehide();
        expect(page.sendBeacon).toHaveBeenCalledTimes(1);
        expect(page.sent).toHaveLength(1);
        expect(page.sent[0].async).toBe(false);
    });

    it('ignores a message that does not come from the activity iframe', () => {
        const page = start();
        page.message(track(), { source: {} });
        page.message(track(), { source: null });
        vi.advanceTimersByTime(500);
        expect(page.fetch).not.toHaveBeenCalled();
    });

    it('ignores a message from the iframe when it is not on the content origin', () => {
        const page = start();
        page.message(track(), { origin: 'https://evil.example' });
        page.message(track(), { origin: 'https://moodle.example' });
        page.message(track(), { origin: 'null' });
        vi.advanceTimersByTime(500);
        expect(page.fetch).not.toHaveBeenCalled();
    });

    it('ignores messages that are not the bridge\'s, or carry no CMI data', () => {
        const page = start();
        page.message(null);
        page.message({ type: 'other', action: 'track', cmi: CMI });
        page.message({ type: 'mod_exelearning', action: 'unknown', cmi: CMI });
        page.message({ type: 'mod_exelearning', action: 'track', cmi: 'text' });
        vi.advanceTimersByTime(500);
        expect(page.fetch).not.toHaveBeenCalled();
    });

    it('sends one request for a burst of writes, with the latest data', () => {
        const page = start();
        page.message(track());
        vi.advanceTimersByTime(300);
        page.message(track({ cmi: { 'cmi.core.score.raw': '90' }, itemscores: 'bad', answered: 'bad' }));
        vi.advanceTimersByTime(499);
        expect(page.fetch).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1);
        expect(page.fetch).toHaveBeenCalledTimes(1);
        const body = JSON.parse(page.fetch.mock.calls[0][1].body);
        expect(body.cmi).toEqual({ 'cmi.core.score.raw': '90' });
        expect(body.itemscores).toEqual({});
        expect('answered' in body).toBe(false);
    });

    it('saves at once when the package commits', () => {
        const page = start();
        page.message(track());
        page.message(track({ flush: true }));
        expect(page.fetch).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(500);
        expect(page.fetch).toHaveBeenCalledTimes(1);
    });

    it('sends nothing on leaving the page once the server has confirmed', async () => {
        const page = start();
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        page.listeners.pagehide();
        expect(page.sendBeacon).not.toHaveBeenCalled();
    });

    it('sends unsaved data with a beacon on leaving the page', async () => {
        const page = start();
        page.message(track());
        page.listeners.pagehide();
        expect(page.fetch).not.toHaveBeenCalled();
        expect(page.sendBeacon).toHaveBeenCalledTimes(1);
        expect(page.sendBeacon.mock.calls[0][0]).toBe(CONFIG.trackurl);
        expect(JSON.parse(await page.sendBeacon.mock.calls[0][1].text()).cmi).toEqual(CMI);
        // The timer was cancelled: the same data is not sent twice.
        vi.advanceTimersByTime(500);
        expect(page.fetch).not.toHaveBeenCalled();
    });

    it('keeps data the server refused and sends it again', async () => {
        const page = start({ ok: false });
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        page.listeners.pagehide();
        expect(page.sendBeacon).toHaveBeenCalledTimes(1);
    });

    // track.php is a Moodle AJAX script: an expired session or a rejected session key
    // is answered with HTTP 200 and the error in the body.
    it.each([
        ['a Moodle error', '{"error":"Invalid sesskey","errorcode":"invalidsesskey"}'],
        ['a refusal of the endpoint', '{"ok":false,"error":"maxattemptsreached"}'],
        ['a page that is not the endpoint answer', '<!DOCTYPE html><html><body>Log in</body></html>'],
    ])('keeps data that was answered with %s and status 200', async (label, body) => {
        const page = start({ body });
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        page.listeners.pagehide();
        expect(page.sendBeacon).toHaveBeenCalledTimes(1);
    });

    it('takes data as saved when the endpoint recorded it without publishing the grade', async () => {
        const page = start({ body: '{"ok":false,"attempt":1,"rawscore":80}' });
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        page.listeners.pagehide();
        expect(page.sendBeacon).not.toHaveBeenCalled();
    });

    it('sends nothing more when the same data arrives again while it is being saved', async () => {
        const page = start();
        page.message(track());
        vi.advanceTimersByTime(500);                    // the save leaves
        page.message(track());                          // the same data, written again
        await vi.advanceTimersByTimeAsync(0);           // the save is confirmed
        await vi.advanceTimersByTimeAsync(500);         // the second timer fires
        expect(page.fetch).toHaveBeenCalledTimes(1);
    });

    // Without a content domain every request for a package page carries the session
    // cookie and renews the session. A content host never sees that cookie.
    it('keeps the Moodle session alive while the package is in use, once a minute at most', async () => {
        const page = start();
        page.message({ type: 'mod_exelearning', action: 'active' });
        expect(page.fetch).toHaveBeenCalledTimes(1);
        const [url, request] = page.fetch.mock.calls[0];
        expect(url).toBe(CONFIG.trackurl);
        // A commit without a score: track.php acknowledges it and records nothing.
        expect(JSON.parse(request.body)).toEqual({ id: 42, session: 'tok', cmi: {}, sesskey: 'KEY' });
        // The answer is read to its end: a request nobody reads stays open in the browser.
        await vi.advanceTimersByTimeAsync(0);
        expect(page.text).toHaveBeenCalledTimes(1);
        page.message({ type: 'mod_exelearning', action: 'active' });
        expect(page.fetch).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(60000);
        page.message({ type: 'mod_exelearning', action: 'active' });
        expect(page.fetch).toHaveBeenCalledTimes(2);
        // Nothing to send when the page is left: it was not data.
        page.listeners.pagehide();
        expect(page.sendBeacon).not.toHaveBeenCalled();
    });

    it('keeps data whose request failed', async () => {
        const page = start();
        page.fetch.mockImplementation(() => Promise.reject(new Error('offline')));
        page.message(track({ flush: true }));
        await vi.advanceTimersByTimeAsync(0);
        page.listeners.pagehide();
        expect(page.sendBeacon).toHaveBeenCalledTimes(1);
    });

    it('shows the error instead of the iframe when the player never reports', () => {
        const page = start();
        vi.advanceTimersByTime(14999);
        expect(page.notice.hidden).toBe(true);
        vi.advanceTimersByTime(1);
        expect(page.notice.hidden).toBe(false);
        expect(page.frame.hidden).toBe(true);
    });

    it('expects the player shortly after the iframe has loaded', () => {
        const page = start();
        page.listeners['document.load']({ target: {} });
        vi.advanceTimersByTime(3000);
        expect(page.notice.hidden).toBe(true);
        page.listeners['document.load']({ target: page.frame });
        vi.advanceTimersByTime(3000);
        expect(page.notice.hidden).toBe(false);
    });

    it('shows the content once the player reports, even late', () => {
        const page = start();
        vi.advanceTimersByTime(15000);
        expect(page.frame.hidden).toBe(true);
        page.message({ type: 'mod_exelearning', action: 'ready' });
        expect(page.frame.hidden).toBe(false);
        expect(page.notice.hidden).toBe(true);
    });

    it('does not show the error after the player has reported', () => {
        const page = start();
        page.message({ type: 'mod_exelearning', action: 'ready' });
        page.listeners['document.load']({ target: page.frame });
        vi.advanceTimersByTime(20000);
        expect(page.notice.hidden).toBe(true);
        expect(page.frame.hidden).toBe(false);
    });
});
