<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\Enums\PersonalDataReadOutcome;

/**
 * A person's data from every source (core#1055), sorted by key, empty ones included. Read only when
 * every source answered: otherwise there is nothing at all, never part of it, and `$failedSources`
 * names what failed. `$inactiveModules` names the installed modules not running now: whatever they
 * keep is not in the export, and the person must be told so.
 * `$undeclaredModules` names the running modules that offer no source and do not say they keep
 * nothing about people (core#1083): they may keep data this answer does not cover.
 */
final readonly class PersonalDataExportsResultDTO
{
    /**
     * @param  list<PersonalDataSourceExportDTO>  $exports
     * @param  list<string>  $failedSources  source keys, or classes when no key could be read; `modules` when the installed modules could not be read
     * @param  list<string>  $inactiveModules  modules not running now or uninstalled leaving their data, whose data was left out
     * @param  list<string>  $undeclaredModules  running modules that did not say what they keep
     */
    private function __construct(
        public PersonalDataReadOutcome $outcome,
        public array $exports,
        public array $failedSources,
        public array $inactiveModules,
        public array $undeclaredModules,
    ) {}

    /**
     * @param  list<PersonalDataSourceExportDTO>  $exports
     * @param  list<string>  $inactiveModules  modules not running now or uninstalled leaving their data: their data is not in the answer
     * @param  list<string>  $undeclaredModules  running modules that did not say what they keep
     */
    public static function read(array $exports, array $inactiveModules = [], array $undeclaredModules = []): self
    {
        return new self(PersonalDataReadOutcome::Read, $exports, [], $inactiveModules, $undeclaredModules);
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
