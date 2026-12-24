<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Text\PolicyText;

/**
 * One line a module adds to a list of the privacy policy (core#1278): an item of the retention periods
 * (section 7), of the recipients (8), a paragraph of the international transfers (9) or a sentence of what
 * happens when somebody leaves (10). Inline text, retention labels allowed.
 */
final readonly class PolicyLineDTO
{
    public const int MAX_LENGTH = 800;

    public const int DEFAULT_ORDER = 100;

    public function __construct(
        public string $text,
        public int $order = self::DEFAULT_ORDER,
    ) {
        PolicyText::inline($text, self::MAX_LENGTH, 'A policy line');
    }
}
