# SCORM 1.2 tracking flow

The plugin supplies one synchronous `window.API` in the Moodle viewer. All package
pages share it. Browser tracking uses SCORM 1.2 only; the mobile service enters the
same server ingestion pipeline (DEC-122-01).

## Package and host runtime

`package_manager::extract_stored()` installs the plugin's complete runtime pair,
regardless of which runtime the uploaded archive contained (DEC-105-01).
`assets/scorm/SOURCE` identifies the immutable upstream commit, version stamp and
both file digests. The runtime is generated with upstream's exporter assembler,
without local changes.

`scorm_injector::inject()` loads that pair once and opens
`exeScorm12.session.open({ ownsLifecycle: false })` (DEC-105-02). It removes an
uploaded SCORM export's `loadPage()` body handler and `exe-scorm`/`exe-scorm12`
classes. This keeps each iframe page from finishing the shared host session.
The iframe keeps the permissions documented in [TRACKING](TRACKING.md).

## Browser to gradebook

1. `view.php` creates the API from `js/scorm_tracker.js` before loading the iframe.
   Its session token groups all commits of this viewer load into one attempt. When
   the learner's latest attempt is unfinished, the viewer reuses its token and starts
   the API with the state that attempt left behind (DEC-193-01).
2. `LMSSetValue` buffers CMI fields. On `cmi.suspend_data`, the tracker captures
   per-iDevice scores by stable objectid while the scoring page is available.
3. Versioned `exe12/1` records carry their objectids directly. Legacy records use
   the current iframe DOM to resolve page-local positions, with stale-slot guards.
   Non-evaluable records and empty score fields do not create per-item grades.
4. Nothing is sent until the learner interacts with an iDevice and a score is then
   written on that page, so the load-time 0 seeds never create an attempt. From then
   on `LMSCommit` sends the buffered state immediately; a 500 ms autocommit also
   persists critical changes. A write the endpoint did not record keeps the
   buffer dirty for the next send, sets the last error to 101 and is sent again
   by itself up to three times, five seconds apart; each new write gets its own
   three tries. That is a failed HTTP
   status, and also a 200 that is not the endpoint's own answer: Moodle reports
   a failed AJAX script (an expired session, a rejected key, a database error)
   with HTTP 200 and the error in the body, so the tracker reads the body and
   takes a commit as recorded only when it carries `ok` and names no error.
   The last error goes back to 0 with a recorded commit and with each
   `LMSInitialize`, because the package's wrapper gives up on a page whose last
   error is not 0 right after initialising.
   An asynchronous commit unanswered after 30 seconds is given up on as one that
   failed (`xhr.timeout`, which fires `timeout` and not `error`); a synchronous
   one cannot have that limit, since setting it throws in a page.
   Every commit carries the whole buffered state, so a commit still travelling
   is aborted when the next one leaves: arriving last, it would put older
   scores back. An aborted request fires neither `load` nor `error` (checked in
   Playwright's Chromium, Firefox and WebKit builds), so its answer never
   reaches the tracker. The server may still record it, after the newer one:
   requests carry no order the server could check yet.
   When the Moodle page is left (`pagehide`) the host sends what is still
   buffered in a beacon (`navigator.sendBeacon()`), a request the browser
   finishes after the page is gone. Chromium refuses a synchronous request there
   ("Synchronous XHR in page dismissal"), which is what the host used before;
   it is kept for a browser without beacons, for a body over 60 KiB, and for a
   beacon the browser refuses (the 64 KiB it allows are shared by every pending
   one). Firefox and Safari still send it.
5. `track.php` validates login, activity permissions and the sesskey in the JSON
   body, then calls `track::ingest()`. `save_track` uses the same ingestion service.
6. The service acknowledges preview and ungraded activity requests without writes
   (DEC-0-06, DEC-126-01). Scored work is serialized per activity/user, constrained
   by the attempt limit, clamped and filtered to registered objectids.
7. Per-item attempts are recorded for the iDevices listed in `answered` (every
   reported one when the key is absent); the overall is recomputed from all reported
   item scores and their weights, where a load seed counts 0 (see
   [TRACKING](TRACKING.md)). PERITEM publishes only itemnumber 1..N; OVERALL
   publishes only itemnumber 0. Completion and lifecycle events follow the shared
   ingestion result.

## Boundaries

Iframe navigation retains the parent API's suspend data and accumulated scores.
Reloading the entire Moodle viewer rebuilds the API. While the learner's latest
attempt is unfinished, the viewer hydrates it with that attempt's session token,
`cmi.suspend_data`, `cmi.core.lesson_status` and results by objectid, and opens the
iframe on the package page they left (DEC-193-01; see [TRACKING](TRACKING.md)).
Otherwise it starts a fresh session token and CMI buffer. Only results are restored:
an iDevice does not redraw the answers given earlier. Attempts and published grades
already stored in Moodle remain intact.

The plugin overall uses the **reported** item map. It does not publish a zero for
an untouched iDevice or derive a package-wide denominator from browser statements.
Upstream's runtime counts registered, untouched evaluable activities as zero once
another activity has a score, so partial totals can differ. For example, 50% on a
60-weight item with its 40-weight peer untouched is 50 in the plugin and 30 in the
runtime. A package-wide plugin denominator requires author-owned weights parsed
from `content.xml`; see [GRADEBOOK](GRADEBOOK.md).

Runtime replacement does not rewrite the `common.js` or iDevice scripts embedded
in older packages. Upstream producer fixes require content exported with the
corrected eXeLearning version.

New work while grading is disabled cannot satisfy status completion because no
attempt is recorded. Historical attempts remain available to completion, and
historical `gradable = 0` rows remain excluded from grades and attempt limits.
