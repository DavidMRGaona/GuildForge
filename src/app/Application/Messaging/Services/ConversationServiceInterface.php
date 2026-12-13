<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Domain\Messaging\ValueObjects\ConversationId;

/**
 * What a module does with the conversations about its things (core#905). Nothing here writes or
 * fails while somebody impersonates: every method then does nothing (open answers null).
 */
interface ConversationServiceInterface
{
    /**
     * The conversation about the thing, opened with its context's participants() when there is none.
     * Rarely needed: the core opens it with the first message. Null while impersonating, for a type
     * nobody offers now, or when the context gives no participants.
     */
    public function open(string $type, string $contextId): ?ConversationId;

    /**
     * Leave it read-only with a note (`$reason` is the module's key, read back through
     * closedReasonLabel()). Nothing happens without a conversation or when it is closed already.
     * Call it after the commit (a listener of the module's own event); it never throws.
     */
    public function close(string $type, string $contextId, string $reason): void;

    /**
     * Delete it with its entries, reads, notices and mutes. Call it when the thing is deleted.
     */
    public function forget(string $type, string $contextId): void;

    /**
     * Delete every conversation of the type: when the module is uninstalled with its data.
     */
    public function forgetType(string $type): void;
}
