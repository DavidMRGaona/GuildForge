<?php

declare(strict_types=1);

namespace Tests\Support\Messaging;

use App\Application\Messaging\Contracts\ConversationContextInterface;
use App\Application\Messaging\DTOs\ConversationContextDTO;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use RuntimeException;

/**
 * A conversation context for tests (core#905): fill its public fields, bind the instance in the
 * container (`$this->app->instance(FakeConversationContext::class, $context)`) and register the
 * class for the module its type starts with.
 */
final class FakeConversationContext implements ConversationContextInterface
{
    /** @var array<string, list<ParticipantRef>> context id => participants */
    public array $participants = [];

    /** @var array<string, bool> context id => open; open when missing */
    public array $open = [];

    /** @var array<string, string> context id => title; «Solicitud <id>» when missing */
    public array $titles = [];

    /** @var array<string, string> participant («account:…», «party:…») => category; the default otherwise */
    public array $categories = [];

    public string $category = 'example.requests';

    public int $maxBodyLength = MessagingRules::MAX_BODY_LENGTH;

    public ?int $maxMessages = null;

    /** Every question throws */
    public bool $failing = false;

    /** describe() answers null */
    public bool $undescribed = false;

    public function __construct(
        public string $type = 'example.request',
    ) {}

    public function type(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        $this->failIfAsked();

        return 'Solicitud de prueba';
    }

    public function participants(string $contextId): array
    {
        $this->failIfAsked();

        return $this->participants[$contextId] ?? [];
    }

    public function isOpen(string $contextId): bool
    {
        $this->failIfAsked();

        return $this->open[$contextId] ?? true;
    }

    public function describe(string $contextId, string $viewerId): ?ConversationContextDTO
    {
        $this->failIfAsked();

        return $this->undescribed ? null : new ConversationContextDTO($this->titles[$contextId] ?? 'Solicitud '.$contextId, '/solicitudes/'.$contextId);
    }

    public function mailCategory(ParticipantRef $recipient): string
    {
        $this->failIfAsked();

        return $this->categories[(string) $recipient] ?? $this->category;
    }

    public function maxBodyLength(): int
    {
        return $this->maxBodyLength;
    }

    public function maxMessages(): ?int
    {
        return $this->maxMessages;
    }

    public function closedReasonLabel(string $reason): ?string
    {
        return $reason === 'accepted' ? 'La solicitud se aceptó' : null;
    }

    private function failIfAsked(): void
    {
        if ($this->failing) {
            throw new RuntimeException('The module is broken');
        }
    }
}
