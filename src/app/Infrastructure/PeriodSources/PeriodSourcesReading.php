<?php

declare(strict_types=1);

namespace App\Infrastructure\PeriodSources;

/**
 * What asking every source of a period contract gave, before the contract turns it into its own
 * result. `$sources` has each type once, sorted by type; an answer is null when it failed.
 *
 * @template TAnswer
 */
final readonly class PeriodSourcesReading
{
    /**
     * @param  list<array{type: string, label: string, answer: TAnswer|null}>  $sources  the label is the type when it could not be read
     * @param  list<string>  $unavailableModules  modules (`core` for the core) with a source that cannot be asked, or enabled and not loaded, sorted
     * @param  list<string>  $inactiveModules  without the uninstalled ones, sorted
     * @param  list<string>  $uninstalledModules  by the name people read, sorted
     */
    public function __construct(
        public array $sources,
        public array $unavailableModules,
        public bool $modulesUnreadable,
        public array $inactiveModules,
        public array $uninstalledModules,
    ) {}
}
