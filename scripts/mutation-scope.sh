#!/bin/bash
# Decide which Infection shards the mutation workflow runs (.github/workflows/mutation.yml).
#
# Run from the repository root, with the full history. Reads:
#   EVENT        pull_request or workflow_dispatch.
#   BASE_REF     the pull request's base branch (pull_request only).
#   INPUT_PATHS  the manual run's space-separated source paths (may be empty).
# Prints the shards as one JSON array on stdout: [{name, paths}], where the
# "smoke" shard checks the harness and "selected" mutates the given paths, or the
# pull request's changed lines when its paths are empty. Exits 1, with a GitHub
# error annotation, on a manual path it cannot mutate.
#
# scripts/test-mutation-tooling.sh runs it against a scratch repository.
set -euo pipefail
set -f  # paths are split into words below, never globbed

# Shards of the full infection.json5 scope, sized to similar run times.
shards=$(jq -nc '[
  {name: "grading", paths: "classes/grades classes/completion"},
  {name: "tracking", paths: "classes/local/track.php classes/local/tracking_endpoint.php classes/local/attempts.php"},
  {name: "package", paths: "classes/local/package_manager.php classes/local/zip_utils.php"},
  {name: "manifest", paths: "classes/local/package.php"},
  {name: "migration", paths: "classes/local/migration"}
]')
# The source Infection mutates: infection.json5's directories, minus its
# excludes, which match like Infection's: substrings of the path below the
# source directory.
SOURCE=('classes/completion/*.php' 'classes/grades/*.php' 'classes/local/*.php')
excludes=$(grep -v '^ *//' infection.json5 | jq -r '.source.excludes[]')
mutated() {
    local e
    for e in $excludes; do case "${1#classes/*/}" in *"$e"*) return 1 ;; esac; done
}

# Every file Infection mutates must be in a shard, or a full run would skip it:
# one no shard names yet (a class added later) goes in a shard of its own,
# until it is placed in one of the above.
sharded=$(jq -r '.[].paths' <<< "$shards")
others=
for f in $(git ls-files -- "${SOURCE[@]}"); do
    mutated "$f" || continue
    for p in $sharded; do case "$f" in "$p" | "$p"/*) continue 2 ;; esac; done
    others="$others $f"
done
[ -z "$others" ] || shards=$(jq -c --arg paths "${others# }" '. + [{name: "other", paths: $paths}]' <<< "$shards")

smoke=true
if [ "${EVENT:-}" = "pull_request" ]; then
    base="origin/${BASE_REF}...HEAD"
    # Mutated files with added or changed lines: what --git-diff-lines mutates.
    # A rename counts as a new file, as for Infection (diff.renames off in the
    # workflow); deletions and excluded files leave nothing to mutate, and
    # Infection fails when no changed line is left.
    source=
    for f in $(git diff --no-renames --numstat --diff-filter=AM "$base" -- "${SOURCE[@]}" | awk '$1 > 0 { print $3 }'); do
        if mutated "$f"; then source="$source $f"; fi
    done
    tooling=$(git diff --name-only "$base" -- infection.json5 scripts/mutation-test.sh scripts/mutation-scope.sh \
        scripts/infection-kills.jq scripts/test-mutation-tooling.sh scripts/tests/infection-killed.json \
        scripts/infection-autoload.php \
        scripts/infection-bootstrap.php scripts/phpunit-docker.sh .github/workflows/mutation.yml)
    # The selected shard mutates the changed lines (--git-diff-lines).
    shards='[]'
    [ -z "$source" ] || shards='[{"name": "selected", "paths": ""}]'
    [ -n "$tooling" ] || smoke=false
elif [ -n "${INPUT_PATHS:-}" ]; then
    # The paths reach Infection as arguments: plain paths inside the repository
    # that name source it mutates. Infection ignores a path it cannot use, so a
    # run that mutates nothing would otherwise pass.
    for p in $INPUT_PATHS; do
        case "$p" in
            -* | /* | *[!A-Za-z0-9_./-]* | . | ./* | .. | ../* | */.. | */../* | */. | */./*)
                echo "::error::Unsupported path: $p (a path from the repository root, without . or ..)" >&2
                exit 1
                ;;
        esac
        [ -e "$p" ] || { echo "::error::No such path: $p" >&2; exit 1; }
        found=
        for f in $(git ls-files -- "${p%/}" | grep -E '^classes/(completion|grades|local)/.*\.php$' || true); do
            if mutated "$f"; then found=1; break; fi
        done
        [ -n "$found" ] || { echo "::error::Nothing to mutate in $p: it holds no source in infection.json5's scope." >&2; exit 1; }
    done
    shards=$(jq -nc --arg paths "$INPUT_PATHS" '[{name: "selected", paths: $paths}]')
fi
[ "$smoke" = false ] || shards=$(jq -c '[{name: "smoke", paths: ""}] + .' <<< "$shards")
echo "$shards"
