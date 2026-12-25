<?php

declare(strict_types=1);

namespace App\Domain\Analytics\ValueObjects;

use App\Domain\Legal\Exceptions\InvalidPolicyPieceException;
use App\Domain\Legal\Text\PolicyText;

/**
 * A datum about the analytics tool that the privacy policy names (core#1306): its name, where it is hosted,
 * the provider that serves it. Plain text on one line and short, never markup or a gap: it is written into a
 * legal text. Anything else is not a datum, so the policy says nothing about it.
 */
final class AnalyticsToolText
{
    public const int MAX_LENGTH = 80;

    /**
     * The text, trimmed, or null when it is empty or not valid.
     */
    public static function from(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return PolicyText::plain((string) preg_replace('/\s+/u', ' ', trim($value)), self::MAX_LENGTH, 'A datum of the analytics tool');
        } catch (InvalidPolicyPieceException) {
            return null;
        }
    }

    public static function isValid(?string $value): bool
    {
        return $value === null || trim($value) === '' || self::from($value) !== null;
    }
}
