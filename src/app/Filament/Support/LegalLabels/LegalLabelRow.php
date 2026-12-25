<?php

declare(strict_types=1);

namespace App\Filament\Support\LegalLabels;

/**
 * One label of the table «Datos que se rellenan solos» (core#1306): what it is, what it would show now
 * (plain text, the view escapes it) and, when there is nothing to show, what is missing and where to put it.
 */
final readonly class LegalLabelRow
{
    public function __construct(
        /** As written in a text: `{{nombre}}` */
        public string $token,
        public string $description,
        /** What the page would show now, in plain text; null when there is nothing to show */
        public ?string $value,
        /** Shown when the value is missing: what is missing */
        public ?string $missing = null,
        /** Where it is filled in, only when whoever looks may open it */
        public ?string $link = null,
        public ?string $linkLabel = null,
    ) {}

    public function isMissing(): bool
    {
        return $this->value === null;
    }
}
