---
name: mutation-testing
description: Run Infection mutation testing on mod_exelearning, locally or as a manual CI run, and triage the escaped mutants. Use to check that new or changed tests catch behaviour changes, for a pull request that only changes tests, after changing the Infection tooling, or to take a new full baseline.
---

# Mutation testing

CI mutates only the changed lines of pull requests that touch `classes/completion`,
`classes/grades` or `classes/local`. Nothing runs on a schedule; everything else is
started by hand. [DEVELOPMENT](../../../DEVELOPMENT.md#mutation-testing) is the
reference for scope, harness, metrics and measured costs.

## Pick where to run

| Need | Run |
|---|---|
| One or two source files while writing tests | Locally: `make test-mutation ARGS="classes/grades/grade_sync.php tests/lib_test.php"` (source paths select mutants; test files restrict the tests) |
| A pull request that only changes tests | CI on its branch, with the source files those tests cover |
| More than a few hundred mutants, or a new baseline | CI without paths: the whole scope in parallel shards |
| Infection version, bootstrap or `infection.json5` changed | Locally the `--noop` command in DEVELOPMENT, then a pull request runs the smoke shard |

Local runs use the Docker site's only PHPUnit database: a mutation run and `make test`
share a lock, so the second one stops at once. PHPUnit started by hand does not take it. Expect minutes per file and hours per
directory; CI is faster.

A manual CI run uses shared runners for up to an hour per shard: confirm with the
user unless they already asked for it. The branch must be in this repository.

```bash
R=exelearning/moodle-mod_exelearning
gh workflow run mutation.yml -R "$R" --ref <branch> -f paths="classes/grades/grade_sync.php"
gh run list -R "$R" --workflow mutation.yml --branch <branch> -L 1   # run id
gh run watch <id> -R "$R" --exit-status
gh run download <id> -R "$R" -n infection-report-selected -D build/infection-ci
```

Leave `paths` empty for the full run; its artifacts are `infection-report-<shard>`.
Paths are space-separated, from the repository root, without `.` or `..`, and each must
hold source `infection.json5` mutates; any other path fails the run (test files restrict
the tests only locally).

## Read the result

```bash
jq .stats build/infection/summary.json
jq -r '.escaped[] | "\(.mutator.originalFilePath):\(.mutator.originalStartLine) \(.mutator.mutatorName)"' build/infection/infection.json
# Killed by a failed assertion versus anything else (a heuristic on PHPUnit's output).
jq -f scripts/infection-kills.jq build/infection/infection.json
```

For each escaped mutant, read its diff (`infection.log` or `.escaped[].diff`) and ask
whether a user, the gradebook or the database would see a difference:

- **Yes:** add a test that asserts that observable behaviour (boundary, error path,
  other branch), then rerun the same paths to see it killed.
- **No** (equivalent: redundant cast, default for a column every row has, debugging
  wording): leave it. Do not assert internals or disable mutators to raise the score.
- **The code is wrong**, not the test: report it as a production bug for its own
  pull request; do not fix it inside test work.

## Traps

- No report and exit 0: no test executes the selected code. Check the paths.
- A `--noop` mutant killed or errored: the harness, not an assertion, failed the
  tests (`scripts/infection-bootstrap.php`). Fix that before trusting any score.
- Timeouts count as escaped and grow with host load: rerun before writing a test.
- Killed only by an error (a `TypeError` from a mutated signature, say) is not
  evidence that an assertion checks the behaviour; count assertion kills apart.
- Report the command, the counts and the time; an interrupted run is not a result.
