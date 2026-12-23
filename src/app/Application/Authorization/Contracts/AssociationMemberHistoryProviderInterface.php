<?php

declare(strict_types=1);

namespace App\Application\Authorization\Contracts;

use App\Application\Authorization\DTOs\ProvidedAccountMembershipsDTO;
use App\Application\Authorization\DTOs\ProvidedMemberMovementDTO;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;

/**
 * What the module keeping the members register implements to tell its history (core#1022), next to
 * AssociationMemberCountProviderInterface, which the same module offers. One module at most.
 *
 * Somebody who left still counts on the days they were a member: read the records of former members
 * too (blocked, inactive, deleted, anonymized), or the figures of past years would shrink with every
 * leave. Only figures and one status per account asked: never who they are, never a date of birth.
 *
 * Throw when it cannot be read; never answer «not a member» or 0 for that. Never read the signed-in
 * user, the session or the request. Consumers never call a provider: they ask
 * AssociationMemberHistoryInterface, which checks the answer and fails closed.
 */
interface AssociationMemberHistoryProviderInterface
{
    /**
     * Whether each account was a member on that day, today at the latest. In a constant number of
     * queries, never one per account.
     *
     * @param  non-empty-list<string>  $accountIds  existing accounts, in lower case, AssociationMemberHistoryInterface::MAX_ACCOUNTS at most
     */
    public function membersOn(MembershipDay $day, array $accountIds): ProvidedAccountMembershipsDTO;

    /**
     * The members at the start of the period, joined, left and at its close, with or without an
     * account, by the definitions of MemberMovementDTO. It ends today at the latest.
     *
     * @param  AgeBands|null  $bands  when given, the members at the close split by age that day (AgeBands::indexOf())
     */
    public function movement(MembershipPeriod $period, ?AgeBands $bands): ProvidedMemberMovementDTO;
}
