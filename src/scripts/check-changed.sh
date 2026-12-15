#!/bin/sh
# The core's quality checks on a local change, before pushing: `make check-changed`. Runs on the
# host (git is there) and runs each tool in its container. CI still runs every check the change
# needs before it is merged.
#
# Usage, from the core's root:
#   sh src/scripts/check-changed.sh <php-container> <node-container>
#
# - Rector (on app/, database/, tests/, as rector.php) and Pint on the changed PHP files only
# - PHPStan on everything when any PHP file changed: a change can break the code that calls it
# - ESLint and Prettier on the changed front-end files, vue-tsc on everything when any changed
# Every tool runs even when an earlier one fails, so one run lists everything.

set -u

PHP_CONTAINER="${1:?Usage: check-changed.sh <php-container> <node-container>}"
NODE_CONTAINER="${2:?Usage: check-changed.sh <php-container> <node-container>}"

CHANGED="$(sh src/scripts/changed-files.sh)" || exit 1

# Paths from src/, of files that still exist (a deleted file has nothing to check)
existing() {
    while IFS= read -r path; do
        if [ -f "$path" ]; then
            echo "${path#src/}"
        fi
    done
}

PHP_FILES="$(printf '%s\n' "$CHANGED" | grep -E '^src/.+\.php$' | grep -v '^src/modules/' | existing)"
RECTOR_FILES="$(printf '%s\n' "$PHP_FILES" | grep -E '^(app|database|tests)/')"
FRONT_FILES="$(printf '%s\n' "$CHANGED" | grep -E '^src/(resources/js/.+\.(ts|vue)|scripts/.+\.(mjs|ts)|[^/]+\.config\.ts)$' | existing)"

FAILED=""
run() {
    NAME="$1"
    shift
    echo "== $NAME"
    if ! "$@"; then
        FAILED="$FAILED $NAME"
    fi
}

if [ -z "$PHP_FILES$FRONT_FILES" ]; then
    echo "No PHP or front-end file changed against origin/main: nothing to check."
    exit 0
fi

if [ -n "$RECTOR_FILES" ]; then
    # shellcheck disable=SC2086 # one argument per file; paths have no spaces
    run Rector docker exec "$PHP_CONTAINER" vendor/bin/rector process --dry-run --no-progress-bar $RECTOR_FILES
fi
if [ -n "$PHP_FILES" ]; then
    # shellcheck disable=SC2086
    run Pint docker exec "$PHP_CONTAINER" vendor/bin/pint --test $PHP_FILES
    run PHPStan docker exec "$PHP_CONTAINER" vendor/bin/phpstan analyse --no-progress
fi
if [ -n "$FRONT_FILES" ]; then
    # shellcheck disable=SC2086
    run ESLint docker exec "$NODE_CONTAINER" npx eslint --max-warnings=0 $FRONT_FILES
    # shellcheck disable=SC2086
    run Prettier docker exec "$NODE_CONTAINER" npx prettier --check $FRONT_FILES
    run vue-tsc docker exec "$NODE_CONTAINER" npm run type-check --silent
fi

if [ -n "$FAILED" ]; then
    echo "Failed:$FAILED"
    exit 1
fi
echo "Every check passed."
