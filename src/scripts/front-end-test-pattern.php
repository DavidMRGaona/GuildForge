<?php

declare(strict_types=1);

/*
 * What a PHP test file's code holds when it reads the front end: it names its files or folders
 * (resources/js, resources/css, resource_path('js…'), .vue and .ts files, locales/, public-api)
 * or checks Inertia pages (assertInertia, ->component(), which fail when the page's .vue file is
 * missing). Such a test can fail when only the front end changes.
 *
 * One pattern for CI (../.github/scripts/phpunit-part.php --select=front) and for local runs
 * (scripts/test-changed.php), so both pick the same tests. Returned by `require`.
 */

return '~resources/(?:js|css)/|resource_path\(\s*[\'"](?:js|css)\b|\.(?:vue|ts)[\'"]|locales/|public-api|assertInertia|->component\(~';
