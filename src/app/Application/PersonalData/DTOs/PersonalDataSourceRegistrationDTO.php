<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

/**
 * What the registry keeps of a personal data source (core#1055): its key, its owner (null for the
 * core) and the class (or container id) to build it from. Never an instance: whoever reads the
 * source builds it in its own request or job.
 */
final readonly class PersonalDataSourceRegistrationDTO
{
    public function __construct(
        public string $key,
        public ?string $module,
        public string $class,
    ) {}
}
