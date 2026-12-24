<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Text\PolicyText;

/**
 * One line a module adds to a list of the privacy policy (core#1278): an item of the retention periods
 * (section 7, which starts with the label in bold, «<strong>Contactos de otras organizaciones:</strong>»),
 * of the recipients (8, which starts with who receives the data), a paragraph of the transfers (9) or a
 * sentence of what happens when somebody leaves (10, which is understood alone, as the core puts it among
 * others). A sentence with a capital and a full stop, inline text, the core's gaps allowed. Kept trimmed.
 */
final readonly class PolicyLineDTO
{
    public const int MAX_LENGTH = 800;

    /** Inside the module */
    public const int DEFAULT_ORDER = 100;

    public string $text;

    public function __construct(
        string $text,
        public int $order = self::DEFAULT_ORDER,
    ) {
        $this->text = PolicyText::inline($text, self::MAX_LENGTH, 'A policy line', sentence: true);
    }
}
