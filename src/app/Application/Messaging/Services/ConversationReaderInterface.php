<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Application\Messaging\DTOs\EntryPageDTO;
use App\Application\Messaging\DTOs\InboxPageDTO;
use App\Application\Messaging\DTOs\ThreadDTO;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * What a person reads of their own conversations. Only conversations they read appear; one they do
 * not read is «not found», exactly like one that does not exist.
 */
interface ConversationReaderInterface
{
    public function inbox(Authenticatable $viewer, int $page, bool $onlyUnread): InboxPageDTO;

    /**
     * Conversations with messages of others past what the person read.
     */
    public function unreadCount(Authenticatable $viewer): int;

    /**
     * Whether the person reads any conversation at all.
     */
    public function readsAny(Authenticatable $viewer): bool;

    /**
     * The latest page of a conversation.
     *
     * @throws ConversationNotFoundException
     */
    public function thread(Authenticatable $viewer, ConversationId $conversation): ThreadDTO;

    /**
     * Entries before a number (older ones, a page of them) or after one (what came since).
     *
     * @throws ConversationNotFoundException
     */
    public function entries(Authenticatable $viewer, ConversationId $conversation, ?int $before, ?int $after): EntryPageDTO;
}
