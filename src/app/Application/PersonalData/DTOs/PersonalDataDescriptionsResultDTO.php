<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\Enums\PersonalDataReadOutcome;

/**
 * Every source's description (core#1055), sorted by key. Read only when every source described itself; otherwise there are none and `$failedSources` names what failed.
 */
final readonly class PersonalDataDescriptionsResultDTO
{
    /**
     * @param  list<PersonalDataSourceDescriptionDTO>  $sources
     * @param  list<string>  $failedSources  source keys, or classes when no key could be read
     */
    private function __construct(
        public PersonalDataReadOutcome $outcome,
        public array $sources,
        public array $failedSources,
    ) {}

    /**
     * @param  list<PersonalDataSourceDescriptionDTO>  $sources
     */
    public static function read(array $sources): self
    {
        return new self(PersonalDataReadOutcome::Read, $sources, []);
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
