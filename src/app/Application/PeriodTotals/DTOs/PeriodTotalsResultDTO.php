<?php

declare(strict_types=1);

namespace App\Application\PeriodTotals\DTOs;

use App\Application\PeriodTotals\Enums\PeriodTotalsOutcome;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;

/**
 * What every registered source answered for a period (core#1333), one result per type, so one that
 * failed never costs the others. The modules in it mean the same as in PeriodActivitiesResultDTO.
 */
final readonly class PeriodTotalsResultDTO
{
    /**
     * @param  list<PeriodTotalsSourceResultDTO>  $sources  each type once, sorted by type
     * @param  list<string>  $unavailableModules  modules with a source that cannot be asked, or enabled and not loaded, sorted
     * @param  bool  $modulesUnreadable  which modules should be running could not be read, so any of them may be broken
     * @param  list<string>  $inactiveModules  installed modules that are disabled or refused as incompatible, sorted; whether they had anything to count is not known
     * @param  list<string>  $uninstalledModules  modules uninstalled leaving their data (core#1070), by the name people read, sorted
     */
    public function __construct(
        public array $sources,
        public array $unavailableModules = [],
        public bool $modulesUnreadable = false,
        public array $inactiveModules = [],
        public array $uninstalledModules = [],
    ) {}

    public function find(string $type): ?PeriodTotalsSourceResultDTO
    {
        return array_find($this->sources, static fn (PeriodTotalsSourceResultDTO $source): bool => $source->type === $type);
    }

    /**
     * What became of a type, also of one kept from an earlier reading that no longer comes: Missing
     * when nobody registers it, but Failed while its module is unavailable or the modules cannot be
     * read, since it may be the source that cannot be asked.
     */
    public function outcomeOf(string $type): PeriodTotalsOutcome
    {
        return $this->find($type)->outcome ?? ($this->modulesUnreadable || in_array(SiteBlockKey::tryFrom($type)?->owner(), $this->unavailableModules, true)
            ? PeriodTotalsOutcome::Failed
            : PeriodTotalsOutcome::Missing);
    }

    /**
     * Whether everything that should have answered did. Inactive and uninstalled modules do not make
     * it false: they are not failing, and a report names them next to the figures instead.
     */
    public function isComplete(): bool
    {
        return ! $this->modulesUnreadable
            && $this->unavailableModules === []
            && array_all($this->sources, static fn (PeriodTotalsSourceResultDTO $source): bool => $source->isRead());
    }
}
