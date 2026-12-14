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
 eXeLearning iDevice JS (pipwerks SCORM 1.2)         [inside same-origin iframe]
        │  LMSSetValue / LMSCommit / LMSFinish
        ▼
 window.API shim          view.php:380-537   (inline JS in the parent window)
        │  buffers CMI pairs; on cmi.suspend_data, resolves each scored iDevice
        │  to its stable objectid by reading the iframe DOM (DEC-5-01)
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

- **One attempt per session token.** The shim stamps every auto-commit of a page
  view with a `session` token. `resolve_attempt_number()` reuses the attempt for a
  known token, else allocates `MAX(attempt)+1` (`classes/local/attempts.php:182-206`).
  `view.php` mints a new token (`random_string(20)`) unless the visit continues the
  learner's unfinished attempt, in which case it hands that attempt's token back
  (see [Resuming](#resuming-dec-193-01)).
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

## Resuming (DEC-193-01)

`exelearning_resume` holds one row per learner and activity
(`classes/local/resume.php`). It keeps two independent things, both for learners
with `mod/exelearning:savetrack` in grading mode; a preview and the guest account
never read or write it.

- **The package page.** The tracker reports the iframe's package-relative path on
  every iframe `load` (`reportLocation()` in `js/scorm_tracker.js`); `track.php`
  stores it only when it names one of the package's own pages (`index.html` or a
  page under `html/`) that exists at the current revision. That keeps out a
  traversal, an absolute URL and any other HTML file of the package (an attached
  resource, an iDevice template), which would reopen without the package menu. The
  next visit opens the iframe on that page, also when the activity is not graded. A gradebook
  deep link (`idevice` parameter) still lands on the front page, and a page removed
  by a package update falls back to it. The tracker is told the page the server
  remembers, so it reports the page a visit opens on when that is another one, and it
  sends a position the server did not take again while the learner stays on the page.
- **The unfinished attempt.** Inside the ingest lock, `track::ingest()` saves what
  the attempt left behind: the last `cmi.suspend_data` and the attempt's results by
  objectid. `resume::open_attempt()` offers them to the next visit while the attempt
  is the learner's latest, is **not finished**, and the activity still serves the
  package the state was produced on. The package is named by the content hash of its
  stored file, not by the activity's revision, which also moves when the settings are
  saved again or the runtime is refreshed with the same package. An attempt is finished when its
  status is final (`passed`, `failed`, `completed`) **and** every non-deleted
  gradable iDevice has a row in it. Both are needed because the package decides its
  status from the pages opened so far, so a multi-page package reports a final
  status after its first page. A finished attempt is never reopened, so a completed
  result cannot be lowered by a later visit. Finishing is recorded by the commit
  that finishes the attempt, which drops the package's state: it is not worked out
  again on a later visit, when the teacher may have added a gradable iDevice.

A visit that continues an attempt gets its session token, so commits land on the
same attempt and are not charged against `maxattempt`. The tracker starts with the
stored `cmi.suspend_data` and `cmi.core.lesson_status` in its buffer, which is what
the package runtime reads in `LMSInitialize` to restore its own results, and with
the stored results banked by objectid: they travel in the next commit (the overall
is recomputed from the full map) and act as seeds, so a restored iDevice counts as
answered again only when its score changes. The map is also what makes a legacy
payload safe to hand back: it names page-local slots, and the map says which iDevice
owns each entry. An attempt whose results are not known by objectid is not resumed.
Neither is one whose package was replaced or edited since: those slots may belong to
other iDevices in the new package, so that visit starts a new attempt. Every commit
names the package its viewer runs, and the state it leaves is stored under that name:
a viewer left open while the package is replaced cannot make the attempt resumable
on the new one.

Sharing the token means two viewers can be open on the same attempt, each started
with the results known when it loaded. `resume::with_held_scores()` therefore adds
to every commit the results the attempt already holds: the commit's own value stands
for an iDevice answered in its visit, the held one for any other. Without it the
viewer that loaded first would drop from the overall score what the other recorded
since. A viewer names every iDevice answered in it with each commit, so one left open
sends its earlier answers again: each answer travels with the time it was given
(`answeredat`, the browser's clock), and the held result stands when it is the later
one. Neither viewer's `cmi.suspend_data` knows what the other recorded, so the
payload stored can be behind the results. The tracker therefore ignores, for a
result the server holds, whatever the package writes before the learner touches the
page: that is the package restoring its payload, not an answer. A commit from a
viewer left open on an earlier attempt does not replace the latest attempt's state. Storing the state is an extra: if it fails, the commit is
recorded and graded as usual and a developer notice says why the attempt will not
be continued.

The learner sees a notice ("You are continuing attempt N") because the package draws
its activities unanswered again: iDevices do not redraw earlier answers, only the
results are kept. While attempts remain, the notice links to **Start a new
attempt**, a sesskey-protected action that drops the stored state (the attempt and
its results stay), remembers the attempt as given up, so a viewer still open on it
cannot make it resumable again, and redirects to the clean viewer URL. The action itself refuses
a learner with no attempts left, who could not start another.

Deleting an attempt in the attempts report (`attempts::delete_attempt()`) does clean
up here, under the learner's tracking lock: the state and the given-up marker of that
attempt go (the number of a deleted attempt is given out again, and its next holder
must not be taken for the attempt given up), the remembered page stays, and the
attempt's session tokens are revoked (`revokedtokens`: the latest 20 are listed and
every one is counted). A viewer still open on the deleted attempt would otherwise
record it again, under a new number, with everything it holds; its commits are refused
with `attemptdeleted` instead, and a fresh viewer starts a new attempt as usual. The
token `view.php` issues ends with the number of tokens revoked for the learner so far,
so the list rolling over does not make an old token valid again: a token that holds no
attempt and was issued before a revocation no longer listed is refused too, and a
reload gives its viewer a new one. Tokens without that number (viewers opened before
it existed, web service clients) are checked against the list only. Giving up an
attempt and every write to the row take the same lock, so the location and score
requests never both create it. A commit that cannot take the lock within its wait
records nothing and is answered `locktimeout` (HTTP 503 with `Retry-After`, or a
`save_track` warning): the viewer keeps the commit and sends it again.
The row is user data and follows the attempts through privacy export/deletion,
backup/restore (without the revoked tokens, which name sessions of this site), course
reset and instance deletion ([PRIVACY_BACKUP_FILES](PRIVACY_BACKUP_FILES.md)).

The viewer reports the page in its own request, one at a time so an older page never
arrives after a newer one. The answer says what became of it (`location`: `stored`,
`invalid` when it is not a page of the package, `ignored` for a preview or the
guest); anything else, including a Moodle error answered with HTTP 200, is sent again
a few times while the learner stays on that page. The times of answers come from the
learner's device, so none is taken as later than the server's own clock.

Requests carry no order the server could check. Each iDevice result is kept by its
`answeredat`, but the rest of a commit (the attempt's status, its CMI data, the
resume state) is the last one processed, and activity completion follows that status.
A commit processed after a newer one of the same viewer (an aborted request the server
still ran, a save overtaken by the beacon sent on leaving) puts those back: measured, a
passed attempt went back to `incomplete` with the older `cmi.suspend_data`, while its
grade stayed at the newer results. A page report likewise.

Two viewers on the same attempt do the same without any delay. A commit from the
viewer loaded earlier, processed after the other one finished the attempt, puts back
its status and its resume state: measured, activity completion went from 1 to 0 while
the grades stayed, until the learner finished the attempt again. When every page load
had an attempt of its own this could not happen, so the case comes with continuing
attempts; DEC-193-01 accepts it as a known limitation.

Making the server refuse such a commit needs a viewer id and a sequence number on every
request, checked under the learner's lock, with separate sequences for results and for
the page report. Across viewers it also needs a revision of the attempt that each viewer
sends back, so that one working from an older state cannot replace the status or the
resume state another one wrote since. The numbers must come from the trusted page that
sends the request, never from the package. This is left for its own change.

The `save_track` web service (mobile app) is unchanged: it keeps the session token
its caller sends.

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
| 8 | Malicious package navigates parent / spams modals | iDevice JS tries `top.location` / `alert()` | **Not enforceable.** The `sandbox` omits `allow-top-navigation` and `allow-modals`, but it also grants `allow-same-origin` next to `allow-scripts`, so package JS can reach `parent`/`top` (same origin, unsandboxed realm) and call `parent.alert()`, set `parent.location`, or rewrite the Moodle page. The omissions only stop the naive in-frame calls. Accepted residual risk; the real fix is a separate origin (RIE-001, see below) | `view.php:388-412`; rationale `research/analisis/notas/AN-008-iframe-vs-scorm-player.md:116-153` |
| 9 | Status-only commit recorded as a real 0 | Mobile sends a status update with no score | `scoreraw` is nullable; omitting it skips `cmi.core.score.raw`, so `ingest()` no-ops instead of persisting a 0-score attempt (DEC-34-01 / B6) | `save_track.php:60-66,121-129`; no-op guard `classes/local/track.php:79-82` |
| 10 | Package HTML opened top-level, outside the iframe | Learner (or a link inside the package) opens a `content/` file URL directly | **None at serve time.** `exelearning_pluginfile()` serves the `content` area to anyone with `mod/exelearning:view` as a same-origin document with no sandbox and no CSP (SVG inline too), so the iframe sandbox does not apply. Package JS then runs with the viewer's full Moodle session. Today's only control is **who can upload**: `mod/exelearning:addinstance` and `moodle/course:manageactivities` carry `RISK_XSS`, the same trust model as `mod_scorm`/`mod_resource`. The real fix is serving `content/` from a separate origin (RIE-001 / DEC-0-16) | `lib.php:522-580`; `db/access.php:38-46` |

### Residual risk

The iframe carries both `allow-scripts` and `allow-same-origin`, which Chrome flags as
escapable. This is accepted **knowingly**: the SCORM bridge is 100% same-origin (the
parent reads `iframe.contentDocument` for the objectid map, the child walks
`window.parent.API`), so removing `allow-same-origin` would break tracking. The same
flag means the sandbox does not contain a hostile package (threat 8), and a `content/`
file opened top-level has no sandbox at all (threat 10); until RIE-001 lands, the upload capability
is the boundary. Cross-component XSS hardening
(dedicated origin / `Permissions-Policy` / CSP, dropping
`allow-popups-to-escape-sandbox`) is roadmapped as **RIE-001** / **DEC-0-16** — see
`research/analisis/notas/AN-008-iframe-vs-scorm-player.md:124-153`.

The sandbox also grants `allow-downloads`. Without it the browser silently drops
every download the frame starts: `<a download>` links and the download-source-file
iDevice's "Download .elpx" button, which rebuilds the package in the browser
(exelearning/exelearning#2488). It adds nothing to threat 8, because same-origin package
script can already start a download through the parent. Any future CSP for the
`content` area (DEC-0-16 M3) must also allow `worker-src 'self' blob:`. Otherwise that
button's fflate compression cannot start its workers, and in packages exported before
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
