<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * What one source hands over of a person (core#1055), with the source's key, label and owner (null for the core). An empty export (`$export->isEmpty()`) means it keeps nothing of them.
 */
final readonly class PersonalDataSourceExportDTO
{
    public function __construct(
        public string $key,
        public string $label,
        public ?string $module,
        public PersonalDataExportDTO $export,
    ) {}
}
