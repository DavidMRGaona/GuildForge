<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Events;

/**
 * A message was written in a conversation (core#905): ids and numbers only, never its text, after
 * the commit. Optional for modules (a mark in their own list of requests). Never while
 * impersonating: nothing of private messages runs then.
 */
final readonly class ConversationEntryPosted
{
    public function __construct(
        public string $conversationId,
        public int $number,
        /** The module's type, for a context conversation */
        public ?string $contextType = null,
        public ?string $contextId = null,
    ) {}
}
