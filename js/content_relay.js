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
    // Fields of a track message that are not the commit's: how it travels, and the
    // identity, which is the Moodle page's.
    var NOT_SENT = { type: true, action: true, flush: true, id: true, session: true, sesskey: true };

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

        function post(body) {
            return fetchFn(config.trackurl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: body,
                credentials: 'same-origin'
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
            post(body).then(function (response) {
                return response.text().then(function (text) {
                    // A newer body may have arrived meanwhile; a failed one stays pending
                    // and goes out again by itself, with the next save or when the page
                    // is left.
                    if (!recorded(response, text)) {
                        retry(body);
                    } else if (pending === body) {
                        pending = null;
                        retries = RETRIES;
                    }
                    return null;
                });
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
                .then(function (response) { return response.text(); })
                .catch(function () { return null; });
        }

        function track(data) {
            if (!data.cmi || typeof data.cmi !== 'object') { return; }
            // Every field of the commit goes, as the tracker sends it without a content
            // domain; track.php checks them. Identity (activity, attempt, session key) is
            // this page's. The session key goes in the body, never in the URL (SEC-04).
            var body = {};
            for (var key in data) {
                if (Object.prototype.hasOwnProperty.call(data, key) && !NOT_SENT.hasOwnProperty(key)) {
                    body[key] = data[key];
                }
            }
            body.itemscores = (data.itemscores && typeof data.itemscores === 'object') ? data.itemscores : {};
            body.answered = Array.isArray(data.answered) ? data.answered : undefined;
            body.id = config.cmid;
            body.session = config.session;
            body.sesskey = config.sesskey;
            pending = JSON.stringify(body);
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
            } else if (data.action === 'track') {
                track(data);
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

        win.addEventListener('message', onMessage);
        win.addEventListener('pagehide', flush);
        // The iframe fires load for an error page too, so shortly after it the player
        // must have reported; the longer wait covers a host that never answers.
        doc.addEventListener('load', function (event) {
            if (event.target === frame()) { expectReady(config.waitafterload || 3000); }
        }, true);
        expectReady(config.waittotal || 15000);

        return { onMessage: onMessage, flush: flush };
    }

    var exp = { init: init };
    if (typeof module !== 'undefined' && module.exports) { module.exports = exp; }
    if (typeof window !== 'undefined') { window.exeContentRelay = exp; }
})();
