<?php

declare(strict_types=1);

namespace App\Application\SiteNotifications\DTOs;

/**
 * A registered source of named people (core#1216): the class (or container id) to build it from and the
 * module it belongs to. Never an instance.
 */
final readonly class NamedPeopleSourceRegistrationDTO
{
    public function __construct(
        public string $class,
        public string $module,
    ) {}
}
