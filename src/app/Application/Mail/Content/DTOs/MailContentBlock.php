<?php

declare(strict_types=1);

namespace App\Application\Mail\Content\DTOs;

/**
 * A block of an editable mail, ready to send (core#1005): clean HTML on a single line, so the
 * mail's Markdown keeps it whole, and its plain text with links as addresses. Empty when the
 * association removed the module's lines on purpose.
 */
final readonly class MailContentBlock
{
    public function __construct(
        public string $html,
        public string $text,
    ) {}

    public function isEmpty(): bool
    {
        return trim($this->text) === '' && ! str_contains($this->html, '<img');
    }
}
