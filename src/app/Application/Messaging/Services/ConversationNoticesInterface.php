<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Muting a conversation's notices from its thread (core#904), the same mute as the mail's footer
 * (MailSubjectMuteServiceInterface, subject `core.conversation`). Only a reader, only in a free
 * conversation, whose category (`core.messages`) is optional.
 */
interface ConversationNoticesInterface
{
    /** Whether the thread offers «Silenciar» to the person; false on any failure. */
    public function canMute(Authenticatable $viewer, ConversationId $conversation): bool;

    /** Whether the person muted it; false on any failure. */
    public function isMuted(Authenticatable $viewer, ConversationId $conversation): bool;

    /**
     * @throws ConversationNotFoundException When the person does not read it.
     * @throws ConversationRefusedException With reason not_free when it cannot be muted.
     */
    public function mute(Authenticatable $viewer, ConversationId $conversation): void;

    /**
     * @throws ConversationNotFoundException When the person does not read it.
     */
    public function unmute(Authenticatable $viewer, ConversationId $conversation): void;
}
