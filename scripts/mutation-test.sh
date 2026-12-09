#!/bin/sh
# Run Infection mutation testing against mod_exelearning inside a Moodle install
# whose PHPUnit environment is already initialised (admin/tool/phpunit/cli/init.php).
#
# Used by `make test-mutation` (inside the Docker `moodle` container) and by the
# mutation workflow in CI. Every argument is passed to Infection unchanged, e.g.
#   sh scripts/mutation-test.sh classes/local/track.php
#   sh scripts/mutation-test.sh --git-diff-lines --git-diff-base=origin/main
#
# The plugin must sit at <moodle>/mod/exelearning: infection.json5 reaches
# Moodle's PHPUnit as ../../vendor/bin/phpunit.
set -eu

# Pinned Infection release and the SHA-256 GitHub publishes for its PHAR asset.
INFECTION_VERSION=0.35.15
INFECTION_SHA256=3332e52a23bacbd8dccb1311d148d7ff588e41dd59ca1a53d0a251e22812ee18

PLUGIN="$(cd "$(dirname "$0")/.." && pwd)"
MOODLE="$(cd "$PLUGIN/../.." && pwd)"
PHAR="$PLUGIN/vendor/infection-$INFECTION_VERSION.phar"

if [ ! -f "$MOODLE/phpunit.xml" ]; then
    echo "[mutation] Moodle PHPUnit is not initialised in $MOODLE (run 'make test' or init.php first)." >&2
    exit 1
fi

# Infection needs a coverage driver for its initial run.
if ! php -m | grep -qiE '^(pcov|xdebug)$'; then
    echo "[mutation] neither pcov nor xdebug is loaded in the CLI PHP." >&2
    exit 1
fi

if [ ! -f "$PHAR" ]; then
    echo "[mutation] downloading Infection $INFECTION_VERSION..."
    mkdir -p "$(dirname "$PHAR")"
    curl -fsSL -o "$PHAR" \
        "https://github.com/infection/infection/releases/download/$INFECTION_VERSION/infection.phar"
fi
# Checked on every run, not only after a download.
echo "$INFECTION_SHA256  $PHAR" | sha256sum -c - >/dev/null || {
    rm -f "$PHAR"
    echo "[mutation] checksum mismatch for the Infection PHAR; removed it, run again to download it." >&2
    exit 1
}

# Moodle writes a plugin-only PHPUnit configuration (<plugin>/phpunit.xml) whose
# suite is just this plugin's tests. Infection must use it: it replaces the
# test suites for every mutant, so the plugin cannot be selected with --testsuite.
# Its bootstrap is pointed at scripts/infection-bootstrap.php, which restores
# PHP's native file:// wrapper once the mutant is loaded (see that file).
php "$MOODLE/admin/tool/phpunit/cli/util.php" --buildcomponentconfigs >/dev/null
sed 's#bootstrap="[^"]*"#bootstrap="scripts/infection-bootstrap.php"#' \
    "$PLUGIN/phpunit.xml" > "$PLUGIN/phpunit.xml.tmp"
mv "$PLUGIN/phpunit.xml.tmp" "$PLUGIN/phpunit.xml"

# --only-covering-test-cases runs just the test methods that cover a mutant, not
# their whole files: Moodle test files are large and each test resets the database.
cd "$PLUGIN"
# A run that mutates nothing writes no report: never leave an older one behind.
rm -f build/infection/infection.* build/infection/summary.* build/infection/per-mutator.md
exec php "$PHAR" --no-interaction --only-covering-test-cases "$@"
