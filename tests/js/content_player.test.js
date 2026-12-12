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
 * Vitest unit tests for the content domain player page (js/content_player.js).
 *
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import '../../js/scorm_tracker.js';
import '../../js/content_player.js';

const { boot } = window.exeContentPlayer;
const APP = 'https://moodle.example';
const PLAYER = 'https://m01.content.example/mod/exelearning/content.php/TOKEN/player.html';
const PACKAGE = 'https://m01.content.example/mod/exelearning/content.php/TOKEN/7/';

/**
 * A player page window. The package frame is a stub whose document is the test
 * document, so the tracker (which reads the global document) sees the iDevices in it.
 */
function makeWindow({ embedded = true, hash = '' } = {}) {
    const frame = {
        src: '',
        contentDocument: document,
        contentWindow: { location: { href: PACKAGE + 'index.html' } },
        addEventListener: (type, fn) => { frame['on' + type] = fn; },
    };
    vi.spyOn(document, 'getElementById').mockImplementation((id) => {
        return id === 'exelearningobject' ? frame : document.querySelector('#' + id);
    });
    const listeners = {};
    const win = {
        document: {
            documentElement: {
                getAttribute: (name) => ({ 'data-app-origin': APP, 'data-entry': '7/index.html?exe-teacher=1' })[name],
            },
            getElementById: () => frame,
        },
        location: { hash, href: PLAYER + hash },
        exeScormTracker: window.exeScormTracker,
        addEventListener: (type, fn) => { listeners[type] = fn; },
        removeEventListener: (type, fn) => { if (listeners[type] === fn) { delete listeners[type]; } },
    };
    win.parent = embedded ? { postMessage: vi.fn() } : win;
    return { win, frame, listeners };
}

/**
 * Boots the player as the Moodle page answers it: with what the visit resumes.
 *
 * @returns {Object} The tracker.
 */
function started({ win, listeners }, resume = {}) {
    let tracker = null;
    expect(boot(win, (t) => { tracker = t; })).toBeNull();
    listeners.message({ source: win.parent, origin: APP, data: { type: 'mod_exelearning', action: 'init', ...resume } });
    return tracker;
}

