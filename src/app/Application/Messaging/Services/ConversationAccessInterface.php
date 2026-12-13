<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Domain\Messaging\ValueObjects\ConversationId;

/**
 * The one rule of who reads and who writes a conversation (core#902): being a participant account
 * (or, from core#905, a current member of a participant party). Nobody else reads it, whatever
 * their role. Every page, endpoint, notice and channel asks this. It fails closed: a check that
 * cannot be made reads as «no».
 */
interface ConversationAccessInterface
{
    public function canRead(string $userId, ConversationId $conversation): bool;

    /**
     * Why the account may not write in it now (a ConversationRefusedException reason), or null when
     * it may. Never says who blocked whom.
     */
    public function writeRefusal(string $userId, ConversationId $conversation): ?string;
}
