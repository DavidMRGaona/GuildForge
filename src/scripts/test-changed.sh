#!/bin/sh
# The tests a local change is likely to break, before pushing: `make test-changed` and
# `make test-changed MODULE=<name>`. Runs on the host (git is there): it lists the change with
# changed-files.sh, hands it to scripts/test-changed.php in the PHP container, which picks and
# runs the PHPUnit tests, and runs Vitest on the core's changed front-end files in the Node
# container. CI still runs everything the change can break before it is merged.
#
# Usage, from the core's root:
#   sh src/scripts/test-changed.sh <php-container> <node-container> [<module>]

set -u

PHP_CONTAINER="${1:?Usage: test-changed.sh <php-container> <node-container> [<module>]}"
NODE_CONTAINER="${2:?Usage: test-changed.sh <php-container> <node-container> [<module>]}"
MODULE="${3:-}"

CHANGED="$(sh src/scripts/changed-files.sh "$MODULE")" || exit 1

if [ -n "$MODULE" ]; then
    printf '%s\n' "$CHANGED" | docker exec -i -e XDEBUG_MODE=off "$PHP_CONTAINER" \
        php -d memory_limit=512M scripts/test-changed.php --module="$MODULE"
    exit $?
fi

printf '%s\n' "$CHANGED" | docker exec -i -e XDEBUG_MODE=off "$PHP_CONTAINER" \
    php -d memory_limit=512M scripts/test-changed.php
PHP_STATUS=$?

# Paths from src/ of the changed front-end files that still exist
FRONT_FILES="$(printf '%s\n' "$CHANGED" | grep -E '^src/resources/js/.+\.(ts|vue)$' | while IFS= read -r path; do
    if [ -f "$path" ]; then
        echo "${path#src/}"
    fi
done)"

JS_STATUS=0
if [ -n "$FRONT_FILES" ]; then
    echo "Running the Vitest tests related to the changed front-end files"
    # shellcheck disable=SC2086 # one argument per file; paths have no spaces
    docker exec "$NODE_CONTAINER" npx vitest related --run --passWithNoTests $FRONT_FILES
    JS_STATUS=$?
fi

[ "$PHP_STATUS" -eq 0 ] && [ "$JS_STATUS" -eq 0 ]
