#!/bin/sh
# Run a module's PHPUnit suite inside the host application, whole or one part of it.
# Usage, from the host's src/ directory:
#   sh ../.github/scripts/run-module-tests.sh <module-name> [<part> <parts>]
#   sh ../.github/scripts/run-module-tests.sh <module-name> <part> <parts> front
# The module must be checked out at src/modules/<module-name> and the host's
# Composer dependencies installed (module phpunit.xml files boot ../../vendor/autoload.php).
# With <part> <parts>, it runs the files phpunit-part.php deals to that part, and part 1 first
# checks with check-phpunit-parts.sh that the parts together run every test exactly once.
# With front, it runs only the test files whose code reads the front end (phpunit-part.php
# --select=front), for a diff that only changes the module's front end; none means no test runs.
# reusable-module-tests.yml looks for the usage lines above to tell whether the host it checked
# out splits the suite and selects those tests: keep them as they are
set -eu

MODULE="${1:-}"
PART="${2:-}"
PARTS="${3:-}"
SELECT="${4:-}"

case "$SELECT" in
    '' | front) ;;
    *)
        echo "::error::Invalid selection '$SELECT': it can only be front"
        exit 1
        ;;
esac
if [ -n "$SELECT" ] && [ -z "$PARTS" ]; then
    echo "::error::The front selection needs <part> <parts>"
    exit 1
fi

case "$MODULE" in
    '' | *[!a-z0-9-]*)
        echo "::error::Invalid module name: '$MODULE'"
        exit 1
        ;;
esac

if [ -n "$PART$PARTS" ]; then
    case "$PART:$PARTS" in
        *[!0-9:]* | :* | *: | 0* | *:0*)
            echo "::error::Invalid part '$PART' of '$PARTS': both must be numbers from 1"
            exit 1
            ;;
    esac
    if [ "$PART" -gt "$PARTS" ]; then
        echo "::error::Invalid part '$PART' of '$PARTS': the part cannot be greater than the number of parts"
        exit 1
    fi
fi

DIR="modules/$MODULE"

if [ ! -f "$DIR/phpunit.xml" ]; then
    echo "::notice::$MODULE has no phpunit.xml, skipping tests"
    exit 0
fi

if [ -z "$(find "$DIR/tests" -name '*Test.php' 2>/dev/null | head -n 1)" ]; then
    echo "::notice::$MODULE has no tests, skipping"
    exit 0
fi

# Git does not keep empty directories, so a fresh clone can lack some of the suite
# directories phpunit.xml declares (memberships only tracks tests/Unit); PHPUnit
# would warn about the missing ones
mkdir -p "$DIR/tests/Unit" "$DIR/tests/Integration" "$DIR/tests/Feature"

CONFIG="$DIR/phpunit.xml"

if [ -n "$PARTS" ]; then
    SCRIPTS="$(cd "$(dirname "$0")" && pwd)"

    # Once per run rather than in every part; listing runs no test, so it needs no database. A
    # front selection is not dealt into the suite's parts, so there is nothing to check
    if [ "$PART" -eq 1 ] && [ -z "$SELECT" ]; then
        bash "$SCRIPTS/check-phpunit-parts.sh" "$PARTS" "$CONFIG"
    fi

    # A module with fewer test files than parts leaves the last parts with none, and one with no
    # test reading its front end leaves the front selection empty: they write no configuration
    # and pass without running anything
    if [ "$SELECT" = front ]; then
        php "$SCRIPTS/phpunit-part.php" --configuration="$CONFIG" --allow-empty --select=front "$PART" "$PARTS" phpunit.part.xml
    else
        php "$SCRIPTS/phpunit-part.php" --configuration="$CONFIG" --allow-empty "$PART" "$PARTS" phpunit.part.xml
    fi
    if [ ! -f "$DIR/phpunit.part.xml" ]; then
        exit 0
    fi
    CONFIG="$DIR/phpunit.part.xml"
fi

# One process per CPU core. Each process gets its own database: on PostgreSQL (CI)
# Laravel creates <database>_test_<n>, a handful of connections well under the
# server's 100; on the phpunit.xml default, in-memory SQLite, each already has one.
# Going through artisan rather than calling paratest directly also gives each process
# its own compiled-view directory, without which two processes rendering the same mail
# view occasionally break each other
exec php artisan test --parallel --configuration="$CONFIG"
