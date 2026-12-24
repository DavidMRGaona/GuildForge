<?php

declare(strict_types=1);

namespace App\Application\Mail\DTOs;

/**
 * A registered source of titles (core#1229): the class (or container id) to build it from and the
 * module it belongs to. Never an instance.
 */
final readonly class MailSubjectTitleSourceRegistrationDTO
{
    public function __construct(
        public string $class,
        public string $module,
    ) {}
}
