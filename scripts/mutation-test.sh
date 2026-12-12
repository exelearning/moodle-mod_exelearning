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

# Infection 0.35 needs PHP 8.3. This applies to the tool only: the plugin still
# supports the older PHP versions listed in DEVELOPMENT.md.
php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || {
    echo "[mutation] Infection $INFECTION_VERSION needs PHP 8.3 or later; this CLI runs PHP $(php -r 'echo PHP_VERSION;')." >&2
    exit 1
}

# Infection needs a coverage driver for its initial run (it sets XDEBUG_MODE
# to coverage itself when xdebug is the driver).
if ! php -m | grep -qiE '^(pcov|xdebug)$'; then
    echo "[mutation] neither pcov nor xdebug is loaded in the CLI PHP." >&2
    exit 1
fi

# One PHPUnit user of the site at a time: every run resets its single PHPUnit
# database and dataroot, and this one rewrites the plugin's phpunit.xml below.
# scripts/phpunit-docker.sh (make test) takes the same lock. Every process this
# run starts inherits the descriptor, so the lock stays held until the last of
# them is gone, even one left behind when this shell is killed. PHPUnit started
# by hand (vendor/bin/phpunit) does not take it.
mkdir -p "$PLUGIN/build/infection"
exec 9>"$PLUGIN/build/phpunit.lock"
flock -n 9 || {
    echo "[mutation] another PHPUnit or mutation run is using this Moodle site; wait for it to finish." >&2
    exit 1
}

verified() {
    echo "$INFECTION_SHA256  $1" | sha256sum -c - >/dev/null 2>&1
}
if [ ! -f "$PHAR" ]; then
    echo "[mutation] downloading Infection $INFECTION_VERSION..."
    mkdir -p "$(dirname "$PHAR")"
    curl -fsSL -o "$PHAR.part" \
        "https://github.com/infection/infection/releases/download/$INFECTION_VERSION/infection.phar"
    # Verified before it takes the PHAR's place, so a bad download is never run.
    verified "$PHAR.part" || {
        rm -f "$PHAR.part"
        echo "[mutation] the downloaded Infection PHAR does not match its pinned checksum." >&2
        exit 1
    }
    mv "$PHAR.part" "$PHAR"
fi
# Checked on every run too: a PHAR changed after its download is never run.
verified "$PHAR" || {
    rm -f "$PHAR"
    echo "[mutation] checksum mismatch for the Infection PHAR; removed it, run again to download it." >&2
    exit 1
}

# Moodle writes a plugin-only PHPUnit configuration (<plugin>/phpunit.xml) whose
# suite is just this plugin's tests. Infection must use it: it replaces the
# test suites for every mutant, so the plugin cannot be selected with --testsuite.
# Its bootstrap is pointed at scripts/infection-bootstrap.php, which restores
# PHP's native file:// wrapper once the mutant is loaded (see that file). The
# configuration Moodle wrote is put back when the run ends, fails or is
# interrupted. No trap runs on SIGKILL: the next run rebuilds the configuration
# first, and the changed bootstrap only loads Moodle's own outside Infection.
# Each copy is written whole to a temporary file and then moved into place, so
# a failed write never replaces a good file.
php "$MOODLE/admin/tool/phpunit/cli/util.php" --buildcomponentconfigs >/dev/null
ORIG="$PLUGIN/build/infection/phpunit.xml.orig"
cp "$PLUGIN/phpunit.xml" "$ORIG.tmp"
mv -f "$ORIG.tmp" "$ORIG"
restore_config() {
    status=$?
    # A second Ctrl-C must not cut the restore short.
    trap '' INT TERM
    if ! mv -f "$ORIG" "$PLUGIN/phpunit.xml"; then
        echo "[mutation] could not put Moodle's phpunit.xml back: it is in $ORIG, and the next run rebuilds it." >&2
        [ "$status" -ne 0 ] || status=1
    fi
    exit "$status"
}
trap restore_config EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
sed 's#bootstrap="[^"]*"#bootstrap="scripts/infection-bootstrap.php"#' \
    "$PLUGIN/phpunit.xml" > "$PLUGIN/phpunit.xml.tmp"
# Without the mutation bootstrap every test that unpacks a package fails, and
# Infection would count those failures as kills.
grep -q 'bootstrap="scripts/infection-bootstrap.php"' "$PLUGIN/phpunit.xml.tmp" || {
    rm -f "$PLUGIN/phpunit.xml.tmp"
    echo "[mutation] could not point Moodle's phpunit.xml at the mutation bootstrap." >&2
    exit 1
}
mv -f "$PLUGIN/phpunit.xml.tmp" "$PLUGIN/phpunit.xml"

# --only-covering-test-cases runs just the test methods that cover a mutant, not
# their whole files: Moodle test files are large and each test resets the database.
cd "$PLUGIN"
# A run that mutates nothing writes no report: never leave an older one behind.
rm -f build/infection/infection.* build/infection/summary.* build/infection/per-mutator.md
php "$PHAR" --no-interaction --only-covering-test-cases "$@"
