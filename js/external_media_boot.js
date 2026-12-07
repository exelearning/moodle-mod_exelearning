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
 * Starts the external media host on the activity page.
 *
 * view.php inlines this after the vendored bundle
 * (js/exe_external_media/exe-external-media-host.min.js), which is not patched here.
 *
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
(function () {
    'use strict';

    /**
     * @param {Object} config {mode, whitelist} for the embed relay of the bundle.
     * @param {Window} [win] The activity page (default: the global window).
     */
    function init(config, win) {
        win = win || window;
        win.exeEmbedRelay.init(config);

        var media = null;
        function attach() {
            var frame = win.document.getElementById('exelearningobject');
            media = (frame && win.exeMediaHost) ? win.exeMediaHost.attach(frame, {}) : null;
        }
        // The editor overlay closes what is playing before it opens
        // (amd/src/editor_modal.js). The bundle has no call for that: detaching the
        // host tears its player down, and a new host takes its place, because the
        // editor can be closed without saving and that leaves this page as it was.
        win.exeMediaHost.closeAll = function () {
            if (media) { media.detach(); attach(); }
        };
        // This runs before the package iframe exists in the page, so the relay's
        // listeners are in place in time; the host needs the element itself.
        if (win.document.readyState === 'loading') {
            win.document.addEventListener('DOMContentLoaded', attach);
        } else {
            attach();
        }
    }

    var exp = { init: init };
    // Test runner (Vitest/Node) consumes module.exports.
    if (typeof module !== 'undefined' && module.exports) { module.exports = exp; }
    // Browser bootstrap (view.php) consumes window.exeLearningExternalMedia.
    if (typeof window !== 'undefined') { window.exeLearningExternalMedia = exp; }
})();
