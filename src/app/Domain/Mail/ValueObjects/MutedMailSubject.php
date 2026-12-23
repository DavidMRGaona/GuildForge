<?php

declare(strict_types=1);

namespace App\Domain\Mail\ValueObjects;

use DateTimeImmutable;

/**
 * One thing a person muted.
 */
final readonly class MutedMailSubject
{
    /**
     * @param  string|null  $label  Its title now, or the one stored when it was muted if the core cannot read titles of its type; null without either (core#1228).
     * @param  string|null  $typeLabel  Translation key of the kind of thing, as the module gave it.
     */
    public function __construct(
        public string $type,
        public string $id,
        public ?string $label,
        public ?string $typeLabel,
        public DateTimeImmutable $mutedAt,
    ) {}

    public function titled(?string $label): self
    {
        return new self($this->type, $this->id, $label, $this->typeLabel, $this->mutedAt);
    }
}
