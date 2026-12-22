<?php

declare(strict_types=1);

namespace App\Application\PeriodActivities\DTOs;

/**
 * A registered period activity source (core#1021): the class (or container id) to build it from and
 * its owner, null for the core. Never an instance.
 */
final readonly class PeriodActivitySourceRegistrationDTO
{
    public function __construct(
        public string $class,
        public ?string $module,
    ) {}
}
