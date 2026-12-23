<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use App\Domain\Authorization\ValueObjects\MembershipDay;

/**
 * A record of FakeAssociationMemberHistoryProvider: a member between two days, both included.
 */
final readonly class FakeRegisterMember
{
    public function __construct(
        public MembershipDay $firstDay,
        public ?MembershipDay $lastDay = null,
        public ?string $accountId = null,
        public ?MembershipDay $bornOn = null,
    ) {}

    public function isMemberOn(MembershipDay $day): bool
    {
        return ! $this->firstDay->isAfter($day)
            && (! $this->lastDay instanceof MembershipDay || ! $day->isAfter($this->lastDay));
    }

    public function isMemberSomeDayBetween(MembershipDay $first, MembershipDay $last): bool
    {
        return ! $this->firstDay->isAfter($last)
            && (! $this->lastDay instanceof MembershipDay || ! $first->isAfter($this->lastDay));
    }
}
