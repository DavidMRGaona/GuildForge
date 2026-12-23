<?php

declare(strict_types=1);

namespace App\Application\Authorization\DTOs;

use App\Application\Authorization\DTOs\Concerns\NeverStoresAccounts;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use JsonSerializable;

/**
 * Which of the accounts asked about were association members on a day (core#1022), where that comes
 * from and whether it is approximate. Only for working out totals: never show, store or log who, so
 * dumping it hides the accounts, and it refuses to be serialized or turned into JSON.
 */
final readonly class AccountMembershipsDTO implements JsonSerializable
{
    use NeverStoresAccounts;

    /**
     * @param  array<string, AssociationMembershipStatus>  $statuses  account id (lower case) => status, for every valid id asked
     * @param  MemberHistoryGap|null  $gap  why nothing at all is known that day; null otherwise, even
     *                                      when some account alone is unknown
     */
    private function __construct(
        #[\SensitiveParameter]
        public array $statuses,
        public ?AssociationMemberCountSource $source,
        public bool $approximate,
        public ?MemberHistoryGap $gap,
    ) {}

    /**
     * @param  array<string, AssociationMembershipStatus>  $statuses
     */
    public static function known(array $statuses, AssociationMemberCountSource $source, bool $approximate): self
    {
        return new self($statuses, $source, $approximate, null);
    }

    /**
     * @param  list<string>  $accountIds
     */
    public static function unknown(array $accountIds, MemberHistoryGap $gap, ?AssociationMemberCountSource $source = null): self
    {
        return new self(array_fill_keys($accountIds, AssociationMembershipStatus::Unknown), $source, false, $gap);
    }

    /** Unknown for an id nobody asked about, or that is not an account id */
    public function statusOf(string $accountId): AssociationMembershipStatus
    {
        return $this->statuses[strtolower($accountId)] ?? AssociationMembershipStatus::Unknown;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'statuses' => sprintf('[%d hidden]', count($this->statuses)),
            'source' => $this->source,
            'approximate' => $this->approximate,
            'gap' => $this->gap,
        ];
    }
}
