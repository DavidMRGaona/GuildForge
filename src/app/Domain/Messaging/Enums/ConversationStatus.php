<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * A closed conversation is read only: its module closed it.
 */
enum ConversationStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
