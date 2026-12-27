#!/bin/bash
# macOS: runs the suite on each PHP given, in one job:
#
#   bash .github/scripts/cells.sh "8.4:nts 8.4:zts 8.5:nts"
#
# A cell is <major.minor>:<nts|zts>. Each PHP is the Homebrew keg a user
# installs: php@<series> from Homebrew, php@<series>-zts from shivammathur/php. The extensions are
# the ext-* entries of composer.json: ext-appkit and ext-posi from php-io-extensions/tap, and
# ext-mindbrix, which the tap does not have, built from its release by PIE.
#
# A keg or formula that is already there is used as it is; a missing one is installed. An install is
# judged by what it left, never by Homebrew's exit code: on a runner that already has another PHP
# linked, Homebrew installs the keg, cannot link it, and reports that as a failure, while this
# script runs each PHP from its own keg.
#
# PIE is Homebrew's own PIE, never another one on the PATH: PIE before 1.6 does not know PHP 8.6. It
# builds and does not install, so nothing is written into a keg that other jobs on the runner share.
# A module already in MODULES_DIR, restored from the workflow's cache, is not built again.
#
# The painter needs AppKit and Mindbrix, and the tests read the painted pixels with POSI. The suite
# draws offscreen and opens no window. It paints inline and in a painting process, never on a
# thread, so no PHP needs ext-parallel. A skipped test fails the cell: none is meant to skip.
#
# Every PHP is run even after one fails, so one run shows all there is to fix.
#
# The suite runs in a copy under the runner's temporary folder, so the checkout keeps no vendor
# folder and no composer.lock. Its PHP, and every child script it starts, read one ini folder made
# there and nothing else of the machine's, through PHPRC and PHP_INI_SCAN_DIR.
set -euo pipefail

CELLS="${1:?usage: cells.sh \"<major.minor>:<nts|zts> ...\"}"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WORK="${RUNNER_TEMP:-$(mktemp -d)}/cells"
MODULES="${MODULES_DIR:-$WORK/modules}"
SUITE="$WORK/suite"
SUMMARY="${GITHUB_STEP_SUMMARY:-/dev/null}"
# A run of the suite that has not ended in this many seconds is hung: it is stopped, with its
# output so far, and does not hold the runner until the job's own limit.
SUITE_LIMIT=300
# The extensions the tap does not have.
FROM_PIE=" mindbrix "

export PATH="/opt/homebrew/bin:$PATH"
export HOMEBREW_NO_INSTALL_CLEANUP=1 HOMEBREW_NO_ENV_HINTS=1 XDEBUG_MODE=off
PREFIX="$(brew --prefix)"

rm -rf "$SUITE"
mkdir -p "$SUITE"
rsync -a --exclude .git --exclude vendor --exclude composer.lock "$ROOT/" "$SUITE/"

command -v composer > /dev/null || brew install --quiet composer < /dev/null || true
COMPOSER="$(command -v composer)" || { echo "Composer is not on this runner and Homebrew did not install it" >&2; exit 1; }
# What PIE needs to build an extension.
for formula in pie autoconf; do
    [[ -d "$PREFIX/opt/$formula" ]] || brew install --quiet "$formula" < /dev/null || true
    [[ -d "$PREFIX/opt/$formula" ]] || { echo "Homebrew did not install $formula" >&2; exit 1; }
done
PIE="$PREFIX/opt/pie/bin/pie"
"$PIE" --version

printf '| PHP | Version | Suite | Tests | Result |\n|---|---|---|---|---|\n' >> "$SUMMARY"

# module <formula> <extension>: the path of the tap's module, installed first if it is not there.
module() {
    local file="$PREFIX/opt/$1/$2.so"
    if [[ ! -f "$file" ]]; then
        brew install --quiet "php-io-extensions/tap/$1" < /dev/null >&2 || true
    fi
    [[ -f "$file" ]] || { echo "$1 installed no $2.so at $file" >&2; return 1; }
    echo "$file"
}

