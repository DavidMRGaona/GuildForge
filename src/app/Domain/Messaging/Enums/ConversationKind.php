<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * A free conversation is opened by people; a context one is about something a module owns.
 */
enum ConversationKind: string
{
    case Free = 'free';
    case Context = 'context';
}
