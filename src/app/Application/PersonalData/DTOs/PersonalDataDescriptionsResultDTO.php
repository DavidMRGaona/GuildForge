<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\Enums\PersonalDataReadOutcome;

/**
 * Every source's description (core#1055), sorted by key. Read only when every source described
 * itself; otherwise there are none and `$failedSources` names what failed. `$inactiveModules` names
 * the installed modules not running now: what they keep is not described, never silently.
 */
final readonly class PersonalDataDescriptionsResultDTO
{
    /**
     * @param  list<PersonalDataSourceDescriptionDTO>  $sources
     * @param  list<string>  $failedSources  source keys, or classes when no key could be read; `modules` when the installed modules could not be read
     * @param  list<string>  $inactiveModules  installed modules not running now, whose data was left out
     */
    private function __construct(
        public PersonalDataReadOutcome $outcome,
        public array $sources,
        public array $failedSources,
        public array $inactiveModules,
    ) {}

    /**
     * @param  list<PersonalDataSourceDescriptionDTO>  $sources
     * @param  list<string>  $inactiveModules  installed modules not running now: their data is not in the answer
     */
    public static function read(array $sources, array $inactiveModules = []): self
    {
        return new self(PersonalDataReadOutcome::Read, $sources, [], $inactiveModules);
    }

    /**
     * @param  list<string>  $failedSources
     */
    public static function failed(array $failedSources): self
    {
        return new self(PersonalDataReadOutcome::Failed, [], array_values(array_unique($failedSources)), []);
    }

    public function isRead(): bool
    {
        return $this->outcome === PersonalDataReadOutcome::Read;
    }
}
