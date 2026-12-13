<?php

declare(strict_types=1);

namespace App\Domain\Messaging\ValueObjects;

use App\Domain\Activity\ActivityIdentifierRule;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Stringable;

/**
 * A conversation, by its UUID in lower case.
 */
final readonly class ConversationId implements Stringable
{
    public string $value;

    private function __construct(string $value)
    {
        $this->value = $value;
    }

    public static function generate(): self
    {
        return new self(Uuid::uuid7()->toString());
    }

    public static function fromString(string $value): self
    {
        $normalised = ActivityIdentifierRule::userId($value);
        if ($normalised === null) {
            throw new InvalidArgumentException('A conversation id must be a UUID.');
        }

        return new self($normalised);
    }

    public static function tryFrom(string $value): ?self
    {
        $normalised = ActivityIdentifierRule::userId($value);

        return $normalised === null ? null : new self($normalised);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
