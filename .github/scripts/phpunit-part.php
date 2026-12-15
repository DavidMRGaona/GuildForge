<?php

declare(strict_types=1);

/*
 * Writes a PHPUnit configuration that runs one part of a suite, so CI can run the parts on
 * separate machines at the same time.
 *
 * Usage, from the host's src/ directory:
 *   php ../.github/scripts/phpunit-part.php [--configuration=<phpunit.xml>] [--allow-empty] [--select=front] <part> <parts> <output.xml>
 *
 * The configuration is the core's phpunit.xml by default, or a module's
 * (--configuration=modules/<name>/phpunit.xml, run with the host's vendor/ like the suite itself).
 * The test files are the ones PHPUnit itself finds with that configuration (--list-test-files), so
 * a new test directory or suite is picked up without touching this script. They are sorted by path
 * and dealt out in turn: every part gets about as many files of each directory, and the same files
 * land in the same part on every machine. The output is the configuration with its test suites
 * replaced by one suite listing that part's files; it is written next to the configuration, whose
 * paths are relative to it. ../.github/scripts/check-phpunit-parts.sh checks that the parts
 * together run every test exactly once.
 *
 * A part gets no files only when there are fewer files than parts. That is an error unless
 * --allow-empty is given (modules, some of which have only a few test files): the part then writes
 * no output, and removes an output left by an earlier run, so the caller runs nothing.
 *
 * --select=front keeps only the test files whose code reads the front end, before dealing them
 * out: the ones that name its files or folders (resources/js, resources/css, resource_path('js…'),
 * .vue and .ts files, locales/, public-api) or check Inertia pages (assertInertia, ->component(),
 * which fail when the page's .vue file is missing). CI runs them for a diff that only changes the
 * front end (ci-blocks.sh). The pattern lives in src/scripts/front-end-test-pattern.php, shared
 * with local runs (src/scripts/test-changed.php). The selection is worked out from the tests' code
 * on every run, so a new test of that kind is picked up without touching anything. An empty
 * selection is an error unless --allow-empty is given: in the core it would mean the patterns
 * stopped matching.
 */

function fail(string $message): never
{
    fwrite(STDERR, "::error::{$message}\n");
    exit(1);
}

const USAGE = 'Usage: php ../.github/scripts/phpunit-part.php [--configuration=<phpunit.xml>] [--allow-empty] [--select=front] <part> <parts> <output.xml>';

$configuration = 'phpunit.xml';
$allowEmpty = false;
$selectFront = false;
$positional = [];
foreach (array_slice(array_values(array_filter((array) ($_SERVER['argv'] ?? []), is_string(...))), 1) as $argument) {
    if (str_starts_with($argument, '--configuration=')) {
        $configuration = substr($argument, strlen('--configuration='));
    } elseif ($argument === '--allow-empty') {
        $allowEmpty = true;
    } elseif ($argument === '--select=front') {
        $selectFront = true;
    } elseif (str_starts_with($argument, '--')) {
        fail("Unknown option '{$argument}'. ".USAGE);
    } else {
        $positional[] = $argument;
    }
}
if (count($positional) !== 3) {
    fail(USAGE);
}
[$partArgument, $partsArgument, $output] = $positional;

$part = filter_var($partArgument, FILTER_VALIDATE_INT);
$parts = filter_var($partsArgument, FILTER_VALIDATE_INT);

if ($parts === false || $parts < 1 || $part === false || $part < 1 || $part > $parts) {
    fail("Invalid part '{$partArgument}' of '{$partsArgument}': it must be a number from 1 to the number of parts");
}

// The core's phpunit.xml or a module's, as a relative path without any way out of src/
if (preg_match('#^(modules/[a-z0-9-]+/)?phpunit\.xml$#', $configuration) !== 1) {
    fail("Invalid configuration '{$configuration}': it must be phpunit.xml or modules/<name>/phpunit.xml");
}

// A bare file name: the copy must sit next to the configuration, and must never replace it
if (preg_match('/^[A-Za-z0-9._-]+\.xml$/', $output) !== 1 || $output === 'phpunit.xml' || $output === 'phpunit.xml.dist') {
    fail("Invalid output '{$output}': it must be a file name ending in .xml, other than phpunit.xml");
}

