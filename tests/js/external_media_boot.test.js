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

// The bundle that view.php puts on the activity page, not a copy of its logic, and
// the script that starts it there.
import '../../js/exe_external_media/exe-external-media-host.min.js';
import '../../js/external_media_boot.js';

describe('external media on the activity page (the vendored bundle)', () => {
    let handles;
    let attach;

    beforeEach(() => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});   // The bundle's deprecation notice.
        document.body.innerHTML = '<iframe id="exelearningobject"></iframe>';
        handles = [];
        const original = window.exeMediaHost.attach;
        attach = vi.spyOn(window.exeMediaHost, 'attach').mockImplementation((...args) => {
            const handle = original(...args);
            handle.detach = vi.fn(handle.detach);
            handles.push(handle);
            return handle;
        });
    });
    afterEach(() => { vi.restoreAllMocks(); });

    it('starts the embed relay and attaches the media host to the package frame', () => {
        const relay = vi.spyOn(window.exeEmbedRelay, 'init');
        window.exeLearningExternalMedia.init({ mode: 'strict', whitelist: ['www.youtube-nocookie.com'] });
        expect(relay).toHaveBeenCalledWith({ mode: 'strict', whitelist: ['www.youtube-nocookie.com'] });
        expect(attach).toHaveBeenCalledTimes(1);
        expect(attach.mock.calls[0][0]).toBe(document.getElementById('exelearningobject'));
    });

    // The editor overlay calls window.exeMediaHost.closeAll() before it opens, when
    // that is a function (amd/src/editor_modal.js). The bundle has no such call.
    it('lets the editor close what is playing, and goes on serving the package after', () => {
        window.exeLearningExternalMedia.init({ mode: 'open', whitelist: [] });
        expect(typeof window.exeMediaHost.closeAll).toBe('function');

        window.exeMediaHost.closeAll();

        expect(handles[0].detach).toHaveBeenCalledTimes(1);
        // The editor may be closed without saving, which leaves this page as it was.
        expect(attach).toHaveBeenCalledTimes(2);
        expect(handles[1].detach).not.toHaveBeenCalled();
    });
});
