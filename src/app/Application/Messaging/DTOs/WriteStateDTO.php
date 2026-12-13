<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * Whether the reader may write in a conversation now, and why not.
 */
final readonly class WriteStateDTO
{
    public function __construct(
        public bool $canWrite,
        /** A ConversationRefusedException reason; null when they may write */
        public ?string $refusal,
        public int $maxLength,
    ) {}
}
