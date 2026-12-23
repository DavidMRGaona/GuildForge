<?php

declare(strict_types=1);

namespace App\Application\Modules\DTOs;

/**
 * Modules with data of their own that this process does not run, read at one moment (core#1055).
 * `$inactive`: installed, but disabled or refused as incompatible, by their module name, and those of
 * `$uninstalled`.
 * `$uninstalled`: uninstalled leaving data that may be about people (core#1070), by the name people
 * read: the module is no longer there to be looked up.
 * `$broken`: enabled and compatible, yet not loaded (its provider is missing or threw while it
 * booted, or the module was enabled after this process started): something to fix.
 */
final readonly class ModulesNotRunningDTO
{
    /**
     * @param  list<string>  $inactive  sorted
     * @param  list<string>  $broken  module names, sorted
     * @param  list<string>  $uninstalled  sorted, all of them in `$inactive` too
     */
    public function __construct(
        public array $inactive,
        public array $broken,
        public array $uninstalled = [],
    ) {}
}
