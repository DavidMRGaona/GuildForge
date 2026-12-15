#!/usr/bin/env bash
# Cases for ci-blocks.sh: each one gives the paths of a diff and what it must run. Run by the
# quality job of ci.yml; a change to either script is a change under .github/, which runs every
# job, so these cases always run when the rules change.

set -euo pipefail

SCRIPT="$(cd "$(dirname "$0")" && pwd)/ci-blocks.sh"
failures=0

# expect <name> <php> <suite> <lint> <mode> [<path>...], for the layout in LAYOUT
LAYOUT=core
expect() {
    local name=$1 php=$2 suite=$3 lint=$4 mode=$5 got want
    shift 5
    got="$(printf '%s\n' "$@" | bash "${SCRIPT}" "--layout=${LAYOUT}" | grep -v '^summary=')"
    want="$(printf 'php=%s\nsuite=%s\nlint=%s\nmode=%s' "${php}" "${suite}" "${lint}" "${mode}")"
    if [ "${got}" != "${want}" ]; then
        echo "::error::ci-blocks.sh, ${LAYOUT} case «${name}»: expected $(tr '\n' ' ' <<< "${want}")but got $(tr '\n' ' ' <<< "${got}")"
        failures=$((failures + 1))
    fi
}

expect 'documentation' false none false docs docs/deployment-guide.md README.md
expect 'a page title' false front true front src/resources/js/pages/Home.vue
expect 'styles and locales' false front true front src/resources/css/app.css src/resources/js/locales/es.ts
expect 'public API entries' false front true front src/resources/js/public-api.json
expect 'documentation and front end' false front true front docs/modules/README.md src/resources/js/app.ts
expect 'a service' true all false php src/app/Infrastructure/Services/TimezoneService.php
expect 'a migration and its test' true all false php src/database/migrations/2026_12_01_000001_x.php src/tests/Feature/XTest.php
expect 'translations' true all false php src/lang/es/filament.php
expect 'help guides are product content' true all false php src/resources/knowledge/es/site/x.md
expect 'generator stubs' true all false php src/stubs/modules/model.stub
expect 'routes, config and bootstrap' true all false php src/routes/web.php src/config/app.php src/bootstrap/app.php
expect 'a panel resource' true all true php src/app/Filament/Resources/EventResource.php
expect 'a Blade view' true all true php src/resources/views/app.blade.php
expect 'PHP and front end' true all true full src/app/Models/X.php src/resources/js/app.ts
expect 'PHP and documentation' true all false php src/app/Models/X.php docs/x.md
expect 'Composer lock' true all true full src/composer.lock
expect 'npm packages' true all true full src/package.json src/package-lock.json
expect 'build configuration' true all true full src/vite.config.ts
expect 'workflows' true all true full .github/workflows/ci.yml
expect 'CI scripts' true all true full .github/scripts/ci-blocks.sh
expect 'the PHPUnit configuration' true all true full src/phpunit.xml
expect 'Docker' true all true full docker/dev/Dockerfile
expect 'public files' true all true full src/public/robots.txt
expect 'a README outside the root' true all true full src/README.md
expect 'an unknown path among documentation' true all true full docs/x.md something/new.txt
expect 'a front-end lookalike outside src' true all true full resources/js/app.ts
expect 'an empty diff' true all true full

LAYOUT=module
expect 'documentation' false none false docs README.md docs/usage.md
expect 'a component' false front true front resources/js/components/TableCard.vue
expect 'locales and styles' false front true front resources/js/locales/es.ts resources/css/module.css
expect 'a service' true all false php src/Infrastructure/Services/TableService.php
expect 'a panel resource has no panel rule' true all false php src/Filament/Resources/TableResource.php
expect 'migrations, routes, config and translations' true all false php database/migrations/x.php routes/web.php config/settings.php lang/es/tables.php
expect 'tests and the PHPUnit configuration' true all false php tests/Feature/XTest.php phpunit.xml
expect 'views and help guides' true all false php resources/views/x.blade.php resources/knowledge/es/site/x.md
expect 'PHP and front end' true all true full src/X.php resources/js/app.ts
expect 'the manifest' true all true full module.json
expect 'npm packages' true all true full package.json package-lock.json
expect 'build and test configuration' true all true full vite.config.ts vitest.config.ts tsconfig.json
expect 'workflows' true all true full .github/workflows/tests.yml
expect 'a path outside the module blocks' true all true full app/Models/X.php
expect 'an empty diff' true all true full

if ! printf 'docs/x.md\n' | bash "${SCRIPT}" --layout=other > /dev/null 2>&1; then :; else
    echo "::error::ci-blocks.sh accepted an unknown layout"
    failures=$((failures + 1))
fi

if [ "${failures}" -gt 0 ]; then
    echo "::error::${failures} case(s) of ci-blocks.sh failed"
    exit 1
fi
echo "ci-blocks.sh: every case passed"