# built <series> <nts|zts> <extension> <php-config>: the path of the module PIE builds from the release
# composer.json asks for.
built() {
    local file="$MODULES/$1-$2/$3.so" log="$WORK/pie-$1-$2-$3" constraint
    if [[ ! -f "$file" ]]; then
        constraint="$(jq -r --arg ext "ext-$3" '.require[$ext] // ."require-dev"[$ext]' "$SUITE/composer.json")"
        rm -rf "$log"
        PIE_WORKING_DIRECTORY="$log" "$PIE" build "php-io-extensions/$3:$constraint" \
            --with-php-config="$4" --no-interaction > "$log.log" 2>&1 \
            || { tail -n 60 "$log.log" >&2; echo "PIE did not build ext-$3 for PHP $1 $2" >&2; return 1; }
        mkdir -p "$MODULES/$1-$2"
        cp "$log"/*/vendor/php-io-extensions/"$3"/modules/"$3".so "$file" || return 1
    fi
    echo "$file"
}

# run_cell <series> <nts|zts>
run_cell() {
    local series="$1" ts="$2" suffix="" bin version ini names name file log tests started result=passed
    [[ "$ts" == nts ]] || suffix="-zts"
    bin="$PREFIX/opt/php@$series$suffix/bin"

    if [[ ! -x "$bin/php" ]]; then
        if [[ "$ts" == zts ]]; then
            # The newest series is an alias in this tap (php@8.6-zts is php-zts), and Homebrew
            # installs no alias from a tap it does not trust.
            { brew tap shivammathur/php && brew trust --tap shivammathur/php; } || true
            brew install --quiet "shivammathur/php/php@$series-zts" < /dev/null || true
        else
            brew install --quiet "php@$series" < /dev/null || true
        fi
        [[ -x "$bin/php" ]] || { echo "Homebrew installed no PHP at $bin/php" >&2; return 1; }
    fi

    # A cell that got another PHP would pass while testing nothing it claims to.
    version="$(PHP_SERIES="$series" PHP_TS="$ts" "$bin/php" -n -r '
        $ts = PHP_ZTS ? "zts" : "nts";
        if (PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION !== getenv("PHP_SERIES") || $ts !== getenv("PHP_TS")) {
            fwrite(STDERR, "Expected PHP ".getenv("PHP_SERIES")." ".getenv("PHP_TS").", got ".PHP_VERSION." ".$ts.PHP_EOL);
            exit(1);
        }
        echo PHP_VERSION;')" || return 1
    echo "PHP $version $ts"

    # This cell's ini folder: an empty php.ini, then the extensions composer.json names.
    ini="$WORK/ini-$series-$ts"
    rm -rf "$ini"
    mkdir -p "$ini/conf.d"
    : > "$ini/php.ini"
    # The php-config of a shivammathur/php keg can name its PHP binary "NONE", which PIE refuses. PIE
    # is given one that names the keg's PHP and answers the rest from the keg's own.
    printf '#!/bin/sh\nif [ "$1" = --php-binary ]; then echo "%s"; else exec "%s" "$@"; fi\n' \
        "$bin/php" "$bin/php-config" > "$ini/php-config"
    chmod +x "$ini/php-config"
    names="$(cd "$SUITE" && "$bin/php" -n -r '
        $composer = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR);
        foreach (array_keys($composer["require"] + $composer["require-dev"]) as $package) {
            if (str_starts_with($package, "ext-")) {
                echo substr($package, 4), PHP_EOL;
            }
        }')" || return 1
    for name in $names; do
        if [[ "$FROM_PIE" == *" $name "* ]]; then
            file="$(built "$series" "$ts" "$name" "$ini/php-config")" || return 1
        else
            file="$(module "php$series$suffix-${name//_/-}" "$name")" || return 1
        fi
        echo "extension=$file" > "$ini/conf.d/30-$name.ini"
    done

    # on_cell <command>: runs it in the copy, on this cell's ini folder.
    on_cell() {
        (cd "$SUITE" && PHPRC="$ini" PHP_INI_SCAN_DIR="$ini/conf.d" "$@")
    }

    NAMES="$(echo $names)" on_cell "$bin/php" -r '
        foreach (explode(" ", getenv("NAMES")) as $ext) {
            if (!extension_loaded($ext)) { fwrite(STDERR, "ext-$ext is not loaded".PHP_EOL); exit(1); }
            echo "ext-$ext ", phpversion($ext), PHP_EOL;
        }' || return 1

    # One resolution per series; the other PHP of the series checks it can run what was resolved.
    if [[ "$resolved" != "$series" ]]; then
        on_cell "$bin/php" "$COMPOSER" update --prefer-stable --no-interaction --no-progress || return 1
        resolved="$series"
    else
        on_cell "$bin/php" "$COMPOSER" check-platform-reqs --no-interaction --quiet || return 1
    fi

    started=$SECONDS
    log="$WORK/suite-$series-$ts.log"
    # macOS has no timeout command; perl's alarm ends the PHP it becomes.
    on_cell perl -e 'alarm shift; exec @ARGV or die "cannot run $ARGV[0]: $!"' "$SUITE_LIMIT" \
        "$bin/php" -d memory_limit=128M vendor/bin/pest --ci --colors=never --fail-on-skipped 2>&1 | tee "$log" || result="the suite failed"
    tests="$(sed -nE 's/^ *Tests: *(.*)$/\1/p' "$log" | tail -1)"

    printf '| %s %s | %s | %s s | %s | %s |\n' "$series" "$ts" "$version" "$((SECONDS - started))" "${tests:-no count printed}" "$result" >> "$SUMMARY"
    [[ "$result" == passed ]] || { echo "PHP $series $ts: $result" >&2; return 1; }
}

resolved=""
failed=""
for cell in $CELLS; do
    series="${cell%%:*}"
    ts="${cell##*:}"
    [[ "$ts" == nts || "$ts" == zts ]] || { echo "$cell: the part after the colon is nts or zts" >&2; exit 1; }
    echo "::group::PHP $series $ts"
    if run_cell "$series" "$ts"; then
        echo "::endgroup::"
    else
        echo "::endgroup::"
        echo "::error::PHP $series $ts failed"
        failed+=" $series:$ts"
    fi
done
[[ -z "$failed" ]] || { echo "Failed:$failed" >&2; printf '\nFailed:%s\n' "$failed" >> "$SUMMARY"; exit 1; }
