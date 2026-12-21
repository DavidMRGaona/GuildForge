<?php

declare(strict_types=1);

namespace App\Application\Modules\DTOs;

/**
 * Modules with data of their own that this process does not run, read at one moment (core#1055).
 * `$inactive`: installed, but disabled or refused as incompatible, as the panel shows them.
 * `$broken`: enabled and compatible, yet not loaded (its provider is missing or threw while it
 * booted, or the module was enabled after this process started): something to fix.
 */
final readonly class ModulesNotRunningDTO
{
    /**
     * @param  list<string>  $inactive  module names, sorted
     * @param  list<string>  $broken  module names, sorted
     */
    public function __construct(
        public array $inactive,
        public array $broken,
    ) {}
}
