# Development

Developer notes for running the automated tests and the full CI validation
suite of `mod_exelearning` locally. The plugin is tested the same way the core
`mod_scorm` / `mod_h5pactivity` activities are: PHPUnit + Behat + the
`moodle-plugin-ci` linters.

The plugin must live at `mod/exelearning` inside a Moodle checkout (a
`moodle-plugin-ci` install does this for you, and the bundled Docker stack
mounts it there automatically).

## PHPUnit

### Quick start with Docker (recommended)

The easiest way to run the suite is the bundled Docker stack — no local PHP/DB
setup needed:

```bash
make upd      # start the moodle + db containers (first time)
make test     # run the whole plugin suite inside the container

# Target a single file or filter:
make test ARGS=mod/exelearning/tests/track_test.php
```

`make test` execs `scripts/phpunit-docker.sh` inside the `moodle` container. The
first run installs Moodle's dev dependencies and initialises the PHPUnit test
database (idempotent); later runs just execute the suite.

### Manual setup (inside a Moodle checkout)

Initialise the PHPUnit environment once (creates the test DB and configures the
test runner):

```bash
php admin/tool/phpunit/cli/init.php
```

Run only this plugin's tests:

```bash
# All tests in the plugin's test suite.
vendor/bin/phpunit --filter mod_exelearning

# A single test file.
vendor/bin/phpunit mod/exelearning/tests/lib_test.php
vendor/bin/phpunit mod/exelearning/tests/attempts_test.php
vendor/bin/phpunit mod/exelearning/tests/privacy/provider_test.php
```

Re-run `init.php` whenever `db/install.xml`, `version.php` or capabilities
change so the test database is rebuilt.

The tests rely on the data generator in `tests/generator/lib.php`, which builds
each instance from the real ELPX fixture
`research/fixtures/corpus/valid/small-export.elpx` (two gradable iDevices:
`trueorfalse` + `guess`).

## Code coverage

Coverage scope is declared in `tests/coverage.php` (the plugin's `classes/`
folder plus `lib.php`), so reports stay focused on testable logic. A coverage
driver (`xdebug` or `pcov`) must be enabled in the CLI PHP.

```bash
# Text summary for this plugin only.
make coverage
# or, equivalently, from the Moodle root:
vendor/bin/phpunit --coverage-text --filter mod_exelearning

# HTML report (browse coverage/index.html):
vendor/bin/phpunit --coverage-html coverage --filter mod_exelearning
```

CI enables xdebug on its designated PHP coverage matrix cell; the other cells use
`coverage: none`. Generate coverage locally with a driver enabled.

## Mutation testing

