<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Application\PeriodActivities\Enums\PeriodActivitiesOutcome;
use App\Domain\PeriodActivities\ValueObjects\PeriodActivitySourceType;

/**
 * What every registered source answered for a period (core#1021), one result per type, so one that
 * failed never costs the others. A source that cannot even be asked (it does not build, or its type
 * is not its owner's) has no type to answer under: its module is listed as unavailable instead.
 */
final readonly class PeriodActivitiesResultDTO
{
    /**
     * @param  list<PeriodActivitySourceResultDTO>  $sources  each type once, sorted by type
     * @param  list<string>  $unavailableModules  modules (`core` for the core) with a source that cannot be asked, sorted
     */
    public function __construct(
        public array $sources,
        public array $unavailableModules = [],
    ) {}

    public function find(string $type): ?PeriodActivitySourceResultDTO
    {
        return array_find($this->sources, static fn (PeriodActivitySourceResultDTO $source): bool => $source->type === $type);
    }

    /**
     * What became of a type, also of one kept from an earlier reading that no longer comes: Missing
     * when nobody registers it, but Failed while its module has a source that cannot be asked,
     * since it may be that one.
     */
    public function outcomeOf(string $type): PeriodActivitiesOutcome
    {
        $source = $this->find($type);
        if ($source instanceof PeriodActivitySourceResultDTO) {
            return $source->outcome;
        }

        return in_array(PeriodActivitySourceType::tryFrom($type)?->owner(), $this->unavailableModules, true)
            ? PeriodActivitiesOutcome::Failed
            : PeriodActivitiesOutcome::Missing;
    }

    /** Whether every registered source answered. True without any source: ask outcomeOf() for a type */
    public function isComplete(): bool
    {
        return $this->unavailableModules === []
            && array_all($this->sources, static fn (PeriodActivitySourceResultDTO $source): bool => $source->isRead());
    }
}
