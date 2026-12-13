<?php

declare(strict_types=1);

namespace App\Domain\Messaging\ValueObjects;

use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use InvalidArgumentException;
use Stringable;

/**
 * Who takes part in a conversation: an account (`account:<uuid>`) or a party a module resolves into
 * its members at each moment (`party:<type>:<id>`, type `<module>.<thing>`).
 */
final readonly class ParticipantRef implements Stringable
{
    public const int MAX_PARTY_TYPE_LENGTH = 64;

    private function __construct(
        public ParticipantKind $kind,
        /** The account's UUID in lower case, or the party's id */
        public string $id,
        /** The party's type; null for an account */
        public ?string $partyType = null,
    ) {}

    public static function account(string $userId): self
    {
        $normalised = ActivityIdentifierRule::userId($userId);
        if ($normalised === null) {
            throw new InvalidArgumentException('An account participant needs a UUID.');
        }

        return new self(ParticipantKind::Account, $normalised);
    }

    public static function party(string $type, string $id): self
    {
        if (strlen($type) > self::MAX_PARTY_TYPE_LENGTH || ! SiteBlockKey::tryFrom($type) instanceof SiteBlockKey) {
            throw new InvalidArgumentException('A party type must be `<module>.<thing>`.');
        }

        $normalised = ActivityIdentifierRule::stableId($id);
        if ($normalised === null) {
            throw new InvalidArgumentException('A party id must be a stable identifier.');
        }

        return new self(ParticipantKind::Party, $normalised, $type);
    }

    public static function tryFromString(string $value): ?self
    {
        try {
            if (str_starts_with($value, 'account:')) {
                return self::account(substr($value, 8));
            }

            if (str_starts_with($value, 'party:')) {
                $rest = substr($value, 6);
                $colon = strpos($rest, ':');

                return $colon === false ? null : self::party(substr($rest, 0, $colon), substr($rest, $colon + 1));
            }
        } catch (InvalidArgumentException) {
            return null;
        }

        return null;
    }

    public function isAccount(): bool
    {
        return $this->kind === ParticipantKind::Account;
    }

    public function equals(self $other): bool
    {
        return (string) $this === (string) $other;
    }

    public function __toString(): string
    {
        return $this->isAccount() ? 'account:'.$this->id : 'party:'.$this->partyType.':'.$this->id;
    }
}