$root = getcwd();
if ($root === false || ! is_file($root.'/'.$configuration) || ! is_file($root.'/vendor/bin/phpunit')) {
    fail("Run it from the directory that holds vendor/, with the Composer dependencies installed and {$configuration} in place");
}

// The directory the configuration's paths are relative to, as PHPUnit prints the files under it
$base = realpath(dirname($root.'/'.$configuration));
if ($base === false) {
    fail("Could not resolve the directory of {$configuration}");
}
$target = $base.'/'.$output;

// Xdebug in develop mode makes PHPUnit stop with a warning before listing anything
$process = proc_open(
    [PHP_BINARY, 'vendor/bin/phpunit', '--configuration='.$configuration, '--list-test-files'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $root,
    ['XDEBUG_MODE' => 'off'] + getenv(),
);
if (! is_resource($process)) {
    fail('Could not run PHPUnit to list the test files');
}
$listing = stream_get_contents($pipes[1]);
$errors = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$status = proc_close($process);

if ($status !== 0 || $listing === false) {
    fail("PHPUnit could not list the test files (exit {$status}): ".trim((string) $errors));
}

$files = [];
foreach (explode("\n", $listing) as $line) {
    if (! str_starts_with($line, ' - ')) {
        continue;
    }
    $path = substr($line, 3);
    $real = realpath($path);
    if ($real === false || ! str_starts_with($real, $base.'/')) {
        fail("PHPUnit listed a test file outside {$base}: {$path}");
    }
    $files[] = substr($real, strlen($base) + 1);
}

$files = array_values(array_unique($files));
if ($files === []) {
    fail("PHPUnit listed no test files with {$configuration}");
}
sort($files, SORT_STRING);

if ($selectFront) {
    $patternFile = $root.'/scripts/front-end-test-pattern.php';
    $frontEndPattern = is_file($patternFile) ? require $patternFile : null;
    if (! is_string($frontEndPattern) || @preg_match($frontEndPattern, '') === false) {
        fail("Could not read the front-end test pattern from {$patternFile}");
    }
    $listed = count($files);
    $files = array_values(array_filter($files, static function (string $file) use ($base, $frontEndPattern): bool {
        $code = file_get_contents($base.'/'.$file);
        if ($code === false) {
            fail("Could not read the test file {$file}");
        }

        return preg_match($frontEndPattern, $code) === 1;
    }));
    if ($files === []) {
        if (! $allowEmpty) {
            fail("No test file of the {$listed} listed reads the front end: the patterns of --select=front no longer match anything, so they need updating");
        }
        if (file_exists($target) && ! unlink($target)) {
            fail("Could not remove the {$output} of an earlier run");
        }
        echo "No test file of the {$listed} listed reads the front end, so it runs nothing\n";
        exit(0);
    }
    echo count($files)." of {$listed} test files read the front end\n";
}

$selected = [];
foreach ($files as $index => $file) {
    if ($index % $parts === $part - 1) {
        $selected[] = $file;
    }
}
if ($selected === []) {
    if (! $allowEmpty) {
        fail("Part {$part} of {$parts} has no test files: there are only ".count($files));
    }
    if (file_exists($target) && ! unlink($target)) {
        fail("Could not remove the {$output} of an earlier run");
    }
    echo "Part {$part} of {$parts} has no test files: there are only ".count($files).", so it runs nothing\n";
    exit(0);
}

$config = new DOMDocument;
$config->preserveWhiteSpace = false;
$config->formatOutput = true;
if (! $config->load($root.'/'.$configuration)) {
    fail("Could not read {$configuration}");
}

$suitesList = $config->getElementsByTagName('testsuites');
$suites = $suitesList->item(0);
if ($suitesList->length !== 1 || $suites === null) {
    fail("{$configuration} must have exactly one <testsuites> element, it has {$suitesList->length}");
}
while ($suites->firstChild !== null) {
    $suites->removeChild($suites->firstChild);
}

$suite = $config->createElement('testsuite');
$suite->setAttribute('name', "Part {$part} of {$parts}");
foreach ($selected as $file) {
    $entry = $config->createElement('file');
    $entry->appendChild($config->createTextNode($file));
    $suite->appendChild($entry);
}
$suites->appendChild($suite);

if ($config->save($target) === false) {
    fail("Could not write {$output}");
}

echo "Part {$part} of {$parts}: ".count($selected).' of '.count($files).' test files, in '.dirname($configuration).'/'."{$output}\n";
