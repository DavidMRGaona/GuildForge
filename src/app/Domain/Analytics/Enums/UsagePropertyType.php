<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Enums;

/**
 * What a property of a usage event may hold (core#943). Modules only declare closed values,
 * counts in buckets or yes/no: nothing anybody wrote and nothing that names a record.
 */
enum UsagePropertyType: string
{
    /** One of a closed list of values declared with the event */
    case Choice = 'choice';

    /** A count, sent as its bucket (`0`, `1`, `2-5`, `6-20`, `21+`) */
    case Bucket = 'bucket';

    case Boolean = 'boolean';

    /** A short text cut to its length, never one with `@`, `://`, seven digits or a long word; the core's own events only (a search term already filtered) */
    case Text = 'text';

    /** A closed key such as a filter, its value or a panel resource (`[a-z0-9][a-z0-9_.:-]`); the core's own events only */
    case Key = 'key';

    public function isCoreOnly(): bool
    {
        return $this === self::Text || $this === self::Key;
    }
}
