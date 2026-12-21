<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * What one source keeps (core#1055): its key, its label, its owner (null for the core) and its categories.
 */
final readonly class PersonalDataSourceDescriptionDTO
{
    /**
     * @param  list<PersonalDataCategoryDTO>  $categories
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $module,
        public array $categories,
    ) {}
}