Coverage says which lines the tests execute, not whether a test would notice if
those lines were wrong. [Infection](https://infection.github.io/) answers that:
it makes small changes (*mutants*) to the plugin's PHP, such as `>` into `>=`,
`&&` into `||`, or a removed `return`, then reruns the tests that cover each
change. A mutant the tests catch is **killed**. A mutant they don't catch has
**escaped**, which points to a missing or weak assertion. It complements
coverage and is report-only: no MSI threshold gates CI.

### Running it

```bash
make upd && make test                 # once: initialises Moodle's PHPUnit environment
make test-mutation                    # the whole configured scope (slow, see below)
make test-mutation ARGS=classes/local/track.php
make test-mutation ARGS="classes/grades tests/grades_test.php"   # restrict the tests too
make test-mutation ARGS="'mod_exelearning\local\zip_utils::is_safe_path'"
```

`ARGS` goes to Infection unchanged: positional arguments are source files,
directories, `Class::method` selectors or test files. The first run installs
`pcov` in the container (as root) and downloads the pinned Infection PHAR to
`vendor/infection-<version>.phar`. The download is checked against the pinned
SHA-256 before it replaces anything, and the PHAR is checked again on every run.
The script stops early, with a message, when PHP is older than 8.3, no coverage
driver is loaded, or another mutation run holds the site (see *One thread*
below). Reports go to `build/infection/`:

| File | Content |
| --- | --- |
| `infection.html` | Browsable report with every mutant and its diff |
| `infection.log` | Escaped, timed-out and not-covered mutants with diffs |
| `summary.log`, `summary.json` | Counts and scores (machine-readable) |
| `infection.json` | Every mutant, machine-readable |
| `per-mutator.md` | Scores per mutation operator |

The container has no git, so for a run limited to what you changed, list the
files on the host:

```bash
make test-mutation ARGS="$(git diff --name-only main -- classes | tr '\n' ' ')"
```

Outside Docker, from any Moodle install whose PHPUnit is initialised and has
pcov or xdebug: `sh mod/exelearning/scripts/mutation-test.sh [infection args]`.
Infection 0.35 needs PHP 8.3 or later to run. That requirement applies only to
this development tool; the plugin still supports PHP 8.1.

### Scope and configuration

`infection.json5` mutates `classes/completion`, `classes/grades` and
`classes/local`: grading, completion, attempts and tracking, migration, and
package and ZIP handling (about 2,000 mutants). Moodle core, `vendor/`, the
bundled editor, admin UI adapters (`classes/admin`), `lib.php` and the tests
are outside the scope. In `classes/local`, the admin style uploads
(`styles_service.php`), the SCORM serve-time transforms (`scorm/`) and the
editor and URL helpers are excluded for now: they are the next files to add
once the current scope runs reliably. The scope differs from `tests/coverage.php`
on purpose: coverage measures all logic, while mutation testing starts where
a silent regression costs the most. If you change the scope, also update the
CI shards in `.github/workflows/mutation.yml`.

### How it fits Moodle

- **Plugin-only PHPUnit config.** Infection replaces the test suites in its
  PHPUnit configuration for every mutant, so the plugin can't be selected with
  `--testsuite`. `scripts/mutation-test.sh` has Moodle write the plugin's own
  configuration (`admin/tool/phpunit/cli/util.php --buildcomponentconfigs` →
  `phpunit.xml` in the plugin root, gitignored) and runs Infection on it with
  Moodle's PHPUnit (`../../vendor/bin/phpunit`), so the plugin must sit at
  `<moodle>/mod/exelearning` (Moodle 5.0 and earlier, as in Docker and CI).
- **Mutated code is really loaded.** Infection injects a mutant through a
  `file://` stream wrapper that substitutes the file when Moodle's class loader
  includes it. While that wrapper is active, `fread()` returns at most 8 KiB per
  call. Moodle's `zip_archive` reads a ZIP's central directory with a single
  call, so with the wrapper active every test that unpacks a real `.elpx`
  failed with core warnings, and the mutant counted as killed even when nothing
  was mutated. `scripts/infection-bootstrap.php` (the bootstrap of that
  configuration only) loads the mutated file once and then restores the native
  wrapper. With it, a run with an unmutated replacement passes, and mutants are
  killed by failing assertions, not by I/O warnings. The workaround reads a
  private property of Infection's interceptor, so it is tied to the pinned
  version: when `file://` is wrapped by anything else, or the native wrapper
  is not back afterwards, the bootstrap throws. PHPUnit then exits with an
  error, which Infection counts as a *killed* mutant, so a broken harness
  inflates the score instead of stopping the run; the `--noop` smoke check
  in CI is what turns it into a failure. Run it locally after changing the
  Infection version or the bootstrap:
  `make test-mutation ARGS="--noop classes/grades/grade_recalculator.php tests/grademodel_test.php tests/grades_test.php"`
  must report every mutant escaped (or timed out): none killed, errored or
  not covered.
- **The normal configuration is put back.** The script points the generated
  `phpunit.xml` at the mutation bootstrap only for the run, and restores the
  file Moodle wrote when the run ends, fails or is interrupted (a second
  Ctrl-C does not cut the restore short). Each copy is written whole to a
  temporary file and then moved into place. A run stops if the bootstrap could
  not be swapped in, and says where Moodle's file is if it could not be put
  back. No trap runs on `kill -9`: the next run rebuilds the file first, and
  the mutation bootstrap only loads Moodle's own when Infection is not running.
- **One thread.** Moodle has a single PHPUnit database and dataroot per site,
  and every test resets them, so parallel PHPUnit processes would corrupt each
  other's state. `threads` is 1; do not raise it with `--threads`. A mutation
  run and `make test` take the same lock (`build/phpunit.lock`), so either
  stops at once while the other holds the site. Every process a run starts
  keeps the lock, so it stays held until the last of them is gone, even one
  left behind when the script itself was killed. PHPUnit started by hand
  (`vendor/bin/phpunit`) does not take it. Parallelism comes from separate
  Moodle sites instead: CI splits the scope into shards that run as separate
  jobs.
- **Covering test methods only.** The script passes `--only-covering-test-cases`,
  so each mutant reruns only the test methods that cover it, not their whole
  test files.
- **Quiet tests.** Infection aborts its initial run on the first byte written to
  STDERR. Tests must not print diagnostics on success; put them in the
  assertion message instead.
- **Coverage attribution.** Infection only runs the tests that cover a mutated
  line, according to the initial run's coverage. Code that is executed only
  through helpers or the data generator is still attributed; code no test
  reaches is reported as *not covered*.

### CI

`.github/workflows/mutation.yml` runs on one cell of the CI matrix (Moodle 5.0,
PHP 8.3, PostgreSQL). It uses xdebug like the coverage job, because pcov does
not credit some executed lines and Infection skips mutants on lines it believes
are not covered; locally, pcov is faster but can report a few such mutants as
*not covered*.

A first, light job reads the diff before Moodle is installed and decides
which shards run:

- **Pull requests** that add or change lines in mutated files mutate only
  those lines (`--git-diff-lines` against the merge base with the base
  branch, so stacked and rebased branches only count their own commits). A
  renamed file counts as a new one. A pull request whose only source changes
  are deletions or excluded files, or that changes neither mutable code nor
  the mutation tooling, skips the job.
- **Smoke shard.** When a pull request changes the tooling (`infection.json5`,
  the scripts under `scripts/` or the workflow), and on every manual run, a
  `smoke` shard runs `--noop` over `grade_recalculator.php` with the two test
  files that cover it, which unpack real packages: every mutant must run and
  escape (timeouts allowed, as they depend on the runner), none detected,
  uncovered or skipped. This negative control keeps its reports in
  `build/infection-noop/`. Then the positive control: a real run of the same
  file must have a mutant killed by a failed assertion, not only by an error,
  which shows the tests run the mutated code. Before any of it, the first job
  runs `scripts/test-mutation-tooling.sh`, which checks the shard selection
  below against a scratch repository and the kill classification against
  outputs recorded in CI.
- **Manual dispatch** without paths mutates the whole scope in five parallel
  shards (grading, tracking, package, manifest, migration). The shards are
  defined in the first job; a file that `infection.json5` mutates and none of
  them names (a class added later) runs in an `other` shard, so a new class
  cannot silently drop out of a full run. Move it to a named shard when that
  one grows. A manual run with a space-separated list of paths runs only
  those. Each must be a path from the repository root, without `.` or `..`,
  that holds source `infection.json5` mutates: a path outside the scope, an
  excluded one or a test file fails the job instead of a run that mutates
  nothing and passes. There is no scheduled run: code
  only reaches `main` through pull requests, which are already mutated, so a
  full run is worth its cost only to take a new baseline.
- **Pull requests that only change tests** do not trigger the workflow. To see
  whether they kill the mutants they target, run it on their branch with the
  source files those tests cover, from the Actions tab or with
  `gh workflow run mutation.yml --ref <branch> -f paths="classes/grades/grade_sync.php"`.
  This needs the branch in this repository; for a fork, run
  `make test-mutation` locally on the same paths.

Escaped mutants show up as annotations. The job summary shows the metrics
table, with killed mutants split into those a failed assertion caught and the
rest, and the HTML, JSON and text reports are uploaded
as an `infection-report-<shard>` artifact. No score fails the job. Infection
failing, a failed smoke check or a missing report do. When a path or diff
filter selects code that no test executes, Infection writes no report and
exits successfully; the job reports that as a notice rather than a pass.

### Reading the results

| Metric | Meaning |
| --- | --- |
| Killed | A test failed with the mutant: the behaviour is checked. Infection also counts a test that errored (a `TypeError` from a mutated signature, for example); CI's summary reports the two apart, and only a failed assertion shows that a test checks the behaviour. Infection records no detection method, so the split reads PHPUnit's output (`scripts/infection-kills.jq`): a kill counts as an assertion kill only when PHPUnit reported a failure, and anything it does not recognise counts with the errors. It is a heuristic. |
| Escaped | Every covering test passed: a missing or weak assertion, or an equivalent mutant. |
| Not covered | No test executes the line. |
| Timed out | The covering tests exceeded the 120-second timeout: an infinite loop, or just too many slow tests. Counted as escaped (`timeoutsAsEscaped`), so check whether a test really fails. |
| Errors | The mutant crashed PHP (a fatal error, for example). Counted as detected. |
| MSI | Detected mutants / all mutants. |
| Covered-code MSI | Detected mutants / covered mutants: the quality of the existing assertions. |
| Mutation code coverage | Covered mutants / all mutants. |

To investigate an escaped mutant, open its diff in `infection.html` or
`infection.log` and ask what observable behaviour would change if the mutant
were the real code. If a user or the gradebook could see a difference, write
a test that asserts it: a boundary value, the error path, or the other branch.
If no observable behaviour changes (an equivalent mutant, such as a
redundant cast on a value that is already an int), leave it; don't add
assertions on internals just to kill it. Rerun the file with
`make test-mutation ARGS=<file>` to confirm.

### Cost and baseline

Measured locally (Docker Desktop on macOS, Moodle 5.0.7, PHP 8.3, pcov, one
thread) while other containers kept the host busy (load average 20 to 60), so
treat the times as upper bounds; CI figures will differ:

| Run | Mutants | Killed | Escaped | Not covered | Timed out | Covered-code MSI | Time |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `classes/grades` + `classes/completion` | 417 | 275 | 142 | 0 | 0 | 66% | 1 h 33 min |
| `grade_recalculator.php` + `completion_validator.php`, after their new tests | 79 | 64 | 15 | 0 | 0 | 81% | 9 min |
| `grade_sync.php` + `grade_item_manager.php`, before their new tests | 311 | 195 | 116 | 0 | 0 | 62.7% | 1 h 55 min |
| `grade_sync.php` + `grade_item_manager.php`, after their new tests | 311 | 216 | 95 | 0 | 0 | 69.5% | 1 h 12 min |
| Smoke check, `--noop` (CI `smoke` shard) | 54 | 0 | 53 | 0 | 1 | 0% | 23 min |
| Smoke check, real run | 53 | 38 | 15 | 0 | 0 | 71.7% | 5 min |

Each run starts with the plugin's whole suite under coverage (about 6 minutes
here), then spends roughly 2 to 15 seconds per mutant, depending on how many
tests cover the mutated line. Killed mutants stop at the first failing test,
so a `--noop` run, where every mutant escapes, is the slowest per mutant. One
more `grade_sync.php` mutant (the `exelearningid` filter on the existing rows)
is killed by a test tightened after the last run; that was checked by applying
the mutation by hand. Most of the rest are equivalent: defaults for columns
every instance row has (`?? 100`), redundant casts, the wording of a debugging
message, and filters that cannot change the result (`itemtype` and `courseid`
next to `itemmodule` and `iteminstance`). Two groups are real gaps, left for a
later pull request: the teacher warning when the gradable set changes under
existing attempts (`grade_sync::warn_if_stale()`), and the overall column's
sanitised name and pass grade in `grade_item_manager::update_item()`. The
remaining ones in `grade_recalculator.php` are equivalent as well, including a
`continue` that may become `break` because no later item would be published.
The other shards were not run in full locally; the whole scope has about 1,970
mutants, which is why CI splits it.

