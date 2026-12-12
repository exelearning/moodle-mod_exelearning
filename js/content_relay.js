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
 * Moodle-page side of the SCORM bridge on a content domain (admin setting `contentdomain`).
 *
 * view.php injects this inline, before the iframe, when the package is served from a
 * content origin. The package and its tracker run there (js/content_player.js) and
 * cannot reach this page; they post the data to save, and this script makes the
 * track.php request with the session key, which never leaves this page.
 *
 * A message is accepted only when it comes from the window of the activity iframe
 * (event.source) and from the activity's content origin (event.origin). What it
 * carries is still untrusted: track.php validates and clamps it for the current user,
 * exactly as it does for a package served from the Moodle origin.
 *
 * If the player never reports, the content domain cannot be reached: an error is
 * shown in place of the iframe. The package is never loaded from the Moodle origin
 * instead.
 *
 * Exposed as window.exeContentRelay (view.php) and module.exports (Vitest).
 *
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
(function () {
    'use strict';

    // Bytes a beacon may carry: browsers refuse more than 64 KiB, counted over every
    // beacon still pending, so some room is left.
    var BEACON_LIMIT = 60 * 1024;
    // How many times a save the server did not record is sent again, and after how long.
    var RETRIES = 3;
    var RETRY_DELAY = 5000;
    // How long a save may wait for its answer before it is taken as failed: one that
    // never answers would otherwise hold back every later save.
    var REQUEST_TIMEOUT = 30000;
    // The longest package page path a location report may name.
    var PATH_LIMIT = 1024;
    // The message contract. The content origin is not trusted: the package's own
    // scripts share it with the player and can post anything the player can. A track
    // message hands over only what the learner did, each field in its shape (an object
    // or a list, never a string or null); track.php validates and clamps every one of
    // them for the current user. Everything that says who and what the save is for is
    // this page's and comes from its config: the activity (id), the Moodle-issued
    // viewer session (session), the session key (sesskey) and the package this viewer
    // runs (package). Whatever else a message carries is not sent; a field added to
    // the tracker's commit must be added here, which tests/js/content_relay.test.js
    // checks against js/scorm_tracker.js.
    var SCORING = { cmi: 'object', itemscores: 'object', answered: 'array', answeredat: 'object' };
    var IDENTITY = ['id', 'session', 'sesskey', 'package'];

    /**
     * Create and start the relay.
     *
     * @param {Object} config iframeid, noticeid, contentorigin, cmid, trackurl, session,
     *     sesskey; optionally savedelay, retrydelay, waitafterload and waittotal in ms.
     * @param {Object} [deps] window, fetch, sendBeacon and xhr (a factory), for tests.
     * @returns {{onMessage: Function, flush: Function}} Handlers, for tests.
     */
    function init(config, deps) {
        deps = deps || {};
        var win = deps.window || window;
        var doc = win.document;
        var fetchFn = deps.fetch || win.fetch.bind(win);
        var beacon = deps.sendBeacon || win.navigator.sendBeacon.bind(win.navigator);
        var xhrFactory = deps.xhr || function () { return new win.XMLHttpRequest(); };
        // How many times a save the server did not record is sent again by itself.
        var retries = RETRIES;
        // The request body not yet confirmed by the server, and the timer that sends it.
        var pending = null;
        // The last body the server confirmed: the same data again has nothing new.
        var confirmed = null;
        // Whether a save is waiting for its answer.
        var saving = false;
        var timer = null;
        var ready = false;
        // When the Moodle session was last kept alive.
        var touched = 0;

        function frame() { return doc.getElementById(config.iframeid); }

        function showError(failed) {
            var notice = doc.getElementById(config.noticeid);
            if (notice) { notice.hidden = !failed; }
            if (frame()) { frame().hidden = failed; }
        }

        function expectReady(ms) {
            win.setTimeout(function () { if (!ready) { showError(true); } }, ms);
        }

        // A request that has not answered in time is cancelled and taken as failed.
        // The server may still record it, later than a newer one; what each answer
        // was given when travels with it (answeredat), and track.php keeps the later.
        function post(body) {
            var abort = typeof win.AbortController === 'function' ? new win.AbortController() : null;
            var limit = abort ? win.setTimeout(function () { abort.abort(); }, config.requesttimeout || REQUEST_TIMEOUT) : null;
            return fetchFn(config.trackurl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: body,
                credentials: 'same-origin',
                signal: abort ? abort.signal : undefined
            }).then(function (response) {
                // The limit covers reading the answer too: a body that stops arriving
                // holds the request as much as a status that never comes.
                return response.text().then(function (text) {
                    return { response: response, text: text };
                });
            }).then(function (answer) {
                win.clearTimeout(limit);
                return answer;
            }, function (error) {
                // However the request failed, it is over: its limit must not cancel it.
                win.clearTimeout(limit);
                throw error;
            });
        }

        // Whether the answer says the commit was recorded. A 2xx status alone does not:
        // track.php is a Moodle AJAX script, and Moodle answers a failed one (expired
        // session, rejected key) with HTTP 200 and the error in the body. The endpoint's
        // own answer always has "ok", and names an error when it recorded nothing.
        function recorded(response, text) {
            if (!response.ok) { return false; }
            try {
                var answer = JSON.parse(text);
                return !!answer && typeof answer.ok === 'boolean' && !answer.error;
            } catch (e) { return false; }
        }

        function save() {
            timer = null;
            var body = pending;
            // The same data may have been confirmed since this save was set. One save at
            // a time: answered after a newer one, an older body would put its scores
            // back. Whatever arrives meanwhile goes when this one is answered.
            if (!body || saving) { return; }
            saving = true;
            // Not kept alive: the browser refuses a kept-alive body over 64 KiB, and a
            // save cancelled by leaving the page is still pending for the beacon.
            post(body).then(function (answer) {
                // A newer body may have arrived meanwhile; a failed one stays pending
                // and goes out again by itself, with the next save or when the page
                // is left.
                if (!recorded(answer.response, answer.text)) {
                    retry(body);
                } else {
                    confirmed = body;
                    if (pending === body) {
                        pending = null;
                        retries = RETRIES;
                    }
                }
                return null;
            }).catch(function () { retry(body); return null; }).then(function () {
                saving = false;
                if (pending && pending !== body && !timer) { save(); }
            });
        }

        // After the last answer on a page nothing else writes, so nothing else would
        // send a failed save before the page is left.
        function retry(body) {
            if (pending === body && !timer && retries > 0) {
                retries--;
                timer = win.setTimeout(save, config.retrydelay || RETRY_DELAY);
            }
        }

        // A content host never sees the session cookie, so the requests for the package
        // no longer renew the Moodle session as they do without a content domain. A
        // commit without a score does: track.php acknowledges it and records nothing.
        function touch() {
            var now = Date.now();
            if (now - touched < 60000) { return; }
            touched = now;
            // The answer is read to its end, or the browser keeps the request open.
            post(JSON.stringify({ id: config.cmid, session: config.session, cmi: {}, sesskey: config.sesskey }))
                .catch(function () { return null; });
        }

        function shaped(value, shape) {
            return shape === 'array' ? Array.isArray(value)
                : (!!value && typeof value === 'object' && !Array.isArray(value));
        }

        // The request body for a track message, by the contract above; null when the
        // message carries no CMI data. The session key goes in the body, never in the
        // URL (SEC-04).
        function commit(data) {
            if (!shaped(data.cmi, 'object')) { return null; }
            var body = { id: config.cmid, session: config.session };
            Object.keys(SCORING).forEach(function (key) {
                if (shaped(data[key], SCORING[key])) { body[key] = data[key]; }
            });
            body.itemscores = body.itemscores || {};
            body.package = config.package;
            body.sesskey = config.sesskey;
            return JSON.stringify(body);
        }

        function track(data) {
            var body = commit(data);
            // Already waiting to go, or what the server already has: nothing new. A
            // timer is not set back either, so a package writing the same data over
            // and over cannot hold a save back.
            if (!body) { return; }
            if (body === pending || (!pending && body === confirmed)) {
                // Only an explicit commit sends what is waiting at once, also once its
                // tries ran out: it is sent once more, so each explicit commit adds one
                // request at most. One already travelling is not sent twice.
                if (data.flush === true && body === pending && !saving) {
                    if (timer) { win.clearTimeout(timer); }
                    save();
                }
                return;
            }
            pending = body;
            // A new commit gets its own tries, whatever the earlier ones used up.
            retries = RETRIES;
            if (timer) { win.clearTimeout(timer); }
            if (data.flush === true) {
                save();
            } else {
                // One request per burst of writes, like the tracker's own autocommit.
                timer = win.setTimeout(save, config.savedelay || 500);
            }
        }

        // The package page the learner is on, for their next visit (DEC-193-01). Only
        // when this viewer resumes (its config names the page the server remembers): a
        // preview, the guest and a site without resume send none. It goes in its own
        // request, never in a save, so it cannot replace scores waiting to go. One at
        // a time, so an older page never arrives after a newer one; one the server did
        // not answer for is sent again a few times while the learner stays there.
        var place = { path: null, busy: false, tries: 0, timer: null };
        function locate(path) {
            if (typeof config.location !== 'string' || typeof path !== 'string'
                    || path === '' || path.length > PATH_LIMIT || path === place.path) {
                return;
            }
            place.path = path;
            place.tries = RETRIES;
            if (place.timer) { win.clearTimeout(place.timer); place.timer = null; }
            sendLocation();
        }
        function sendLocation() {
            if (place.busy) { return; }
            var path = place.path;
            place.busy = true;
            post(JSON.stringify({ id: config.cmid, sesskey: config.sesskey, cmi: {}, location: path }))
                .then(function (answer) { return located(answer.response, answer.text); })
                .catch(function () { return false; })
                .then(function (answered) {
                    place.busy = false;
                    if (path !== place.path) { sendLocation(); return; }
                    if (!answered && place.tries > 0) {
                        place.tries--;
                        place.timer = win.setTimeout(function () {
                            place.timer = null;
                            if (path === place.path) { sendLocation(); }
                        }, config.retrydelay || RETRY_DELAY);
                    }
                });
        }
        // Whether track.php answered for the page: stored, or no retry would change
        // its answer (not a page of the package, a preview).
        function located(response, text) {
            if (!response.ok) { return false; }
            try {
                var answer = JSON.parse(text);
                return !!answer && ['stored', 'invalid', 'ignored'].indexOf(answer.location) !== -1;
            } catch (e) { return false; }
        }

        // What the player needs to resume the attempt: its CMI data, the scores the
        // server holds and the page to open. Nothing else crosses to the content
        // origin: the session key, the viewer session and the package identity stay
        // here and are added to every request.
        function bootstrap(fr) {
            fr.contentWindow.postMessage({
                type: 'mod_exelearning',
                action: 'init',
                cmi: config.cmi,
                itemscores: config.itemscores,
                location: config.location
            }, config.contentorigin);
        }

        function onMessage(event) {
            var fr = frame();
            if (!fr || !fr.contentWindow || event.source !== fr.contentWindow
                    || event.origin !== config.contentorigin) {
                return;
            }
            var data = event.data;
            if (!data || data.type !== 'mod_exelearning') { return; }
            if (data.action === 'ready') {
                ready = true;
                showError(false);
                bootstrap(fr);
            } else if (data.action === 'track') {
                track(data);
            } else if (data.action === 'location') {
                locate(data.path);
            } else if (data.action === 'active') {
                touch();
            }
        }

        // Leaving the page: fetch may be cancelled, a beacon is not. A beacon is refused
        // over 64 KiB (sendBeacon answers false): that body goes synchronously instead,
        // which Firefox and Safari still send while the page is left.
        function flush() {
            if (timer) { win.clearTimeout(timer); timer = null; }
            if (!pending) { return; }
            var blob = new Blob([pending], { type: 'application/json' });
            if (blob.size <= BEACON_LIMIT && beacon(config.trackurl, blob)) { return; }
            try {
                var xhr = xhrFactory();
                xhr.open('POST', config.trackurl, false);
                xhr.setRequestHeader('Content-Type', 'application/json');
                xhr.send(pending);
            } catch (e) {
                // Chromium refuses a synchronous request while the page is left.
            }
        }

        // Back from the back-forward cache: a beacon the browser took on leaving is no
        // proof the server stored it, so what was still pending goes again.
        function onShow(event) {
            if (event && event.persisted && pending && !saving && !timer) { save(); }
        }

        win.addEventListener('message', onMessage);
        win.addEventListener('pagehide', flush);
        win.addEventListener('pageshow', onShow);
        // The iframe fires load for an error page too, so shortly after it the player
        // must have reported; the longer wait covers a host that never answers.
        doc.addEventListener('load', function (event) {
            if (event.target === frame()) { expectReady(config.waitafterload || 3000); }
        }, true);
        expectReady(config.waittotal || 15000);

        return { onMessage: onMessage, flush: flush };
    }

    var exp = { init: init, SCORING: SCORING, IDENTITY: IDENTITY };
    if (typeof module !== 'undefined' && module.exports) { module.exports = exp; }
    if (typeof window !== 'undefined') { window.exeContentRelay = exp; }
})();
