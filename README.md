# eXeLearning for Moodle

[![Moodle Plugin CI](https://github.com/exelearning/moodle-mod_exelearning/actions/workflows/ci.yml/badge.svg)](https://github.com/exelearning/moodle-mod_exelearning/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/exelearning/moodle-mod_exelearning/graph/badge.svg)](https://codecov.io/gh/exelearning/moodle-mod_exelearning)

<a href="https://moodle-playground.com/?blueprint-url=https://raw.githubusercontent.com/exelearning/moodle-mod_exelearning/main/blueprint.json"><img src="https://raw.githubusercontent.com/ateeducacion/action-moodle-playground-pr-preview/refs/heads/main/assets/playground-preview-button.svg" alt="Preview in Moodle Playground" width="224"></a>

> ℹ️ The eXeLearning editor is fetched from the shared release and unpacked into the plugin when the playground boots, so the first load may take a few extra seconds. ELPX upload, viewer and preview work normally.

> **Activity-type Moodle module to create, edit and grade eXeLearning packages
> (`.elpx`) directly in Moodle, preserving eXeLearning's native navigation and
> supporting multiple gradebook items per activity.**

> **For teachers and administrators:** see the [User Guide](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/USER_GUIDE.md)
> for step-by-step instructions on adding, editing and grading eXeLearning
> activities, plus site-administration and troubleshooting notes.

Activity-type module to embed eXeLearning v4 packages (`.elpx`) inside Moodle while
**preserving the package's native sidebar navigation** and **recording one or more
gradable items per activity** in the Moodle gradebook (e.g. a single activity with
two quizzes registers two independent gradebook columns).

This plugin merges the best of two siblings:

* [`mod_exeweb`](https://github.com/ateeducacion/mod_exeweb) — read-only viewer that
  keeps eXeLearning's native sidebar but does not grade.
* [`mod_exescorm`](https://github.com/ateeducacion/mod_exescorm) — SCORM player with
  eXeLearning extensions; grades into a single aggregated column.

`mod_exelearning` keeps the native sidebar AND splits the grade into independent
columns per iDevice. Click the **Preview in Moodle Playground** badge above to try
it without installing anything.

## Compatibility

This plugin targets every supported Moodle release from **Moodle 4.5 LTS** (the
minimum required, see `version.php`: `$plugin->requires = 2024100700`) up to the
latest Moodle 5.x stable.

| Moodle branch         | Status                                    |
| --------------------- | ----------------------------------------- |
| 4.5.x (LTS)           | Supported (minimum required version)      |
| 5.0.x                 | Supported · default reference image       |
| 5.1.x                 | Supported                                 |
| 5.2.x                 | Supported · covered by CI                 |
| 5.3.x (LTS)           | Supported · latest stable · covered by CI |

Older Moodle releases (3.x, 4.0–4.4) are **not** supported because the plugin
relies on the multi-grade-item API (`get_grade_item_names` and the
`itemnumber_mapping` interface) that was finalised in Moodle 4.5 LTS. The plugin is expected to keep
working with newer Moodle releases as they appear; if you find an incompatibility
please open an issue at <https://github.com/exelearning/exelearning/issues> (label `moodle`).

### Requirements

* **Moodle**: 4.5 or later (see table above).
* **PHP**: 8.1+ (whatever Moodle 4.5+ requires).
* **Database**: any database supported by the Moodle release in use.
* **Browser**: any modern, evergreen browser with JavaScript enabled.

## Quick test (no install)

The fastest way to try this plugin is **Moodle Playground**. Click the badge at
the top of this README and you'll get a fresh Moodle in your browser with:

* `mod_exelearning` installed.
* A demo course `EXEDEMO` (_Demo eXeLearning · ejemplo de uso_).
* Teacher account `teacher_demo / Demo!2026`.
* Two enrolled students `alumno1`, `alumno2 / Demo!2026`.
* An activity preloaded with `actividad-evaluable.elpx` (2 gradable iDevices:
  `trueorfalse` + `guess`).

Nothing to install locally; everything runs in the browser via WebAssembly.

## Installation

> **Important:** Install from a [release ZIP](https://github.com/exelearning/moodle-mod_exelearning/releases).
> Every official release bundles the embedded eXeLearning editor pre-built under
> `dist/static/` — it is the only editor the plugin uses, and it cannot be
> installed or updated separately: updating the editor means updating the plugin.
> A source checkout (git clone or "Download ZIP" of the repository) does **not**
> contain the editor; embedded editing stays disabled until you build it with
> `make build-editor` (see [DEVELOPMENT.md](DEVELOPMENT.md)).

### Installing via uploaded ZIP file

1. Download the latest ZIP from
   [Releases](https://github.com/exelearning/moodle-mod_exelearning/releases).
2. Log in to your Moodle site as an admin and go to _Site administration >
   Plugins > Install plugins_.
3. Upload the ZIP file with the plugin code. You should only be prompted to add
   extra details if your plugin type is not automatically detected.
4. Check the plugin validation report and finish the installation.

### Installing manually

1. Download and extract the latest ZIP from
   [Releases](https://github.com/exelearning/moodle-mod_exelearning/releases).
2. Place the extracted contents in `{your/moodle/dirroot}/mod/exelearning`.
3. Log in to your Moodle site as an admin and go to _Site administration >
   Notifications_ to complete the installation.

Alternatively, you can run

    $ php admin/cli/upgrade.php

to complete the installation from the command line.

## Local development environment (Docker)

A `docker-compose.yml` is provided to spin up a self-contained test environment
based on `erseco/alpine-moodle:v5.0.11` + MariaDB:

```bash
cp .env.dist .env             # first time only
docker compose up -d          # start Moodle + MariaDB
docker compose logs -f moodle # follow the install/seed progress
```

Once the install finishes (~1 minute), `POST_CONFIGURE_COMMANDS` automatically
runs `scripts/setup_demo.php`, which seeds the same content as the playground
badge above:

```
=== mod_exelearning · setup_demo ===
  · Categoría creada: Demo eXeLearning (id=2)
  · Curso creado: EXEDEMO (id=2)
  · Profesor:    teacher_demo / Demo!2026
  · Estudiantes: alumno1, alumno2 / Demo!2026
  · Actividad creada: Actividad evaluable (demo) (cmid=2, instance=1)
```

Moodle is then reachable at <http://localhost> with admin `user / 1234` (override
via `.env`).

To regenerate the demo without reinstalling Moodle:

    $ docker compose exec moodle php /var/www/html/mod/exelearning/scripts/setup_demo.php

To tear down keeping data: `docker compose down`. To wipe everything:
`docker compose down -v`.

## Configuration

Go to:

    {your/moodle/dirroot}/admin/settings.php?section=modsettingexelearning

All settings live on a single admin page (see
[DEC-0-09](./research/decisiones/adr/DEC-0-09-solo-editor-embebido.md) for the
rationale of dropping the eXeLearning Online integration — only the embedded
editor remains):

* **Embedded editor**: a single site-wide switch. Disabling it turns the plugin
  into a pure `.elpx` player — uploads and playback keep working, but the
  "Edit with eXeLearning" button is hidden and the editor endpoints refuse
  requests.
* **Styles**: upload eXeLearning style packages (`.zip`), list and
  enable/disable the uploaded and built-in styles, and optionally block users
  from importing styles bundled inside an `.elpx` — all on this page.
* **Package iframe security mode** (`iframemode`, default **Secure**): in _Secure_
  mode the eXeLearning package runs in a sandboxed, **opaque-origin** iframe so its
  JavaScript cannot read or modify the surrounding Moodle page, its cookies or the
  session; SCORM scoring is relayed to Moodle over a validated `postMessage` bridge,
  and the package is served via `tokenpluginfile.php` so its assets load without the
  session cookie (which an opaque iframe never sends). The package only receives a
  read-only file token — never the `sesskey` — so Secure is strictly safer than
  Legacy. _Legacy_ keeps the previous same-origin behaviour as an opt-in fallback.
  Secure mode is **never silently downgraded**: where it cannot render (e.g. a host
  whose service worker can't serve an opaque iframe, such as a PHP-WASM playground), a
  "blocked by security configuration" notice is shown instead of falling back to
  Legacy. See
  [DEC-80-01](./research/decisiones/adr/DEC-80-01-bridge-scorm-postmessage-origen-opaco.md)
  and [DEC-80-02](./research/decisiones/adr/DEC-80-02-iframe-seguro-tokenpluginfile.md).

### External embeds (YouTube/Vimeo/PDF) in Secure mode

The opaque-origin sandbox also blanks **embedded YouTube/Vimeo players and PDFs** (the
sandbox flag propagates to the nested player iframe, and browsers block their PDF viewer
without `allow-same-origin`). So that authors can still use external media in Secure mode
**without a separate subdomain**, those embeds are **promoted to the Moodle page and
rendered inline**: a shim baked into the package (`js/exe_embed_shim.js`, self-activating
only in the opaque origin) replaces each whitelisted-video / `.pdf` iframe with a
placeholder and reports its geometry to the parent; a relay on the activity page
(`js/exe_embed_relay.js`) validates + rebuilds the canonical URL and overlays the real
player exactly over the placeholder. Local package PDFs always render; any `https` `.pdf`
renders; a same-origin `.pdf` must belong to the package (served as `application/pdf`).
This is independent of, and does not affect, the SCORM bridge. See
[DEC-80-03](./research/decisiones/adr/DEC-80-03-embeds-externos-promote-to-parent.md).

The mechanism has unit tests (`npm run test:js` — Vitest, incl. a SCORM-coexistence
guard) and a cross-browser end-to-end test in Firefox (`npm run test:e2e:embed` —
Playwright, loads the real shim/relay against an opaque-origin harness).

## The embedded editor is a release artifact

The editor has exactly one source: the pre-built copy shipped inside the release
ZIP at `dist/static/`
([DEC-106-01](./research/decisiones/adr/DEC-106-01-editor-empaquetado-solo-en-release.md)).
There is nothing to install, update or repair at runtime — the plugin never
downloads editor code after installation, so everything it serves is part of the
reviewed release package, and a given plugin version always ships one known
editor build (pinned to the matching editor tag,
[DEC-78-01](./research/decisiones/adr/DEC-78-01-fijar-editor-tag-en-release.md)).

Administrators cannot update the editor independently: updating the editor means
installing the next plugin release. When the bundle is absent (a source checkout)
or invalid, the plugin degrades cleanly — the "Edit with eXeLearning" button is
not offered and the editor endpoints answer 404. A leftover
`moodledata/mod_exelearning/embedded_editor/` directory from older plugin
versions is obsolete and ignored; it can be deleted manually at any time.

The bundle is served only through `editor/static.php` (login and
`moodle/course:manageactivities`), which never serves the editor's entry page:
opened on its own, `index.html` fetches and opens any package named in its
`?url=` query, on the Moodle origin. **Installation requirement: deny direct web
access to `dist/`.** The shipped `dist/.htaccess` does this on Apache when
`.htaccess` files are honoured (`AllowOverride`); nginx needs
`location ^~ /mod/exelearning/dist/ { deny all; }` in the server block (prefix
the path with Moodle's directory when it is not at the web root). The local
Docker stack includes that rule; the release ZIP cannot configure your server.

Check it after every installation, upgrade or web-server change, against each
public hostname. The first request must print `200` (otherwise the URL is wrong
and the rest proves nothing); the other two must print `403` or `404` (`200`
means the bundle is exposed; a redirect or `5xx` is not a pass). From a source
checkout, `bash scripts/check-editor-http.sh <Moodle URL>` runs the same three
requests. Then confirm a teacher can still open and save in the editor.

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://your-moodle.example/moodle/mod/exelearning/pix/icon.svg
curl -s -o /dev/null -w '%{http_code}\n' https://your-moodle.example/moodle/mod/exelearning/dist/static/index.html
curl -s -o /dev/null -w '%{http_code}\n' https://your-moodle.example/moodle/mod/exelearning/dist/static/app/app.js
```


## Gradebook behaviour

When a teacher uploads a `.elpx`, the plugin extracts the package and detects
gradable iDevices from `content.xml`. The default gradebook model is **per-iDevice
only**: one visible column per detected gradable iDevice (`itemnumber=1..N`) and
**no overall column** — the two models are symmetric, with no hidden overall stub
([DEC-25-01](./research/decisiones/adr/DEC-25-01-sin-columna-overall-en-peritem.md)).
Pass-grade completion targets a registered gradable item directly (Moodle's
completion-by-grade). The teacher can switch the activity to **overall only** when a
single aggregated grade is preferred (SCORM-style). The former "both" mode was
removed in [DEC-0-08](./research/decisiones/adr/DEC-0-08-grade-aggregation-y-feedback.md)
to avoid double-counting and gradebook complexity. See
[docs/GRADEBOOK.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/GRADEBOOK.md) for the full model.

Each submission is stored as an **attempt** (see
[DEC-0-07](./research/decisiones/adr/DEC-0-07-gestion-intentos.md)); the
gradebook value is the configured aggregation (highest / average / first / last
/ lowest). You can cap the number of attempts, let students review their past
attempts, and delete attempts from the teacher report (the grade is
recalculated). Completion can require a passing grade (SCORM-style, see
[DEC-0-10](./research/decisiones/adr/DEC-0-10-finalizacion-estilo-scorm.md)).

Grading runtime uses a SCORM 1.2 bridge whose isolation depends on the **package
iframe security mode**
([DEC-80-01](./research/decisiones/adr/DEC-80-01-bridge-scorm-postmessage-origen-opaco.md)).
In the default **Secure** mode the package runs in an opaque-origin sandboxed iframe
served via `tokenpluginfile.php` (so its assets load without the session cookie): a
`window.API` shim lives _inside_ the iframe and posts buffered scores to the Moodle page
over a validated `postMessage` channel; the page (which holds the `sesskey`) forwards
them to `track.php`, which calls Moodle's `grade_update()`. In **Legacy** mode the shim
is installed by `view.php` in the same-origin parent and the iDevice's bundled pipwerks
wrapper reaches it directly. See
[DEC-80-02](./research/decisiones/adr/DEC-80-02-iframe-seguro-tokenpluginfile.md) for the
secure serving + CSP hardening. xAPI support via `core_xapi` is on the roadmap.
That bridge, plus the mobile web service below, is the whole tracking surface: an
xAPI ingestion channel shipped in v4.0.2 and was removed again in
[DEC-122-01](./research/decisiones/adr/DEC-122-01-retirada-canal-ingesta-xapi.md).

## Web services (Mobile API)

The plugin exposes external functions for the official Moodle App and other
external clients, all registered under `MOODLE_OFFICIAL_MOBILE_SERVICE` and
enforcing context, login and capabilities in code
([DEC-26-02](./research/decisiones/adr/DEC-26-02-mobile-external-api.md)):

| Function | Type | Capability | Purpose |
|---|---|---|---|
| `mod_exelearning_get_exelearnings_by_courses` | read | `mod/exelearning:view` | List instances in courses (warnings for inaccessible ones; `packageurl` only for teachers). |
| `mod_exelearning_view_exelearning` | write | `mod/exelearning:view` | Log a view (event + completion). |
| `mod_exelearning_get_exelearning_access_information` | read | — | The user's `can*` capability flags. |
| `mod_exelearning_get_user_attempts` | read | `mod/exelearning:view` (own); `:viewreport` (others) | A user's attempts. |
| `mod_exelearning_get_user_grades` | read | `mod/exelearning:view` (own); `:viewreport` (others) | A user's per-iDevice grades. |
| `mod_exelearning_save_track` | write | `mod/exelearning:savetrack` | Submit per-iDevice scores for the current user. |

**Limits / security.** `save_track` reuses the same server-side pipeline as
`track.php`: scores are routed by stable iDevice `objectid` (unknown objectids are
ignored), the overall grade is recomputed server-side from the per-iDevice scores
(the client overall is never trusted), scores are clamped to the grade range and the
attempt cap is enforced. Tracking is SCORM 1.2 (score per iDevice + overall). The
navigable package content itself is served via `pluginfile`, not through a web
service.

## Roadmap

See `research/decisiones/adr/` for the full set of ADRs. Highlights:

* [DEC-0-03](./research/decisiones/adr/DEC-0-03-estandar-tracking-y-multi-grade-items.md) — tracking standard and multi-grade-items (SCORM 1.2).
* [DEC-122-01](./research/decisiones/adr/DEC-122-01-retirada-canal-ingesta-xapi.md) — removal of the xAPI ingestion channel (done).
* [DEC-0-06](./research/decisiones/adr/DEC-0-06-modos-preview-grading.md) — preview vs grading modes (done).
* [DEC-0-07](./research/decisiones/adr/DEC-0-07-gestion-intentos.md) — multi-attempt support (done).
* [DEC-0-08](./research/decisiones/adr/DEC-0-08-grade-aggregation-y-feedback.md) — overall vs per-iDevice grade aggregation (done).
* [DEC-0-09](./research/decisiones/adr/DEC-0-09-solo-editor-embebido.md) — embedded editor only, no eXeLearning Online (done).
* [DEC-0-10](./research/decisiones/adr/DEC-0-10-finalizacion-estilo-scorm.md) — SCORM-style completion by passing grade (done).

## Technical documentation

Developer/administrator reference docs live under [`docs/`](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/):

| Document | Scope |
|---|---|
| [ARCHITECTURE.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/ARCHITECTURE.md) | Responsibility map and request flows. |
| [EXTERNAL_SERVICES.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/EXTERNAL_SERVICES.md) | Web-service contract (`classes/external` ↔ `db/services.php`). |
| [GRADEBOOK.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/GRADEBOOK.md) | Multi-item gradebook model (OVERALL vs PER-ITEM). |
| [TRACKING.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/TRACKING.md) | End-to-end tracking pipeline + security model. |
| [ELPX_PACKAGE.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/ELPX_PACKAGE.md) | `.elpx` parsing, iDevice detection and XML hardening. |
| [EMBEDDED_EDITOR.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/EMBEDDED_EDITOR.md) | Embedded editor source/lifecycle and `postMessage` bridge. |
| [PRIVACY_BACKUP_FILES.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/PRIVACY_BACKUP_FILES.md) | Privacy, backup/restore and File API. |
| [RELEASE_CHECKLIST.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/RELEASE_CHECKLIST.md) | Objective STABLE release gate. |
| [AUDIT_FOLLOWUP.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/AUDIT_FOLLOWUP.md) | Reconciliation of the comparative report against current code. |
| [USER_GUIDE.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/USER_GUIDE.md) | Teacher/admin step-by-step guide. |
| [MIGRATION.md](https://github.com/exelearning/moodle-mod_exelearning/blob/main/docs/MIGRATION.md) | Migrating from mod_exeweb, mod_exescorm, SCORM and legacy `.elp`: what is kept, what is not. |

## Development

For development setup, build instructions, and contributing guidelines, see
[DEVELOPMENT.md](DEVELOPMENT.md). The full research history, including ADRs,
source fixtures and analysis notes, lives under
[`research/`](./research/).

## Support

Issue tracking for this plugin is centralized in the main
[`exelearning/exelearning`](https://github.com/exelearning/exelearning) repository.
Please [open new issues there](https://github.com/exelearning/exelearning/issues/new),
and browse [existing `moodle`-labeled issues](https://github.com/exelearning/exelearning/issues?q=is%3Aissue+label%3Amoodle)
before reporting a bug or requesting a feature.

## About

Copyright 2026:
ATE (Área de Tecnología Educativa) /
Centro Nacional de Desarrollo Curricular en Sistemas no Propietarios (CeDeC) /
INTEF (Instituto Nacional de Tecnologías Educativas y de Formación del
Profesorado).

### License

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should receive a copy of the GNU General Public License
along with this program.

### Third-party code

`thirdpartylibs.xml` declares every file the plugin ships that is not under
the plugin's own licence, third-party or not; the folders involved carry a
`readme_moodle.txt` documenting origin, modifications applied (none) and how
to update. The plugin carries exactly **one third-party library**, the
pipwerks wrapper; the other two entries are eXeLearning's own code.

| Location | Component | Licence |
|---|---|---|
| `assets/scorm/SCORM_API_wrapper.js` | Unmodified upstream [pipwerks SCORM wrapper](https://github.com/pipwerks/scorm-api-wrapper) (v1.1.20180906), as vendored by eXeLearning inside exported packages | MIT |
| `assets/scorm/SCOFunctions.js` | eXeLearning's own SCORM 1.2 runtime, written from the specification and assembled by the editor into every package it exports; vendored unmodified, with the commit it was built from and the digests of both runtime files pinned in `assets/scorm/SOURCE` | AGPL-3.0-or-later |
| `dist/static/` (release ZIP only) | The eXeLearning v4 editor itself, built from [`exelearning/exelearning`](https://github.com/exelearning/exelearning); declared in the ZIP's copy of `thirdpartylibs.xml` with its exact version | AGPL-3.0-or-later |

Everything else the plugin serves is its own code. `assets/scorm/SCOFunctions.js`
and `dist/static/` are **first-party eXeLearning code**, the same project and
licence as each other.

**Why AGPL code ships inside a GPLv3 plugin.** The editor and the SCORM runtime
are not third-party dependencies in the usual sense: they are the eXeLearning
application itself, developed and maintained by the same team as this plugin
(Cedec-INTEF and the collaborating regional administrations), with its own
public repository, release cycle and licence. Each release bundles them
unmodified, exactly as produced by the upstream build, so that editing works
right after installation without downloading anything.

Distributing the combination is explicitly permitted: section 13 of the GPLv3
grants permission to combine a GPLv3 work with an AGPLv3 work, and section 13 of
the AGPLv3 grants the mirror-image permission. Each part keeps its own licence —
the plugin code remains GPL-3.0-or-later and the bundled eXeLearning code
remains AGPL-3.0-or-later, the AGPL's network-interaction requirement included.
The editor's own dependencies and their licences are listed in
`dist/static/libs/LICENSES.md`.
