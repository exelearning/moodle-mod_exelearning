# Tracking — end-to-end pipeline and security model

> Canonical end-to-end map of how an eXeLearning iDevice score reaches the Moodle
> gradebook, and the server-side safeguards that bound what a hostile package or a forged
> request can do to a grade (they do not stop a learner from choosing their own score;
> see threat 1). This is the entry point; the two detailed docs
> stay authoritative for their slice:
> - `scorm-shim-current-flow.md` — the SCORM 1.2 shim as shipped today (step-by-step).
> - `tracking-architecture.md` — the single-channel architecture and the retired xAPI channel (DEC-122-01).
>
> Decision trail (Spanish ADRs): `research/decisiones/adr/` — DEC-0-03 (SCORM 1.2),
> DEC-0-06 (preview/grading), DEC-0-07 (attempts), DEC-0-08/DEC-25-01 (grade model),
> DEC-0-10 (completion), DEC-5-01 (objectid routing), DEC-6-01 (overall recompute),
> DEC-26-02 (single `ingest()` entry), DEC-34-01 (critical-bug audit).

## Pipeline

Published eXeLearning v4 iDevices report scores through the **pipwerks** SCORM 1.2
wrapper. The plugin supplies the `window.API` object those iDevices look for, then
funnels every channel into **one** server-side scoring method, `track::ingest()`.

```
 eXeLearning iDevice JS (pipwerks SCORM 1.2)         [inside the opaque-origin iframe]
        │  LMSSetValue / LMSCommit / LMSFinish
        ▼
 window.API shim          libs/exe_scorm_bridge.js + libs/scorm_tracker.js   (in the package page)
        │  buffers CMI pairs; on cmi.suspend_data, resolves each scored iDevice
        │  to its stable objectid from the page's own DOM (DEC-5-01)
        │  postMessage { exelearningBridge:<nonce>, type:'scorm', action:'track',
        │                cmi, itemscores, answered }
        ▼
 relay                    js/scorm_bridge_relay.js   (inline in view.php, the Moodle page)
        │  takes a message only from the window of the package frame, with the nonce;
        │  adds the sesskey, which the package never sees
        │  POST { id:<cmid>, sesskey, session, cmi, itemscores, answered }
        ▼
 track.php                (sesskey + capability; web/AJAX entry)
        │  required_param id (track.php:40) · decode body, then
        │  tracking_endpoint::require_body_sesskey (track.php:51) — the key is in the
        │  body, never the query string (SEC-04)
        │  require_login (track.php:57) · preview gate / require_capability (track.php:62-65)
        │  payload validation (track.php:68-70)
        ▼
 track::ingest()          classes/local/track.php:59-233   ← SHARED scoring pipeline
        │  clamp+normalise score · filter to registered objectids · recompute overall
        │  resolve attempt · enforce maxattempt · route per-iDevice scores
        ▼
 attempts::record_item / aggregate_scaled    classes/local/attempts.php:223 / 279
        │  exelearning_attempt rows (flat, one per (exe,user,attempt,itemnumber))
        ▼
 grade_update('mod/exelearning', …)          track.php ingest:205 / apply_one:541
        │
        ├──► Moodle gradebook (grade_item / grade_grade)
        └──► completion_info::update_state()   track.php ingest:221-224  (DEC-0-10)
```

The **same** `track::ingest()` is reused by the `save_track` web service for the
mobile app (`classes/external/save_track.php:137`, DEC-26-02). The web service only
re-shapes its typed params into the `{cmi, session, itemscores}` payload
(`save_track.php:110-134`) and delegates; it never re-implements scoring. Web and WS
therefore **cannot diverge** on normalisation, objectid filtering, overall recompute,
clamping or the attempt cap — those live in one unit-tested place.

## The bridge (DEC-80-01)

The package frame has no origin, so it cannot call `track.php` itself: it holds neither
the session cookie nor the `sesskey`. Two scripts stand between the iDevices and the
endpoint.

