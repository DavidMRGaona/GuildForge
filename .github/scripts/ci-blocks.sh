#!/usr/bin/env bash
# Decides which parts of the core's CI a diff needs, from the paths it changes (one per line on
# standard input, as `git diff --name-only` prints them). Prints, for $GITHUB_OUTPUT:
#
#   php=true|false        Rector, Pint and PHPStan (job quality)
#   suite=all|front|none  the whole suite, only the tests that read the front end, or nothing
#   lint=true|false       actionlint, type check, ESLint, Prettier, Vitest and the build (job lint)
#   mode=full|php|front|docs
#   summary=<one line saying which paths decided it>
#
# Every path falls in one block:
#
#   docs   docs/**, the root README.md                         runs nothing
#   front  src/resources/js/**, src/resources/css/**           lint + the PHP tests that read the
#                                                              front end (phpunit-part.php
#                                                              --select=front)
#   php    src/{app,bootstrap,config,database,lang,routes,     quality + suite; lint too for
#          stubs,tests}/**, src/resources/{views,knowledge}/** src/app/Filament/** and
#                                                              src/resources/views/**, which the
#                                                              panel theme scans for classes
#   other  anything else (dependencies, build and tool         everything
#          configuration, .github/**, docker/**…)
#
# A diff with paths of several blocks runs what each of them needs. An empty diff runs
# everything. When in doubt a path belongs in other: running too much is the only acceptable
# mistake. The cases in ci-blocks-test.sh show what each kind of path runs.

set -euo pipefail

block_of() {
    case "$1" in
        docs/* | README.md) echo docs ;;
        src/resources/js/* | src/resources/css/*) echo front ;;
        src/app/Filament/* | src/resources/views/*) echo php-panel ;;
        src/app/* | src/bootstrap/* | src/config/* | src/database/* | src/lang/* | src/routes/* \
            | src/stubs/* | src/tests/* | src/resources/knowledge/*) echo php ;;
        *) echo other ;;
    esac
}

docs=0
front=0
php=0
panel=0
other=0
others=()

while IFS= read -r path || [ -n "${path}" ]; do
    [ -n "${path}" ] || continue
    case "$(block_of "${path}")" in
        docs) docs=$((docs + 1)) ;;
        front) front=$((front + 1)) ;;
        php) php=$((php + 1)) ;;
        php-panel)
            php=$((php + 1))
            panel=$((panel + 1))
            ;;
        *)
            other=$((other + 1))
            if [ "${#others[@]}" -lt 5 ]; then others+=("${path}"); fi
            ;;
    esac
done

counts="docs ${docs}, front ${front}, php ${php} (panel ${panel}), other ${other}"

if [ "${other}" -gt 0 ]; then
    echo "php=true"
    echo "suite=all"
    echo "lint=true"
    echo "mode=full"
    echo "summary=everything: paths outside the known blocks (${others[*]}$([ "${other}" -gt 5 ] && echo ' …')); ${counts}"
elif [ $((docs + front + php)) -eq 0 ]; then
    echo "php=true"
    echo "suite=all"
    echo "lint=true"
    echo "mode=full"
    echo "summary=everything: the diff lists no paths"
elif [ "${php}" -gt 0 ]; then
    echo "php=true"
    echo "suite=all"
    if [ "${front}" -gt 0 ] || [ "${panel}" -gt 0 ]; then echo "lint=true"; else echo "lint=false"; fi
    if [ "${front}" -gt 0 ]; then echo "mode=full"; else echo "mode=php"; fi
    echo "summary=quality and suite$([ "${front}" -gt 0 ] || [ "${panel}" -gt 0 ] && echo ', lint'); ${counts}"
elif [ "${front}" -gt 0 ]; then
    echo "php=false"
    echo "suite=front"
    echo "lint=true"
    echo "mode=front"
    echo "summary=lint and the PHP tests that read the front end; ${counts}"
else
    echo "php=false"
    echo "suite=none"
    echo "lint=false"
    echo "mode=docs"
    echo "summary=nothing to test: documentation only; ${counts}"
fi
