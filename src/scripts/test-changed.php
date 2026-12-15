<?php

declare(strict_types=1);

/*
 * Runs the tests a local change is likely to break, before pushing: `make test-changed` (the core)
 * and `make test-changed MODULE=<name>`. CI still runs everything the change can break before it
 * is merged, so this selection may be approximate; it is only a quicker check first.
 *
 * Usage, from the host's src/ directory (inside the PHP container), with the changed paths on
 * standard input as scripts/changed-files.sh prints them:
 *   php scripts/test-changed.php [--module=<name>] [--dry-run] [--root=<src directory>]
 *
 * Paths are read from the core's root (src/app/…) or, with --module, from the module's root
 * (src/…, tests/…). Each one selects test files of the suites its phpunit.xml declares:
 *
 *   a test file                    itself
 *   a PHP class (also deleted)     <Class>Test.php, the tests that name its fully qualified name
 *                                  (use, ::class) and those that name the …Interface interfaces
 *                                  it implements, since tests often ask the container for those
 *   the front end                  the PHP tests that read it (scripts/front-end-test-pattern.php,
 *                                  the same pattern CI uses); Vitest is the Makefile's
 *   help guides                    the tests under a Knowledge folder or naming resources/knowledge
 *   stubs/                         the tests that name stubs
 *   documentation                  nothing
 *
 * A change to the base (service providers, middleware, the date base, bootstrap/, config/,
 * routes/, lang/, views, migrations, dependencies, build and test configuration, or any path no
 * rule covers) can break any test: the related tests still run, and a warning at the end
 * recommends the whole suite (`make test`).
 *
 * The selection is written as phpunit.changed.xml next to the phpunit.xml (removed afterwards)
 * and run with artisan test, in parallel when it is large. --dry-run prints it instead, one
 * "<kind> <path>" line per entry (test, base, front), and runs nothing.
 *
 * docs/ci-and-tests.md explains how this fits with what CI runs.
 */

const TEST_CHANGED_PARALLEL_FROM = 10;
const TEST_CHANGED_PROCESSES = 4;

function testChangedFail(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(2);
}

/**
 * Whether a path, relative to the directory that holds phpunit.xml, is part of the base.
 */
function testChangedIsBase(string $path, bool $module): bool
{
    $prefixes = $module
        ? ['database/migrations/', 'config/', 'routes/', 'lang/', 'resources/views/']
        : [
            'app/Providers/', 'app/Http/Middleware/', 'app/Modules/', 'app/Infrastructure/Time/',
            'database/migrations/', 'config/', 'bootstrap/', 'routes/', 'lang/', 'resources/views/',
            'tests/Support/',
        ];
    $files = $module
        ? []
        : [
            'app/Http/Kernel.php',
            'app/Infrastructure/Persistence/Eloquent/Concerns/StoresInstantsInStorageTimezone.php',
            'app/Infrastructure/Services/TimezoneService.php',
            'app/Application/Services/TimezoneServiceInterface.php',
            'tests/TestCase.php',
            'tests/bootstrap.php',
        ];

    if (in_array($path, $files, true)) {
        return true;
    }
    if ($module && preg_match('~^src/[^/]+ServiceProvider\.php$~', $path) === 1) {
        return true;
    }
    foreach ($prefixes as $prefix) {
        if (str_starts_with($path, $prefix)) {
            return true;
        }
    }

    return false;
}

/**
 * The test files of the suites a PHPUnit configuration declares, relative to its directory.
 *
 * @return list<string>
 */
function testChangedTestFiles(string $configFile): array
{
    $config = new DOMDocument;
    if (! @$config->load($configFile)) {
        testChangedFail("Could not read {$configFile}");
    }
    $dir = dirname($configFile);
    $files = [];
    foreach ($config->getElementsByTagName('directory') as $directory) {
        if (! $directory->parentNode instanceof DOMElement || $directory->parentNode->tagName !== 'testsuite') {
            continue;
        }
        $suffix = $directory->getAttribute('suffix') !== '' ? $directory->getAttribute('suffix') : 'Test.php';
        $root = $dir.'/'.trim($directory->textContent);
        if (! is_dir($root)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), $suffix)) {
                $files[] = substr($file->getPathname(), strlen($dir) + 1);
            }
        }
    }
    $files = array_values(array_unique($files));
    sort($files, SORT_STRING);

    return $files;
}

/**
 * What to look for in the tests for a changed PHP file: a regular expression per name, and the
 * test file name of its class.
 *
 * @return array{patterns: list<string>, testName: string}
 */
