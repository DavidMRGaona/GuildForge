<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Text\PolicyText;

/**
 * One phrase a module puts in a sentence of the privacy policy that lists what several modules do
 * (core#1278). Plain text, lower case at the start (it is read in the middle of a sentence), in the
 * grammatical form the slot asks for. The core joins them.
 */
final readonly class PolicyListItemDTO
{
    public const int MAX_LENGTH = 120;

    public const int DEFAULT_ORDER = 100;

    public function __construct(
        public PolicyListSlot $slot,
        public string $text,
        public int $order = self::DEFAULT_ORDER,
    ) {
        PolicyText::plain($text, self::MAX_LENGTH, 'A policy list item');
    }
}
