<?php

declare(strict_types=1);

namespace App\Domain\Moderation\ValueObjects;

use App\Domain\Moderation\Exceptions\InvalidDecisionReasonException;
use App\Domain\Text\LinkedPlainText;

/**
 * Why something was decided about somebody, written for that person to read (core#1317). Plain text without
 * control characters or direction marks. Never cut: whoever writes it is told it is too long.
 */
final readonly class DecisionReason
{
    /** Length of the columns that keep it */
    public const int MAX_LENGTH = 500;

    /** Characters that show nothing: spaces of any kind, zero width ones and the letters that are drawn blank */
    private const string BLANK_PATTERN = '/^[\s\p{Z}\p{Cc}\p{Cf}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]*$/u';

    private function __construct(public string $text) {}

    /**
     * @throws InvalidDecisionReasonException
     */
    public static function fromInput(string $input): self
    {
        $text = trim(LinkedPlainText::withoutInvisible($input));

        if (preg_match(self::BLANK_PATTERN, $text) !== 0) {
            throw InvalidDecisionReasonException::blank();
        }

        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw InvalidDecisionReasonException::tooLong(self::MAX_LENGTH);
        }

        return new self($text);
    }

    public static function isReadable(string $input): bool
    {
        return preg_match(self::BLANK_PATTERN, LinkedPlainText::withoutInvisible($input)) === 0;
    }
}