describe('content player', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div class="idevice_node" id="ide-q"><button id="check">Check</button></div>';
    });
    afterEach(() => {
        vi.restoreAllMocks();
        vi.useRealTimers();
    });

    it('does not start by itself outside a player page', () => {
        expect(window.API).toBeUndefined();
    });

    it('offers the SCORM API before loading the package, with the deep link fragment', () => {
        const page = makeWindow({ hash: '#ide-q' });
        boot(page.win);
        expect(page.win.API).toBeUndefined();
        expect(page.frame.src).toBe('');
        started(page, { location: 'html/unit-2.html' });
        expect(typeof page.win.API.LMSInitialize).toBe('function');
        // A deep link to an iDevice opens the front page, not the remembered one.
        expect(page.frame.src).toBe(PACKAGE + 'index.html?exe-teacher=1#ide-q');
    });

    it('reports to the Moodle origin only', () => {
        const { win } = makeWindow();
        boot(win);
        expect(win.parent.postMessage).toHaveBeenCalledTimes(1);
        expect(win.parent.postMessage).toHaveBeenCalledWith({ type: 'mod_exelearning', action: 'ready' }, APP);
    });

    it('posts what has to be saved once the learner answers', () => {
        vi.useFakeTimers();
        const page = makeWindow();
        const { win } = page;
        const tracker = started(page);
        tracker.noteInteraction(document.getElementById('check'));
        win.API.LMSSetValue('cmi.suspend_data', '1. "Quiz"; score: 80%; weighted: 100%');
        win.API.LMSSetValue('cmi.core.score.raw', '80');
        // Handed over at once: the Moodle page is the one that spaces the requests.
        vi.advanceTimersByTime(0);
        const [message, target] = win.parent.postMessage.mock.calls[1];
        expect(target).toBe(APP);
        // What the tracker adds to a commit (answeredat, with PR 193) goes too: the
        // Moodle page applies the contract.
        expect(message).toMatchObject({
            type: 'mod_exelearning',
            action: 'track',
            cmi: { 'cmi.suspend_data': '1. "Quiz"; score: 80%; weighted: 100%', 'cmi.core.score.raw': '80' },
            itemscores: { 'ide-q': { scorepct: 80, weighted: 100, title: 'Quiz' } },
            answered: ['ide-q'],
            flush: false,
        });
    });

    it('hands over every field of a commit, whatever the tracker puts in it', () => {
        const page = makeWindow();
        const { win } = page;
        let transport;
        win.exeScormTracker = { createScormApi: (config) => { transport = config.transport; return { api: {} }; } };
        started(page);
        expect(transport({ cmi: {}, answeredat: { 'ide-q': 5 }, location: 'html/p2.html' }, true)).toBe(true);
        expect(win.parent.postMessage.mock.calls[1][0]).toEqual({
            type: 'mod_exelearning',
            action: 'track',
            flush: true,
            cmi: {},
            answeredat: { 'ide-q': 5 },
            location: 'html/p2.html',
        });
    });

    // The Moodle page keeps the session alive on this news (js/content_relay.js).
    it('reports every package page that loads', () => {
        const page = makeWindow();
        const { win, frame } = page;
        started(page);
        const before = win.parent.postMessage.mock.calls.length;
        frame.onload();
        expect(win.parent.postMessage.mock.calls.length).toBe(before + 1);
        expect(win.parent.postMessage.mock.calls[before]).toEqual([{ type: 'mod_exelearning', action: 'active' }, APP]);
    });

    it('hands over what is left when the page is closed', () => {
        const page = makeWindow();
        const { win, listeners } = page;
        const tracker = started(page);
        tracker.noteInteraction(document.getElementById('check'));
        win.API.LMSSetValue('cmi.core.score.raw', '80');
        listeners.pagehide();
        expect(win.parent.postMessage.mock.calls[1][0]).toMatchObject({ action: 'track', flush: true });
    });

    it('plays without reporting when it is not framed', () => {
        const { win, frame } = makeWindow({ embedded: false });
        const tracker = boot(win);
        tracker.noteInteraction(document.getElementById('check'));
        win.API.LMSSetValue('cmi.core.score.raw', '80');
        expect(win.API.LMSCommit()).toBe('true');
        expect(frame.src).toBe(PACKAGE + 'index.html?exe-teacher=1');
    });

    // The package's own scripts share this origin and could post an "init" too; only
    // the Moodle page, the parent window on the Moodle origin, starts the player.
    it.each([
        ['another window', (win) => ({ source: {}, origin: APP })],
        ['another origin', (win) => ({ source: win.parent, origin: 'https://m01.content.example' })],
        ['another message', (win) => ({ source: win.parent, origin: APP, data: { type: 'mod_exelearning', action: 'track' } })],
    ])('waits for the Moodle page, not for %s', (label, from) => {
        const page = makeWindow();
        boot(page.win);
        page.listeners.message({ data: { type: 'mod_exelearning', action: 'init', location: 'html/x.html' }, ...from(page.win) });
        expect(page.win.API).toBeUndefined();
        expect(page.frame.src).toBe('');
    });

    it('opens the page the learner was on, with what their attempt holds', () => {
        const page = makeWindow();
        let config;
        page.win.exeScormTracker = { createScormApi: (c) => { config = c; return { api: {} }; } };
        started(page, {
            cmi: { 'cmi.suspend_data': 'S' },
            itemscores: { 'ide-q': { scorepct: 80 } },
            location: 'html/página 2.html',
        });
        expect(page.frame.src).toBe(PACKAGE + 'html/p%C3%A1gina%202.html?exe-teacher=1');
        expect(config).toMatchObject({ cmi: { 'cmi.suspend_data': 'S' }, itemscores: { 'ide-q': { scorepct: 80 } } });
        // Nothing that says who the learner is reaches this origin.
        expect(Object.keys(config).sort()).toEqual(['bindUnload', 'cmi', 'commitDelay', 'itemscores', 'transport']);
    });

    // The Moodle page sends it to track.php; the package page names it relative to the
    // package root, as the server stores it.
    it('reports the package page the learner moves to, once', () => {
        const page = makeWindow();
        started(page, { location: 'index.html' });
        const posted = () => page.win.parent.postMessage.mock.calls.map(([m]) => m).filter((m) => m.action === 'location');
        page.frame.onload();
        expect(posted()).toEqual([]);
        page.frame.contentWindow.location.href = PACKAGE + 'html/unit-2.html?exe-teacher=1#top';
        page.frame.onload();
        page.frame.onload();
        page.frame.contentWindow.location.href = 'https://elsewhere.example/page.html';
        page.frame.onload();
        expect(posted()).toEqual([{ type: 'mod_exelearning', action: 'location', path: 'html/unit-2.html' }]);
    });

    // A preview, the guest and a site without resume name no page: nothing to report.
    it('reports no page when the visit resumes nothing', () => {
        const page = makeWindow();
        started(page);
        page.frame.contentWindow.location.href = PACKAGE + 'html/unit-2.html';
        page.frame.onload();
        expect(page.win.parent.postMessage.mock.calls.some(([m]) => m.action === 'location')).toBe(false);
    });
});
