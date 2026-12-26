<?php

declare(strict_types=1);

namespace App\Application\PeriodSources\DTOs;

/**
 * A registered period source (core#1021, core#1333): the class (or container id) to build it from
 * and its owner, null for the core. Never an instance.
 */
final readonly class PeriodSourceRegistrationDTO
{
    public function __construct(
        public string $class,
        public ?string $module,
    ) {}
}