function testChangedClassNeedles(string $file): array
{
    $name = basename($file, '.php');
    $patterns = [];
    $code = is_file($file) ? (string) file_get_contents($file) : '';

    $namespace = preg_match('~^namespace\s+([A-Za-z0-9_\\\\]+)\s*;~m', $code, $match) === 1 ? $match[1] : null;
    if (preg_match('~^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+([A-Za-z0-9_]+)~m', $code, $match) === 1) {
        $name = $match[1];
    }

    if ($namespace !== null) {
        $patterns[] = '~(?<![\w\\\\])'.preg_quote($namespace.'\\'.$name, '~').'(?!\w)~';
    } else {
        // Deleted, or not a class: look for the bare name
        $patterns[] = '~\b'.preg_quote($name, '~').'\b~';
    }

    if (preg_match('~\b(?:class|enum)\s+'.preg_quote($name, '~').'\b[^{]*?\bimplements\s+([^{]+)~s', $code, $match) === 1) {
        foreach (explode(',', $match[1]) as $interface) {
            $short = trim((string) preg_replace('~^.*\\\\~', '', trim($interface)));
            if (str_ends_with($short, 'Interface') && preg_match('~^\w+$~', $short) === 1) {
                $patterns[] = '~\b'.preg_quote($short, '~').'\b~';
            }
        }
    }

    return ['patterns' => $patterns, 'testName' => $name.'Test.php'];
}

/**
 * The tests a change selects.
 *
 * @param  list<string>  $paths  as changed-files.sh prints them
 * @return array{tests: list<string>, base: list<string>, front: list<string>}
 */
function testChangedSelect(string $dir, array $paths, bool $module, string $frontPattern): array
{
    $configFile = $dir.'/phpunit.xml';
    if (! is_file($configFile)) {
        testChangedFail("{$configFile} not found");
    }
    $tests = testChangedTestFiles($configFile);
    $code = [];
    foreach ($tests as $test) {
        $code[$test] = (string) file_get_contents($dir.'/'.$test);
    }

    $selected = [];
    $base = [];
    $front = [];
    $select = static function (callable $keep) use ($tests, $code, &$selected): void {
        foreach ($tests as $test) {
            if ($keep($test, $code[$test])) {
                $selected[$test] = true;
            }
        }
    };

    foreach ($paths as $original) {
        $path = $original;
        if (! $module) {
            if (str_starts_with($path, 'docs/') || $path === 'README.md') {
                continue;
            }
            if (! str_starts_with($path, 'src/')) {
                $base[] = $original;

                continue;
            }
            $path = substr($path, 4);
        } elseif (str_starts_with($path, 'docs/') || $path === 'README.md') {
            continue;
        }

        $classDirs = $module
            ? ['src/', 'database/factories/', 'database/seeders/', 'tests/']
            : ['app/', 'database/factories/', 'database/seeders/', 'tests/'];
        $inClassDir = false;
        foreach ($classDirs as $classDir) {
            $inClassDir = $inClassDir || str_starts_with($path, $classDir);
        }

        if (str_starts_with($path, 'tests/') && isset($code[$path])) {
            $selected[$path] = true;
        }

        if ($inClassDir && str_ends_with($path, '.php')) {
            $needles = testChangedClassNeedles($dir.'/'.$path);
            $select(static function (string $test, string $testCode) use ($needles): bool {
                if (basename($test) === $needles['testName']) {
                    return true;
                }
                foreach ($needles['patterns'] as $pattern) {
                    if (preg_match($pattern, $testCode) === 1) {
                        return true;
                    }
                }

                return false;
            });
            if (testChangedIsBase($path, $module)) {
                $base[] = $original;
            }

            continue;
        }

        if (str_starts_with($path, 'resources/js/') || str_starts_with($path, 'resources/css/')) {
            $front[] = $original;
            $select(static fn (string $test, string $testCode): bool => preg_match($frontPattern, $testCode) === 1);

            continue;
        }

        if (str_starts_with($path, 'resources/knowledge/')) {
            $select(static fn (string $test, string $testCode): bool => str_contains($test, '/Knowledge/') || str_contains($testCode, 'resources/knowledge'));

            continue;
        }

        if (str_starts_with($path, 'stubs/')) {
            $select(static fn (string $test, string $testCode): bool => str_contains($testCode, 'stubs'));

            continue;
        }

        $base[] = $original;
    }

    $tests = array_keys($selected);
    sort($tests, SORT_STRING);

    return ['tests' => $tests, 'base' => array_values(array_unique($base)), 'front' => $front];
}

/**
 * Writes the selection as a PHPUnit configuration next to phpunit.xml.
 *
 * @param  list<string>  $tests
 */
