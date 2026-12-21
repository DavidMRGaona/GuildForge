<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * One lookup of the registry (core#1055): what it offers and what it could not offer, read
 * together. A class that fails to build is tried again on the next lookup, so asking for each half
 * apart could leave it out of both and answer for every source without it.
 */
final readonly class PersonalDataSourceSetDTO
{
    /**
     * @param  list<PersonalDataSourceRegistrationDTO>  $sources  sorted by key
     * @param  list<string>  $unavailable  keys of duplicated sources and classes of the rest, sorted
     */
    public function __construct(
        public array $sources,
        public array $unavailable,
    ) {}

    public function isComplete(): bool
    {
        return $this->unavailable === [];
    }

    public function find(string $key): ?PersonalDataSourceRegistrationDTO
    {
        foreach ($this->sources as $source) {
            if ($source->key === $key) {
                return $source;
            }
        }

        return null;
    }
}
