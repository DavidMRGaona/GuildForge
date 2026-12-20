<?php

declare(strict_types=1);

namespace App\Application\Mail\Content\DTOs;

/**
 * A placeholder an editable mail offers (core#1005). A link placeholder may be a button's target
 * and always has a value; one that may be empty in some variant says so, for the panel.
 */
final readonly class MailPlaceholderDTO
{
    public function __construct(
        public string $name,
        public string $label,
        public bool $isLink = false,
        public bool $mayBeEmpty = false,
    ) {}
}