- **In the package page**, `libs/exe_scorm_bridge.js` (`js/scorm_bridge_shim.js`) builds
  the tracker of `libs/scorm_tracker.js` and gives it a transport that posts to the
  parent. Both files, and the external-media client `libs/exe_embed_shim.js`, are copied
  into every package when it is extracted; `package_manager::refresh_runtime()` replaces
  them, as it does the SCORM runtime, when the plugin ships newer ones, so a fix reaches
  the packages that exist already.
- **Each page of a package is a new document, with a new tracker.** The attempt has to go
  on from one to the next, or the server would grade the package on its last page alone.
  A document without an origin has no storage, so the tracker's state (the CMI values,
  the per-iDevice scores, which iDevices were answered) is kept in the name of the frame's
  window, under the prefix `exelearning-scorm:`, and written each time it changes: a name
  written while the page is going away is lost (Chromium drops what `pagehide` writes).
  The package can read and change it, as it can call the API; the server validates what
  arrives either way.
- **In the Moodle page**, `js/scorm_bridge_relay.js` takes a message only when it comes
  from the window of the package frame and carries the nonce of the handshake, and
  forwards it to `track.php`. A save counts as made only when `track.php` says it was
  recorded: Moodle answers a failure of an AJAX script (an expired session, a wrong
  `sesskey`) with HTTP 200 and an error body. A save that was not recorded is tried again
  three times, five seconds apart, and whatever is still pending when the page is left
  goes out with `sendBeacon`. There is no message to the learner when every try fails.
- If the frame has not reported (`ready`) eight seconds after the page started, or
  shortly after its own document loaded, the page shows a "blocked by security
  configuration" notice in its place; a frame that reports later, on a slow connection,
  takes the notice away again.

## Preview vs grading (DEC-0-06)

`?mode=preview` is honoured **only** when the caller holds
`moodle/course:manageactivities` (`track.php:51-52`). A regular student who appends
`?mode=preview` to the URL silently **falls back to grading**: `$ispreview` evaluates
to `false`, so `require_capability('mod/exelearning:savetrack')` runs
(`track.php:53-55`) and the submission is graded normally. Preview itself **never
persists**: `ingest()` returns before any gradebook write
(`classes/local/track.php:96-98`). The web service never previews — it hardcodes
`$ispreview = false` (`save_track.php:137`), so a WS caller cannot grade in preview.

## Attempt model (DEC-0-07)

- **One attempt per page load.** The shim mints a random `session` token
  (`random_string(20)`, `view.php:531`) and stamps every auto-commit of that page
  view with it. `resolve_attempt_number()` reuses the attempt for a known token,
  else allocates `MAX(attempt)+1` (`classes/local/attempts.php:182-206`).
- **An attempt starts when the learner answers.** The package's runtime seeds every
  gradable iDevice with a score of 0 as soon as a page loads, which is byte-identical
  to a real answer worth 0. The tracker therefore sends nothing until a score is
  written after a trusted interaction inside an iDevice of that same page
  (`js/scorm_tracker.js`, exelearning issue 2458): pointer, touch, key, click (the
  only event assistive technology sends) or input/change (dictation). Events a script
  dispatches are not trusted and never count. A window blur counts only when focus
  moved into an iframe, object or embed inside an iDevice (a click on a nested applet
  never reaches the page); switching tabs with an iDevice field focused does not.
  Opening or reviewing the activity creates no attempt, consumes no allowed attempt
  and changes no grade; a submitted 0 is still recorded like any other score.
