<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\Enums\PersonalDataReadOutcome;

/**
 * Every source's description (core#1055), sorted by key. Read only when every source described
 * itself; otherwise there are none and `$failedSources` names what failed. `$inactiveModules` names
 * the installed modules not running now: what they keep is not described, never silently.
 * `$undeclaredModules` names the running modules that offer no source and do not say they keep
 * nothing about people (core#1083): they may keep data this answer does not cover.
 */
final readonly class PersonalDataDescriptionsResultDTO
{
    /**
     * @param  list<PersonalDataSourceDescriptionDTO>  $sources
     * @param  list<string>  $failedSources  source keys, or classes when no key could be read; `modules` when the installed modules could not be read
     * @param  list<string>  $inactiveModules  modules not running now or uninstalled leaving their data, whose data was left out
     * @param  list<string>  $undeclaredModules  running modules that did not say what they keep
     */
    private function __construct(
        public PersonalDataReadOutcome $outcome,
        public array $sources,
        public array $failedSources,
        public array $inactiveModules,
        public array $undeclaredModules,
    ) {}

    /**
     * @param  list<PersonalDataSourceDescriptionDTO>  $sources
     * @param  list<string>  $inactiveModules  modules not running now or uninstalled leaving their data: their data is not in the answer
     * @param  list<string>  $undeclaredModules  running modules that did not say what they keep
     */
    public static function read(array $sources, array $inactiveModules = [], array $undeclaredModules = []): self
    {
        return new self(PersonalDataReadOutcome::Read, $sources, [], $inactiveModules, $undeclaredModules);
    }

    /**
     * @param  list<string>  $failedSources
     */
    public static function failed(array $failedSources): self
    {
        return new self(PersonalDataReadOutcome::Failed, [], array_values(array_unique($failedSources)), [], []);
    }

    public function isRead(): bool
    {
        return $this->outcome === PersonalDataReadOutcome::Read;
    }
}
