<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * What a module page needs to embed the conversation about its thing (core#905), for one viewer:
 * pass it as a prop to the public `ConversationThread.vue` (`@/components/messaging/ConversationThread.vue`).
 */
final readonly class ConversationHandleDTO
{
    public function __construct(
        /** Null while nobody has written: the first message opens it */
        public ?string $conversationId,
        public string $contextType,
        public string $contextId,
        /** How the viewer will sign: their public name or the party's label */
        public string $signature,
        public bool $canWrite,
        /** Why not, already translated; null when they may write */
        public ?string $refusal,
        public int $maxLength,
        /** Messages left before the context's limit; null for no limit */
        public ?int $remaining,
        /** Messages of the other side the viewer has not read */
        public int $unread,
        /** The conversation's real-time channel (core#907): null with real time off or no conversation yet */
        public ?string $channel = null,
    ) {}

    /**
     * @return array{conversationId: string|null, contextType: string, contextId: string, signature: string, canWrite: bool, refusal: string|null, maxLength: int, remaining: int|null, unread: int, channel: string|null}
     */
    public function toArray(): array
    {
        return [
            'conversationId' => $this->conversationId,
            'contextType' => $this->contextType,
            'contextId' => $this->contextId,
            'signature' => $this->signature,
            'canWrite' => $this->canWrite,
            'refusal' => $this->refusal,
            'maxLength' => $this->maxLength,
            'remaining' => $this->remaining,
            'unread' => $this->unread,
            'channel' => $this->channel,
        ];
    }
}
