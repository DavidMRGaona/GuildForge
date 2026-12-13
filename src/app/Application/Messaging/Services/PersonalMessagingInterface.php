<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Application\Messaging\DTOs\PersonalMessagingDTO;
use App\Domain\Messaging\Enums\WhoCanWrite;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * What a person decides about their own private messages (core#903): who may write to them and
 * whom they block. Nothing here runs while impersonating (the routes answer first).
 */
interface PersonalMessagingInterface
{
    public function settingsFor(Authenticatable $person): PersonalMessagingDTO;

    public function savePreference(Authenticatable $person, WhoCanWrite $whoCanWrite): void;

    /**
     * Blocks the person behind a profile address the blocker may see.
     *
     * @throws ConversationRefusedException `unavailable_people` for an unknown, hidden or own address
     */
    public function blockByHandle(Authenticatable $blocker, string $handle): void;

    /**
     * Blocks the other person of a free conversation between two, whatever their profile.
     *
     * @throws ConversationNotFoundException when the blocker does not read it
     * @throws ConversationRefusedException `not_free` unless it is free and between two
     */
    public function blockInConversation(Authenticatable $blocker, ConversationId $conversation): void;

    /**
     * Whether the thread offers «Bloquear a …»: a free conversation between two, whose other person
     * the reader has not blocked yet. False for anything unreadable.
     */
    public function canBlockIn(Authenticatable $person, ConversationId $conversation): bool;

    /**
     * Unblocks by profile address or by the opaque key of the person's own list. An unknown target
     * changes nothing.
     */
    public function unblock(Authenticatable $blocker, string $target): void;
}
