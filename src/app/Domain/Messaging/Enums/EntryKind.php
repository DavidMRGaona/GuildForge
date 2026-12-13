<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * An entry of a conversation: a message, or a note of the system that leaves nothing unread.
 */
enum EntryKind: string
{
    case Message = 'message';
    case Added = 'added';
    case Left = 'left';
    case Closed = 'closed';

    public function isMessage(): bool
    {
        return $this === self::Message;
    }
}
