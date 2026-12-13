<?php

declare(strict_types=1);

namespace Tests\Support\Messaging;

use App\Application\Messaging\Contracts\ConversationPartyInterface;
use RuntimeException;

/**
 * A conversation party for tests (core#905): fill its public fields, bind the instance in the
 * container and register the class for the module its type starts with.
 */
final class FakeConversationParty implements ConversationPartyInterface
{
    /** @var array<string, list<string>> party id => member account ids */
    public array $members = [];

    /** @var array<string, list<string>> party id => who gets mail; every member when missing */
    public array $noticeRecipients = [];

    /** @var array<string, string> party id => label */
    public array $labels = [];

    /** Every question throws */
    public bool $failing = false;

    public function __construct(
        public string $type = 'example.direction',
    ) {}

    public function type(): string
    {
        return $this->type;
    }

    public function members(string $partyId): array
    {
        $this->failIfAsked();

        return $this->members[$partyId] ?? [];
    }

    public function partiesOf(string $userId): array
    {
        $this->failIfAsked();

        return array_map(strval(...), array_keys(array_filter(
            $this->members,
            static fn (array $members): bool => in_array($userId, $members, true),
        )));
    }

    public function label(string $partyId): string
    {
        $this->failIfAsked();

        return $this->labels[$partyId] ?? 'La dirección de prueba';
    }

    public function noticeRecipients(string $partyId): array
    {
        $this->failIfAsked();

        return $this->noticeRecipients[$partyId] ?? $this->members($partyId);
    }

    private function failIfAsked(): void
    {
        if ($this->failing) {
            throw new RuntimeException('The module is broken');
        }
    }
}
