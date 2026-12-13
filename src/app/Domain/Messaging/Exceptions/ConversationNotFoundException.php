<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Exceptions;

use DomainException;

/**
 * The conversation or entry does not exist, or the person may not read it: both look the same, so
 * nobody learns that a conversation they are not in exists.
 */
final class ConversationNotFoundException extends DomainException
{
    public static function make(): self
    {
        return new self('Conversation not found.');
    }
}