function testChangedWriteConfig(string $dir, array $tests, string $output): void
{
    $config = new DOMDocument;
    $config->preserveWhiteSpace = false;
    $config->formatOutput = true;
    if (! $config->load($dir.'/phpunit.xml')) {
        testChangedFail("Could not read {$dir}/phpunit.xml");
    }
    $suites = $config->getElementsByTagName('testsuites')->item(0);
    if ($suites === null) {
        testChangedFail("{$dir}/phpunit.xml has no <testsuites>");
    }
    while ($suites->firstChild !== null) {
        $suites->removeChild($suites->firstChild);
    }
    $suite = $config->createElement('testsuite');
    $suite->setAttribute('name', 'Changed');
    foreach ($tests as $test) {
        $entry = $config->createElement('file');
        $entry->appendChild($config->createTextNode($test));
        $suite->appendChild($entry);
    }
    $suites->appendChild($suite);
    if ($config->save($dir.'/'.$output) === false) {
        testChangedFail("Could not write {$dir}/{$output}");
    }
}

/**
 * @param  list<string>  $base
 */
function testChangedWarnAboutBase(array $base, ?string $module): void
{
    if ($base === []) {
        return;
    }
    $shown = array_slice($base, 0, 8);
    fwrite(STDERR, "\nThis change touches the base, which any test can depend on:\n");
    foreach ($shown as $path) {
        fwrite(STDERR, "  - {$path}\n");
    }
    if (count($base) > count($shown)) {
        fwrite(STDERR, '  … and '.(count($base) - count($shown))." more\n");
    }
    fwrite(STDERR, 'Run the whole suite before pushing: make test'.($module === null ? '' : " MODULE={$module}")."\n");
}

/**
 * @param  list<string>  $arguments
 */
function testChangedMain(array $arguments): int
{
    $module = null;
    $dryRun = false;
    $root = getcwd();
    foreach ($arguments as $argument) {
        if (str_starts_with($argument, '--module=')) {
            $module = substr($argument, strlen('--module='));
            if (preg_match('/^[a-z0-9-]+$/', $module) !== 1) {
                testChangedFail("Invalid module name '{$module}'");
            }
        } elseif ($argument === '--dry-run') {
            $dryRun = true;
        } elseif (str_starts_with($argument, '--root=')) {
            $root = substr($argument, strlen('--root='));
        } else {
            testChangedFail("Unknown argument '{$argument}'. Usage: php scripts/test-changed.php [--module=<name>] [--dry-run] [--root=<src directory>]");
        }
    }
    if ($root === false || ! is_dir($root)) {
        testChangedFail('Could not find the src directory');
    }

    $frontPattern = require __DIR__.'/front-end-test-pattern.php';
    if (! is_string($frontPattern)) {
        testChangedFail('Could not read scripts/front-end-test-pattern.php');
    }

    $input = stream_get_contents(STDIN);
    $paths = array_values(array_filter(array_map('trim', explode("\n", (string) $input)), static fn (string $path): bool => $path !== ''));

    $dir = $module === null ? $root : $root.'/modules/'.$module;
    $selection = testChangedSelect($dir, $paths, $module !== null, $frontPattern);

    if ($dryRun) {
        foreach (['tests' => 'test', 'base' => 'base', 'front' => 'front'] as $key => $kind) {
            foreach ($selection[$key] as $path) {
                echo "{$kind} {$path}\n";
            }
        }

        return 0;
    }

    if ($paths === []) {
        echo "Nothing changed against origin/main.\n";

        return 0;
    }
    if ($selection['tests'] === []) {
        echo "No PHP test relates to this change.\n";
        testChangedWarnAboutBase($selection['base'], $module);

        return 0;
    }

    $output = 'phpunit.changed.xml';
    testChangedWriteConfig($dir, $selection['tests'], $output);
    $config = $module === null ? $output : 'modules/'.$module.'/'.$output;
    $count = count($selection['tests']);
    echo "Running {$count} test file".($count === 1 ? '' : 's')." related to the change\n";

    // --parallel goes first, or artisan hands it to PHPUnit; -c rather than --configuration=, which
    // artisan adds again when the run is not parallel and PHPUnit then refuses twice
    $command = [PHP_BINARY, 'artisan', 'test'];
    if ($count >= TEST_CHANGED_PARALLEL_FROM) {
        array_push($command, '--parallel', '--processes='.TEST_CHANGED_PROCESSES);
    }
    array_push($command, '-c', $config);
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $root);
    $status = is_resource($process) ? proc_close($process) : 1;
    @unlink($dir.'/'.$output);

    testChangedWarnAboutBase($selection['base'], $module);

    return $status;
}

exit(testChangedMain(array_slice(array_values(array_filter((array) ($_SERVER['argv'] ?? []), is_string(...))), 1)));
