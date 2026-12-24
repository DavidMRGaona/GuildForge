<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Text\PolicyText;

/**
 * One phrase a module puts in a gap of the privacy policy (core#1278). Plain text on one line, lower case at
 * the start (it is read in the middle of a sentence), no full stop, in the grammatical form the slot asks for,
 * and the slot's common phrase when it has one. A phrase said by several modules is said once. Kept trimmed.
 */
final readonly class PolicyListItemDTO
{
    public const int MAX_LENGTH = 120;

    /** Inside the module */
    public const int DEFAULT_ORDER = 100;

    public string $text;

    public function __construct(
        public PolicyListSlot $slot,
        string $text,
        public int $order = self::DEFAULT_ORDER,
    ) {
        $this->text = PolicyText::phrase($text, self::MAX_LENGTH, 'A phrase of the slot '.$slot->value);
    }
}