- **Only answered iDevices get a per-iDevice row.** Once the attempt has started,
  the seed of every gradable iDevice the learner did not answer is still 0 in
  `cmi.suspend_data` (exelearning issue 2481). The tracker posts the full
  `itemscores` map plus `answered`, the objectids answered during this visit. A score
  write (`cmi.suspend_data`, `cmi.core.score.raw`, `cmi.core.lesson_status`) made
  after a trusted interaction on that page is attributed to the iDevice of the
  learner's last such interaction only, so clicking a question's text or opening a
  hint and then answering another iDevice names just the one answered; a genuine 0
  is still attributed. An iDevice whose captured score moved away from its seed
  counts as answered too. `ingest()` recomputes the overall from the full map (the
  attempt score the package computes: an unanswered iDevice counts 0 for this
  attempt) and writes rows with `itemnumber > 0` only for `answered`, whether the
  scores come from the map, an `exe12/` `cmi.suspend_data` or the legacy page-local
  fallback (a slot is matched through the objectid of the grade item it routes to).
  An unanswered iDevice keeps its previous grade, or stays empty. `answered` is
  filtered like `itemscores` (strings naming registered objectids, `> 1000` entries
  or a non-array name nothing). Without the key (the `save_track` web service, an
  older cached tracker) every scored iDevice is recorded as before.
- **Flat table.** `exelearning_attempt` holds one row per
  `(exelearningid, userid, attempt, itemnumber)`; `itemnumber=0` is the overall, `>0`
  is an iDevice (`db/install.xml:71-82`). `record_item()` upserts so repeated
  auto-commits in the same session refine the same row (`attempts.php:223-268`).
- **Aggregation across attempts** by `grademethod` (highest/average/first/last/lowest)
  in `aggregate_scaled()` (`attempts.php:279-311`), over **gradable rows only**: a row
  carrying `gradable = 0` never becomes a mark (DEC-124-03). Since DEC-126-01 nothing
  writes such a row — an ungraded activity records nothing — so the filter now covers
  only rows left by earlier versions and by restored backups.
- **Cap enforcement (DEC-0-07 phase 2).** When `maxattempt > 0` and a *fresh* session
  would exceed `count_user_attempts()` — which counts **gradable attempts only**, so work
  done while the activity was ungraded does not use up the learner's allowance
  (DEC-124-03, DEC-126-01) — `ingest()` returns
  `error => 'maxattemptsreached'` (`track.php` ingest at `classes/local/track.php:148-163`)
  and the endpoint replies **HTTP 409** (`track.php:70-72`) — a conflict, not a 500.
  The web service surfaces the same condition as a warning (`save_track.php:140-147`).

## Security model — threats and mitigations

The package and the request are **not** trusted to assert identity, ownership, or a
final grade. The authenticated Moodle session (`$USER`) is the grading subject; the
server re-derives the overall and only routes to grade items it already knows.

What the server **cannot** check is the per-iDevice score itself. SCORM 1.2 grades on the
client: the iDevice computes the score in the learner's browser and reports it. Any
authenticated learner holding `mod/exelearning:savetrack` can therefore POST `track.php`
(or call `save_track`) with a valid sesskey and arbitrary `itemscores` for the registered
objectids, and get up to full marks on every item. Threats 1–3 bound the **range**
(clamping, registered items only) and threat 7/the attempt cap bound **who** and **how
often**; none of them bound **which value** the learner sends. This is the same accepted
risk as core `mod_scorm` and any client-graded SCORM player; use a server-graded activity
(e.g. `mod_quiz`) when that matters.

