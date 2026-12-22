<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

use App\Application\PeriodActivities\Enums\PeriodActivitiesOutcome;
use App\Domain\PeriodActivities\ValueObjects\PeriodActivitySourceType;

/**
 * What every registered source answered for a period (core#1021), one result per type, so one that
 * failed never costs the others. A source that cannot even be asked (it does not build, or its type
 * is not its owner's) has no type to answer under: its module is listed as unavailable instead, and so is
 * a module that should be running and is not, whose sources never registered.
 */
final readonly class PeriodActivitiesResultDTO
{
    /**
     * @param  list<PeriodActivitySourceResultDTO>  $sources  each type once, sorted by type
     * @param  list<string>  $unavailableModules  modules (`core` for the core) with a source that cannot be asked, or enabled and not loaded, sorted
     * @param  bool  $modulesUnreadable  which modules should be running could not be read, so any of them may be broken
     * @param  list<string>  $inactiveModules  installed modules that do not run on purpose (disabled) or are refused as incompatible, sorted; whether they had activities is not known
     * @param  list<string>  $uninstalledModules  modules uninstalled leaving their data (core#1070), by the name people read, sorted; whether they had activities is not known
     */
    public function __construct(
        public array $sources,
        public array $unavailableModules = [],
        public bool $modulesUnreadable = false,
        public array $inactiveModules = [],
        public array $uninstalledModules = [],
    ) {}

    public function find(string $type): ?PeriodActivitySourceResultDTO
    {
        return array_find($this->sources, static fn (PeriodActivitySourceResultDTO $source): bool => $source->type === $type);
    }

    /**
     * What became of a type, also of one kept from an earlier reading that no longer comes: Missing
     * when nobody registers it, but Failed while its module is unavailable, since it may be the
     * source that cannot be asked, and while the modules themselves cannot be read.
     */
    public function outcomeOf(string $type): PeriodActivitiesOutcome
    {
        $source = $this->find($type);
        if ($source instanceof PeriodActivitySourceResultDTO) {
            return $source->outcome;
        }

        return $this->modulesUnreadable || in_array(PeriodActivitySourceType::tryFrom($type)?->owner(), $this->unavailableModules, true)
            ? PeriodActivitiesOutcome::Failed
            : PeriodActivitiesOutcome::Missing;
    }

    /**
     * Whether everything that should have answered did. True without any source (ask outcomeOf() for
     * a type), and also with inactive or uninstalled modules: they are not failing, and most have nothing to do with
     * activities, so a report names them next to the answer instead.
     */
    public function isComplete(): bool
    {
        return ! $this->modulesUnreadable
            && $this->unavailableModules === []
            && array_all($this->sources, static fn (PeriodActivitySourceResultDTO $source): bool => $source->isRead());
    }
}
