import { defineConfig } from 'vitest/config';

// Vitest config for the plugin's own JavaScript unit tests. Scope is deliberately
// narrow: the grade-critical SCORM tracker (js/scorm_tracker.js) and the editor's
// bootstrap script (editor/index.php). Other UI glue
// (amd/src/fullscreen.js, resize.js, ...) and the vendored pipwerks
// wrappers (assets/scorm/*) are out of scope. The embedded editor (exelearning/) ships
// its own Vitest suite and is not retested here.
export default defineConfig({
    test: {
        alias: [{find: /^core\/(str|log)$/, replacement: new URL('./tests/js/moodle_core.js', import.meta.url).pathname}],
        globals: true,
        // happy-dom gives the tracker a window/document for resolveObjectMap and the
        // beforeunload wiring, matching the embedded editor's own setup.
        environment: 'happy-dom',
        include: ['tests/js/**/*.test.js'],
        coverage: {
            provider: 'v8',
            reporter: ['text', 'lcovonly', 'cobertura'],
            reportsDirectory: './coverage',
            include: ['js/**', 'amd/src/editor_modal.js'],
            // The editor bridge lives in js/ only because it is not an AMD module; it stays
            // out of unit scope (DEC-74-01: postMessage glue to editor internals, e2e territory).
            exclude: ['js/moodle_exe_bridge.js'],
        },
    },
});
