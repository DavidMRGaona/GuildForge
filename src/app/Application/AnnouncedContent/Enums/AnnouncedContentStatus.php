<?php

declare(strict_types=1);

namespace App\Application\AnnouncedContent\Enums;

/**
 * Whether something announced earlier may still go out (core#1169). Only `Announceable` lets it.
 */
enum AnnouncedContentStatus
{
    /** Its source says it can still be announced */
    case Announceable;

    /** Its source says it cannot: withdrawn, hidden, closed or deleted since */
    case Withdrawn;

    /** Nobody answers for the type: its module is disabled, incompatible or no longer offers it. It does not go out */
    case Missing;

    /** It could not be asked. Nobody knows, so ask again later; it does not go out meanwhile */
    case Failed;

    public function mayGoOut(): bool
    {
        return $this === self::Announceable;
    }
}