To raise the score gradually: review the escaped mutants of each file in the
pull request that touches it (CI already annotates them), cover the
*not covered* ones in grading and tracking first, and introduce
`minCoveredMsi` only once a few full manual runs show a stable figure, set
slightly below that figure so that it catches regressions.

## Behat

Initialise the Behat environment once:

```bash
php admin/tool/behat/cli/init.php
```

Run only this plugin's scenarios:

```bash
vendor/bin/behat --tags @mod_exelearning
```

The scenarios use Chrome via Selenium (they are tagged `@javascript`). Make
sure a Selenium server with Chrome is running, or pass the appropriate profile
(`--profile chrome`). Re-run `init.php` after adding or editing feature files so
Behat regenerates its step cache.

## moodle-plugin-ci (full CI suite)

CI runs the exact pipeline defined in `.github/workflows/ci.yml`. To reproduce
it locally, install [`moodle-plugin-ci`](https://moodlehq.github.io/moodle-plugin-ci/)
and run each step against the plugin:

```bash
moodle-plugin-ci phplint
moodle-plugin-ci phpmd
moodle-plugin-ci phpcs --max-warnings 0
moodle-plugin-ci phpdoc --max-warnings 0
moodle-plugin-ci validate
moodle-plugin-ci savepoints
moodle-plugin-ci mustache
moodle-plugin-ci grunt
moodle-plugin-ci phpunit --fail-on-warning
moodle-plugin-ci behat --profile chrome
```

`make phpmd` (or `composer phpmd`) runs the same `moodle-plugin-ci phpmd`
without a Moodle install: the first run installs moodle-plugin-ci under
`vendor/moodle-plugin-ci`.

Path exclusions for the linters live in:

- `.moodle-plugin-ci.yml` &mdash; `filter.notPaths` / `notNames` for
  phpcs/phpmd/phplint/phpdoc/phpcpd.
- `.phpcs.xml.dist` &mdash; the `moodle` ruleset with `dist/`, `research/`,
  `node_modules/`, `vendor/`, `amd/build/` and `*.min.*` excluded.
- `.eslintignore` / `.stylelintignore` &mdash; used by `grunt`.
- `thirdpartylibs.xml` &mdash; declares the SCORM 1.2 runtime pair in
  `assets/scorm/` (the pipwerks wrapper, MIT, and eXeLearning's own
  `SCOFunctions.js`, AGPL-3.0-or-later) as code not under the plugin's licence
  so `validate` does not flag it; the release ZIP's copy also declares
  `dist/static` (embedded editor).

## Docker

The repository ships a Docker stack (`docker-compose.yml`) whose `moodle`
service mounts the plugin at `/var/www/html/mod/exelearning`.

```bash
# Start the stack.
docker compose up -d

# Open a shell inside the Moodle container.
docker compose exec moodle bash

# Then, from inside the container (cwd /var/www/html):
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --filter mod_exelearning

php admin/tool/behat/cli/init.php
vendor/bin/behat --tags @mod_exelearning
```

Behat needs a browser driver reachable from the container; add a Selenium
service to the compose stack or point Behat at an external Selenium/Chrome
instance.

## Packaging a release

First update `CHANGELOG.md`: it ships inside the ZIP, so it is what an
administrator reads when deciding whether to upgrade. The `changelog` agent skill
(`.agents/skills/changelog/SKILL.md`) drafts the block from the pull requests
merged since the last published release — run `/changelog` in Claude Code, pick
mode B for a new version block or mode A to top up the existing draft, then review
every entry by hand before committing.

Then build a distributable ZIP with:

```bash
make build-editor               # ensure the editor exists in dist/static/ (make up also builds it)
make package RELEASE=4.0.0
```

This produces `mod_exelearning-<RELEASE>.zip` with everything under a top-level
`exelearning/` folder (the Moodle install directory for component
`mod_exelearning`).

Packaging (`scripts/package.sh`) uses **only `git`** &mdash; no `zip`, `rsync`,
`python` or `php` &mdash; so it also works in Git Bash on Windows. It stages the
working tree (including the built editor under `dist/static/`, which is
`.gitignore`d) into a throwaway index and emits the ZIP via
`git archive --format=zip`. Temporary git objects are written to a scratch
store, so your real `.git` is left untouched and the working tree is never
modified. **`version.php` ships exactly as committed** — packaging validates the
metadata (`make package` depends on `check-release-version`) but never rewrites
it, so rebuilding the same tag on any day produces the same `version.php`.

The bundled editor is mandatory (DEC-106-01): packaging **fails** — with a clear
error and no partial ZIP — unless `dist/static/` holds a valid editor
(`index.html` plus the expected asset directories) and `.editor-version` names a
version. Run `make build-editor` first. The ZIP's `thirdpartylibs.xml` is then
augmented with a `dist/static` declaration (version from `.editor-version`,
licence AGPL-3.0-or-later); the committed copy is left untouched and still
declares only the SCORM 1.2 runtime pair. There is no runtime editor
installer: the ZIP is the only supported way the editor reaches a site.

Exclusions are driven by `.distignore` (a path is excluded when its top
component or full relative path matches a pattern). `README.md` and
`thirdpartylibs.xml` are shipped; dev/CI tooling (`Makefile`, `composer.*`,
`docker*`, `blueprint.json`, `phpmd*`, `scripts/`, `research/`, `docs/`, hidden
files, internal docs) is not — the README links to the docs on GitHub instead.

## Versioning and releases

Policy: [DEC-111-01](./research/decisiones/adr/DEC-111-01-version-real-monotona-en-main.md)
(supersedes DEC-13-08). `main` always carries a **real, monotonic Moodle
version**. During normal development `$plugin->release = 'dev'`; the tagged
release commit carries the final semantic release.

- **No sentinels, in either direction.** `9999999999` bricks any site installed
  from a checkout (every real release becomes a downgrade Moodle refuses, with
  no in-product recovery); low values (`0`, `1`, `99999`) break the upgrade
  protocol the other way, because `$plugin->version` must stay above every
  `upgrade_mod_savepoint()` in `db/upgrade.php`. The development marker belongs
  in `$plugin->release`, which is informational.
- **When to bump `$plugin->version`** (format `YYYYMMDDXX`): whenever Moodle
  must detect a change — `db/`, `classes/`, JavaScript source or builds,
  settings, language strings, scheduled tasks, capabilities, external services,
  or other cache-sensitive metadata. The new value must be strictly greater
  than the latest published version and every savepoint / `$oldversion <` guard
  in `db/upgrade.php`. `scripts/check-version.sh` (run by CI and by
  `make check-version`) enforces the bounds.
- **Automated release flow**:
  1. The daily editor watcher detects a new `exelearning/exelearning` release and
     opens one reviewed release-preparation PR. That PR updates `.editor-version`,
     the Moodle Playground pin and the final `version.php` metadata together.
  2. Merge the preparation PR. Because `.editor-version` changed on `main`,
     `.github/workflows/release.yml` runs; unrelated PRs do not create skipped
     Release workflow runs.
  3. The workflow validates the committed release metadata, creates `vX.Y.Z` on
     that exact merged commit, builds the matching editor tag, packages the
     reproducible ZIP and publishes the GitHub release.
  4. Only after publication succeeds, the same workflow checks out current
     `main`, advances `$plugin->version` to the next valid real value, changes
     `$plugin->release` back to `'dev'`, validates the development state and
     pushes a single `Start development after vX.Y.Z` commit to `main`.

The post-release commit changes only `version.php`, not `.editor-version`, so it
does not trigger another release run. The release tag remains on the immutable
release commit; rebuilding that tag therefore reproduces the same `version.php`.
If branch protection prevents the workflow from pushing the post-release commit,
the release itself remains valid and the failed step must be resolved before
further development.

`make check-version` validates the committed state at any time;
`make check-release-version RELEASE=X.Y.Z` validates release metadata.

## JavaScript mutation testing

Use Node 22.18+ or 24 and run `npm ci`. Start with a focused run:

```sh
npm run test:mutation:js -- --mutate amd/src/editor_modal.js
```

Omit `-- --mutate ...` to exercise all sources in `stryker.config.json`.
The Vitest runner discovers the whole suite because some scripts load dynamically.
Per-test coverage then selects tests for each mutation. Open
`reports/mutation/mutation.html` to review survivors. Add assertions for observable
changes and investigate timeouts separately. This is an opt-in check with no CI score gate.
A mutant reported as a runtime error with `Cannot convert object to primitive value`
made Vitest report an unhandled rejection, which the runner could not turn into text
(seen with Stryker 10.1.1 and Vitest 5.1.2 on `editor_modal.js:549`): the mutant did
not survive. Apply it by hand to confirm that the suite reports it.
