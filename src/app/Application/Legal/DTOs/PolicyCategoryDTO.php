<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Text\PolicyText;

/**
 * A category of personal data a module adds to section 6 of the privacy policy (core#1278): a line with its
 * own label («Datos de socios») and what it holds, with a capital and a full stop.
 */
final readonly class PolicyCategoryDTO
{
    public const int MAX_LABEL_LENGTH = 60;

    public const int MAX_TEXT_LENGTH = 400;

    /** Inside the module */
    public const int DEFAULT_ORDER = 100;

    public string $label;

    public string $text;

    public function __construct(
        string $label,
        string $text,
        public int $order = self::DEFAULT_ORDER,
    ) {
        $this->label = PolicyText::plain($label, self::MAX_LABEL_LENGTH, 'The label of a policy category');
        $this->text = PolicyText::inline($text, self::MAX_TEXT_LENGTH, 'The text of a policy category', sentence: true);
    }
}
