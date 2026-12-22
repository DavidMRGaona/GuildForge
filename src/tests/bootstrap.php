<?php

declare(strict_types=1);

use Tests\Support\Testing\ParatestProcessFiles;
use Tests\Support\Testing\XdebugDevelopModeGuard;

require __DIR__.'/../vendor/autoload.php';

// Module suites load this bootstrap too, so the guard covers them
$xdebugProblem = XdebugDevelopModeGuard::problem(XdebugDevelopModeGuard::activeModes());
if ($xdebugProblem !== null) {
    fwrite(STDERR, $xdebugProblem.PHP_EOL);

    exit(1);
}

// Clear cached config to prevent stale Docker paths (/var/www/html)
$configCache = __DIR__.'/../bootstrap/cache/config.php';
if (is_file($configCache)) {
    @unlink($configCache);
}

// Clear stale compiled views, and give each process of a direct paratest run its own files
foreach (ParatestProcessFiles::prepare(__DIR__.'/../storage/framework', $_SERVER) as $name => $path) {
    putenv($name.'='.$path);
    $_ENV[$name] = $_SERVER[$name] = $path;
}
