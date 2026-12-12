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
 * Player page of the content domain (admin setting `contentdomain`).
 *
 * content.php serves this script, with js/scorm_tracker.js before it, in the player
 * page: the document on the activity's content origin that frames the package. That
 * page stands where the Moodle page stands without a content domain, so the SCORM 1.2
 * bridge keeps its shape: the package finds `API` in its parent window and the tracker
 * reads the package document, all inside the content origin, and the state survives
 * the package moving from page to page.
 *
 * The only things that leave this origin are the data to save and the package page
 * the learner is on. They are posted to the Moodle page (js/content_relay.js), which
 * holds the session key and makes the request. Messages are addressed to the Moodle
 * origin, so no other page that frames this one receives them. The one message this
 * page listens to is the Moodle page's answer to "ready", from its parent window and
 * the Moodle origin: what the visit resumes (DEC-193-01), before the package loads.
 *
 * Exposed as window.exeContentPlayer (the page boots itself) and module.exports (Vitest).
 *
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
(function () {
    'use strict';

    /**
     * The package page a URL names, relative to the package root, as the server
     * stores it: no query or fragment, decoded, the root read as its front page.
     *
     * @param {string} href The URL of the page the package frame shows.
     * @param {URL} root The package root.
     * @returns {string|null} The page, or null when it is not one of the package.
     */
    function packagePath(href, root) {
        try {
            var url = new URL(href);
            if (url.origin !== root.origin || url.pathname.indexOf(root.pathname) !== 0) { return null; }
            var path = decodeURIComponent(url.pathname.slice(root.pathname.length));
            return path === '' ? 'index.html' : path;
        } catch (e) { return null; }
    }

    /**
     * Start the player in a window whose document is the player page.
     *
     * Framed by the Moodle page, it says it is ready and waits for what the visit
     * resumes; opened outside Moodle there is nobody to report to, and the package
     * plays at once.
     *
     * @param {Window} win The player page window.
     * @param {Function} [started] Called with the tracker once the package is loading.
     */
    function boot(win, started) {
        var root = win.document.documentElement;
        var appOrigin = root.getAttribute('data-app-origin');
        var host = (win.parent && win.parent !== win) ? win.parent : null;
        var entry = new URL(root.getAttribute('data-entry'), win.location.href);
        var packageRoot = new URL('./', entry);

        function post(message) {
            message.type = 'mod_exelearning';
            if (host) { host.postMessage(message, appOrigin); }
        }

        function start(resume) {
            var tracker = win.exeScormTracker.createScormApi({
                transport: function (data, sync) {
                    // The Moodle page sends what the contract names, with its identity.
                    var message = { action: 'track', flush: sync };
                    for (var key in data) {
                        if (Object.prototype.hasOwnProperty.call(data, key)) { message[key] = data[key]; }
                    }
                    post(message);
                    return true;
                },
                // The Moodle page spaces the requests and sends what is left when it is
                // closed, so every write is handed over at once.
                commitDelay: 0,
                bindUnload: false,
                // What the attempt this visit continues holds (DEC-193-01).
                cmi: resume.cmi,
                itemscores: resume.itemscores
            });
            win.API = tracker.api;
            win.addEventListener('pagehide', function () { tracker.api.LMSFinish(); });

            var frame = win.document.getElementById('exelearningobject');
            var reported = resume.location;
            frame.addEventListener('load', function () {
                // News for the Moodle page, which keeps the session alive on it: these
                // requests do not carry its cookie.
                post({ action: 'active' });
                var path;
                try { path = packagePath(frame.contentWindow.location.href, packageRoot); } catch (e) { path = null; }
                if (typeof reported === 'string' && path !== null && path !== reported) {
                    reported = path;
                    post({ action: 'location', path: path });
                }
            });
            // The page the learner was on, unless the fragment deep links to an iDevice
            // from the gradebook (see view.php): that opens the front page.
            var page = entry;
            if (!win.location.hash && typeof resume.location === 'string' && resume.location !== 'index.html') {
                page = new URL(resume.location, packageRoot);
                page.search = entry.search;
            }
            frame.src = page.href + win.location.hash;
            if (started) { started(tracker); }
            return tracker;
        }

        if (!host) { return start({}); }
        win.addEventListener('message', function onInit(event) {
            var data = event.data;
            if (event.source !== host || event.origin !== appOrigin || !data
                    || data.type !== 'mod_exelearning' || data.action !== 'init') {
                return;
            }
            win.removeEventListener('message', onInit);
            start(data);
        });
        post({ action: 'ready' });
        return null;
    }

    var exp = { boot: boot };
    if (typeof module !== 'undefined' && module.exports) { module.exports = exp; }
    if (typeof window !== 'undefined') {
        window.exeContentPlayer = exp;
        if (window.exeScormTracker && document.documentElement.hasAttribute('data-entry')) { boot(window); }
    }
})();