| # | Threat | Vector | Mitigation | Evidence (`file:line`) |
|---|--------|--------|------------|------------------------|
| 1 | Inflate the overall grade | Client posts a high `cmi.core.score.raw` | When an objectid map is present the server **recomputes** the overall from per-iDevice `itemscores` (weighted mean) and uses that, never the client overall (DEC-6-01). **Accepted risk:** the per-iDevice scores are themselves client-reported, so a learner who forges `itemscores` still gets the grade they send, within range (see above) | `classes/local/track.php:175-189`; recompute in `recompute_overall_pct()` `classes/local/track.php:308-328` |
| 2 | Skew the grade with unknown items | Inject extra/forged objectids into `itemscores` | Map is `array_filter`-ed to **registered** objectids before recompute (`registered_objectids()`); `apply_item_scores()` independently drops any objectid with no grade item | filter `classes/local/track.php:117-124`; `registered_objectids()` `:466-474`; drop in `apply_item_scores()` `:382-384` |
| 3 | Out-of-range CMI score (e.g. 150%) | `score.raw`/`score.max` or a `150%` in `cmi.suspend_data` | Overall normalised to grade scale then **clamped** to `[grademin, grademax]`; per-iDevice percentages clamped `0..100` before scaling | overall clamp `classes/local/track.php:89-93` & `:178`; suspend clamp `:272`; per-item clamp `apply_item_scores()` `:387` and `recompute_overall_pct()` `:317` |
| 4 | Oversized `itemscores` map (abuse/DoS) | Post thousands of entries | Map `> 1000` entries is dropped with a developer-level `debugging()` notice (a real package emits one entry per gradable iDevice) | `classes/local/track.php:104-112` |
| 5 | Grade another user | Spoof a userid in the payload | The payload carries no userid; `ingest()` is always called with `$USER->id` (web `track.php:66`, WS `save_track.php:137`) | `track.php:66`; `classes/external/save_track.php:137` |
| 6 | CSRF on the tracking endpoint | Cross-site POST to `track.php` | The session key is confirmed before any work. It is carried in the JSON body, not the query string, so access logs and proxies never record it (SEC-04) | `track.php:51`; `classes/local/tracking_endpoint.php` |
| 7 | Unauthorised save | Unauthenticated / unprivileged POST | `require_login($course,…,$cm)` then `require_capability('mod/exelearning:savetrack')` (preview path needs `moodle/course:manageactivities`); WS adds `validate_context()` + same capability | `track.php:46,49-55`; `save_track.php:105-107` |
| 8 | Malicious package reads or rewrites the Moodle page, navigates it or spams modals | iDevice JS tries `parent.document`, `top.location`, `alert()` | The frame's `sandbox` has no `allow-same-origin`: the package runs in an opaque origin, so `parent` and `top` are cross-origin windows it cannot read or script, and Moodle's cookies and storage are out of its reach. No `allow-top-navigation` and no `allow-modals` either. What it can do is post messages, and the two relays on the page take only the ones their contracts describe (DEC-80-01, DEC-80-03) | `player_iframe::sandbox_tokens()`; `js/scorm_bridge_relay.js` |
| 9 | Status-only commit recorded as a real 0 | Mobile sends a status update with no score | `scoreraw` is nullable; omitting it skips `cmi.core.score.raw`, so `ingest()` no-ops instead of persisting a 0-score attempt (DEC-34-01 / B6) | `save_track.php:60-66,121-129`; no-op guard `classes/local/track.php:79-82` |
| 10 | Package file opened top-level, outside the iframe | Learner (or a link inside the package) opens a `content/` file URL directly | Every package file a browser can open as a document and run script in (HTML, XHTML, SVG, XML) is sent with a `Content-Security-Policy` whose `sandbox` directive gives the document the same opaque origin it has in the frame, through `pluginfile.php` and `tokenpluginfile.php` alike: its script runs without the viewer's Moodle session. **Residual:** the file key in the URL, below | `player_iframe::content_headers()`; `exelearning_pluginfile()` in `lib.php` |

### Residual risk

The package frame carries `allow-scripts` without `allow-same-origin`, so a hostile package
is contained (threat 8), and a package document opened by its own URL is sandboxed by its
response header (threat 10). What is left:

- **The file key.** An opaque frame sends no cookies, so its files are served through
  `tokenpluginfile.php` with the viewer's `core_files` key in the URL. That key is not
  tied to the activity: with it, script in the package can fetch any file its viewer may
  read through `tokenpluginfile.php`, which answers every origin
  (`Access-Control-Allow-Origin: *`). The content security policy narrows the ways the
  key can leave the page (the strict profile loads nothing from other hosts), but the
  frame can still navigate itself or open a pop-up, so the key has to be taken as known
  to the package. Who may upload a package (`mod/exelearning:addinstance`,
  `moodle/course:manageactivities`, both `RISK_XSS`) is still the boundary for this.
