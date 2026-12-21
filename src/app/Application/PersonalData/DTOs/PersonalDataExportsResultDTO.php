<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\Enums\PersonalDataReadOutcome;

/**
 * A person's data from every source (core#1055), sorted by key, empty ones included. Read only when
 * every source answered: otherwise there is nothing at all, never part of it, and `$failedSources`
 * names what failed. `$inactiveModules` names the installed modules not running now: whatever they
 * keep is not in the export, and the person must be told so.
 */
final readonly class PersonalDataExportsResultDTO
{
    /**
     * @param  list<PersonalDataSourceExportDTO>  $exports
     * @param  list<string>  $failedSources  source keys, or classes when no key could be read; `modules` when the installed modules could not be read
     * @param  list<string>  $inactiveModules  installed modules not running now, whose data was left out
     */
    private function __construct(
        public PersonalDataReadOutcome $outcome,
        public array $exports,
        public array $failedSources,
        public array $inactiveModules,
    ) {}

    /**
     * @param  list<PersonalDataSourceExportDTO>  $exports
     * @param  list<string>  $inactiveModules  installed modules not running now: their data is not in the answer
     */
    public static function read(array $exports, array $inactiveModules = []): self
    {
        return new self(PersonalDataReadOutcome::Read, $exports, [], $inactiveModules);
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
