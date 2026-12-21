<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * What one source did with a person's data (core#1055), with the source's key, label and owner (null for the core).
 */
final readonly class PersonalDataSourceErasureDTO
{
    public function __construct(
        public string $key,
        public string $label,
        public ?string $module,
        public PersonalDataErasureDTO $erasure,
    ) {}
}
