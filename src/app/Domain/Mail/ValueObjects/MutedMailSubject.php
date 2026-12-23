<?php

declare(strict_types=1);

namespace App\Domain\Mail\ValueObjects;

use DateTimeImmutable;

/**
 * One thing a person muted, with the names it had when they muted it.
 */
final readonly class MutedMailSubject
{
    /**
     * @param  string|null  $label  Null when its title could not be read when it was muted (core#1206).
     * @param  string|null  $typeLabel  Translation key of the kind of thing, as the module gave it.
     */
    public function __construct(
        public string $type,
        public string $id,
        public ?string $label,
        public ?string $typeLabel,
        public DateTimeImmutable $mutedAt,
    ) {}
}
