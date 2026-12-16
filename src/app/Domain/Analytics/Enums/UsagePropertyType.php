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

    /** A short text cut to its length; the core's own events only (a search term already filtered) */
    case Text = 'text';

    /** A code name such as a panel resource or action (`[a-z0-9]` words); the core's own events only */
    case Key = 'key';

    public function isCoreOnly(): bool
    {
        return $this === self::Text || $this === self::Key;
    }
}