- **The key's limits reach the learner.** It is bound to the IP address the page was
  loaded from and expires between one and two hours later: a learner whose address
  changes, or who leaves the activity open for longer, loses the package's files (images,
  further pages) until the Moodle page is reloaded. A guest, and a visitor who is not
  logged in on a front-page activity, has no key at all and sees the "blocked" notice.
- **The score** is what the learner's browser says it is (threat 1).

A token of the plugin's own, good for one activity and one viewer, on an endpoint of the
plugin, would remove the first two.

The sandbox also grants `allow-downloads`, in both iframe modes
(`player_iframe::sandbox_tokens()`) and in the CSP `sandbox` directive sent with every
package document (`player_iframe::content_security_policy()`) and editor preview document
(`preview\serving::csp_header()`); a CSP sandbox applies to the document itself, so it
must allow downloads too. Without it the browser silently drops every download the frame
starts: `<a download>` links and the download-source-file iDevice's "Download .elpx"
button, which rebuilds the package in the browser (exelearning/exelearning#2488). The
token is acceptable in the opaque-origin (secure) frame: it only hands a file to the
browser's download UI, gives the package no access to the parent page or to Moodle's
cookies and storage, and browsers still gate a sandboxed frame's downloads on user
activation. Both CSPs also allow `worker-src 'self' blob:`. Otherwise that button's
fflate compression cannot start its workers, and in packages exported before
exelearning/exelearning#2489 it hangs at "Processing... 100%".

## What is, and is not, tech debt

The SCORM 1.2 `window.API` shim in `view.php` is **not** considered tech debt: it is
the deliberate compatibility surface (DEC-0-03) that lets an unmodified web export
report scores, and since DEC-122-01 retired the xAPI channel it is the only browser
channel there is (`tracking-architecture.md`).

The tech debt is the **serve-time HTML injection** into the extracted package:
`\mod_exelearning\local\scorm\scorm_injector::inject()`
and `\mod_exelearning\local\scorm\idevice_patch::patch()` (DEC-71-01), both applied by
`package_manager` at extraction. The former teacher-mode hider is gone: `view.php` now
appends the package's own `?exe-teacher=1` parameter instead. Those rewrite the package's
own HTML/JS and are tracked for upstream resolution by **DEC-34-02**
(serve-time transform) and **DEC-36-01** (plugin-side vs eXeLearning-upstream injections)
— `research/decisiones/adr/DEC-34-02-transformacion-en-servido.md` and
`research/decisiones/adr/DEC-36-01-inyecciones-scorm-teacher-mode-plugin-vs-upstream.md`.

## Observability events (DEC-68-01)

`track::ingest()` emits two **once-per-attempt** lifecycle events (it does **not** emit a
per-commit event — the shim autocommits ~every 500 ms, which is why **DEC-26-03** rejected
one):

- `\mod_exelearning\event\attempt_started` — on the commit that first creates the attempt.
- `\mod_exelearning\event\attempt_completed` — on the commit that first moves the attempt
  into a terminal status (`passed` / `failed` / `completed`); carries the server-recomputed
  overall `score` and the `status` in `other`.

Both fire from the single shared pipeline, so the web (`track.php`) and mobile (`save_track`,
DEC-26-02) paths produce the same signal. Preview, no-op (status-only) and over-cap commits
emit nothing. See `research/decisiones/adr/DEC-68-01-eventos-ciclo-de-vida-intento.md`.

## See also

- `docs/scorm-shim-current-flow.md` — shim internals and the endpoint step list.
- `docs/tracking-architecture.md` — the single-channel architecture (DEC-122-01).
- `docs/ELPX_PACKAGE.md` — how gradable iDevices are detected from the package.
- `docs/GRADEBOOK.md` — how detected iDevices become grade items and columns.
