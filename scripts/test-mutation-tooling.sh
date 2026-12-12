#!/bin/bash
# Self-test of the mutation workflow's tooling, without Moodle or Infection:
#   - scripts/infection-kills.jq against Infection outputs recorded in CI
#     (scripts/tests/infection-killed.json);
#   - scripts/mutation-scope.sh against a scratch repository, for each kind of
#     change and manual path the workflow can meet.
# Run from the repository root: bash scripts/test-mutation-tooling.sh
#
# The cases write PHP and pass shell commands as text, so their $ is literal.
# shellcheck disable=SC2016
set -uo pipefail

ROOT=$(pwd)
failures=0
check() {
    if [ "$2" = "$3" ]; then
        echo "ok   $1"
    else
        echo "FAIL $1"
        echo "     expected: $3"
        echo "     got:      $2"
        failures=$((failures + 1))
    fi
}

check "kills: only a reported failure is an assertion kill" \
    "$(jq -c -f scripts/infection-kills.jq scripts/tests/infection-killed.json)" '{"assertion":1,"other":5}'
check "kills: a report without killed mutants" \
    "$(jq -c -f scripts/infection-kills.jq <<< '{"stats": {}}')" '{"assertion":0,"other":0}'

REPO=$(mktemp -d)
trap 'rm -rf "$REPO"' EXIT
cd "$REPO" || exit 1
git init -q -b main
git config user.email test@example.invalid
git config user.name test
mkdir -p scripts classes/grades classes/completion classes/local/migration classes/local/scorm classes/privacy tests
cp "$ROOT/infection.json5" .
cp "$ROOT/scripts/mutation-scope.sh" scripts/
for f in classes/grades/grade_sync.php classes/completion/rule.php classes/local/track.php \
        classes/local/tracking_endpoint.php classes/local/attempts.php classes/local/package_manager.php \
        classes/local/zip_utils.php classes/local/package.php classes/local/migration/service.php \
        classes/local/scorm/serve.php classes/local/urls.php classes/local/resume.php \
        classes/privacy/provider.php lib.php tests/track_test.php; do
    printf '<?php\n// %s\n$a = 1;\n' "$f" > "$f"
done
git add -A && git commit -qm base
git update-ref refs/remotes/origin/main HEAD

# Shards for a pull request made of what $1 does, from main.
pr() {
    git checkout -q -B change main
    eval "$1"
    git add -A && git commit -qm change --allow-empty
    EVENT=pull_request BASE_REF=main bash scripts/mutation-scope.sh 2>&1
}
# Shards of a manual run with paths $1, and its exit status.
manual() {
    git checkout -q main
    EVENT=workflow_dispatch INPUT_PATHS="$1" bash scripts/mutation-scope.sh 2>&1
    echo "exit=$?"
}
# Every line must be JSON: a stray message fails the check instead of being skipped.
names() { jq -ec '[.[].name]' 2>&1; }

check "pr: an added file" "$(pr 'echo "<?php" > classes/local/new.php' | names)" '["selected"]'
check "pr: a modified file" "$(pr 'echo "\$b = 2;" >> classes/local/track.php' | names)" '["selected"]'
check "pr: a deleted file" "$(pr 'git rm -q classes/local/track.php' | names)" '[]'
check "pr: lines removed only" "$(pr 'sed -i.bak "3d" classes/local/track.php && rm classes/local/track.php.bak' | names)" '[]'
check "pr: a renamed file" "$(pr 'git mv classes/local/track.php classes/local/tracker.php' | names)" '["selected"]'
check "pr: an excluded file" "$(pr 'echo "\$b = 2;" >> classes/local/urls.php' | names)" '[]'
check "pr: a file outside the scope" "$(pr 'echo "\$b = 2;" >> classes/privacy/provider.php' | names)" '[]'
check "pr: tooling only" "$(pr 'echo "<?php" > scripts/infection-autoload.php' | names)" '["smoke"]'
check "pr: tooling and source" \
    "$(pr 'echo "<?php" > scripts/infection-bootstrap.php && echo "\$b = 2;" >> classes/grades/grade_sync.php' | names)" \
    '["smoke","selected"]'

check "manual: no paths, every shard, an unplaced class in its own" \
    "$(EVENT=workflow_dispatch INPUT_PATHS='' bash scripts/mutation-scope.sh | jq -c '[.[] | .name + "=" + .paths]')" \
    '["smoke=","grading=classes/grades classes/completion","tracking=classes/local/track.php classes/local/tracking_endpoint.php classes/local/attempts.php","package=classes/local/package_manager.php classes/local/zip_utils.php","manifest=classes/local/package.php","migration=classes/local/migration","other=classes/local/resume.php"]'
check "manual: source paths" "$(manual 'classes/local/track.php classes/grades/' | sed -n 1p | jq -c '.[1]')" \
    '{"name":"selected","paths":"classes/local/track.php classes/grades/"}'
for bad in 'lib.php' 'classes/privacy' 'classes/local/urls.php' 'classes/local/scorm' 'tests/track_test.php' \
        'classes/local/nope.php' '/etc/passwd' '../outside' 'classes/../lib.php' 'classes/local/..' \
        '-x' '--filter=track' 'classes/local/track.php;id' '.' './classes/local/track.php' 'classes/./local'; do
    check "manual: refuses '$bad'" "$(manual "$bad" | tail -1)" 'exit=1'
done

[ "$failures" -eq 0 ] || { echo "$failures check(s) failed"; exit 1; }
echo "all checks passed"
