<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\Enums\PersonalDataReadOutcome;

/**
 * What every source did with a person's data (core#1055), sorted by key. Read only when every source erased: otherwise nothing was kept in the database (all or nothing), and `$failedSources` names what failed.
 */
final readonly class PersonalDataErasuresResultDTO
{
    /**
     * @param  list<PersonalDataSourceErasureDTO>  $erasures
     * @param  list<string>  $failedSources  source keys, or classes when no key could be read
     */
    private function __construct(
        public PersonalDataReadOutcome $outcome,
        public array $erasures,
        public array $failedSources,
    ) {}

    /**
     * @param  list<PersonalDataSourceErasureDTO>  $erasures
     */
    public static function read(array $erasures): self
    {
        return new self(PersonalDataReadOutcome::Read, $erasures, []);
    }

    /**
     * @param  list<string>  $failedSources
     */
    public static function failed(array $failedSources): self
    {
        return new self(PersonalDataReadOutcome::Failed, [], array_values(array_unique($failedSources)));
    }

    public function isRead(): bool
    {
        return $this->outcome === PersonalDataReadOutcome::Read;
    }
}
