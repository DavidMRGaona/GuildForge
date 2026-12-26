<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

/**
 * Counts the labels of the legal pages that could not be worked out and were shown as a sentence instead (core#1286).
 * The page keeps working that way, but a version of a page must not keep that sentence as if it were the text, so
 * whoever keeps one reads the count before and after rendering and refuses when it grew.
 *
 * @internal
 */
final class LabelFailures
{
    private static int $count = 0;

    public static function note(): void
    {
        self::$count++;
    }

    public static function count(): int
    {
        return self::$count;
    }
}
