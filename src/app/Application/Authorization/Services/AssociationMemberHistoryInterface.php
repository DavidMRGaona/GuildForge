<?php

declare(strict_types=1);

namespace App\Application\Authorization\Services;

use App\Application\Authorization\DTOs\AccountMembershipsDTO;
use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use InvalidArgumentException;

/**
 * Who among some accounts was an association member on a day, and how many joined and left in a
 * period (core#1022): the history next to AssociationMemberCountInterface, which only counts today,
 * with the same idea of a member.
 *
 * With a module offering the history (AssociationMemberHistoryProviderInterface: the members
 * register), its answer, checked. When a module only counts today's members, nothing is known of
 * the past: the role never answers in its place. With neither, the configured association member
 * role and its history, known since the first entry of the role history. Each answer says where it
 * comes from and whether it is approximate.
 *
 * Only figures and one status per account asked come out, never who the members are. The answer is
 * the same for everybody: no signed-in user, session or request, so a queued job can ask.
 */
interface AssociationMemberHistoryInterface
{
    /** Accounts asked about in one call at most */
    public const int MAX_ACCOUNTS = 500;

    /**
     * @param  list<string>  $accountIds  read in lower case; repeated ones and anything that is not an account id ignored
     *
     * @throws AssociationMemberHistoryUnavailableException when it cannot be read: a fault, never «not a member»
     * @throws InvalidArgumentException when more than MAX_ACCOUNTS accounts are asked about
     */
    public function membersOn(MembershipDay $day, array $accountIds): AccountMembershipsDTO;

    /**
     * A period that has not ended is told up to today, and `closingDay` says so.
     *
     * @param  AgeBands|null  $bands  split the members at the close by age; only a register can
     *
     * @throws AssociationMemberHistoryUnavailableException when it cannot be read: a fault, never a 0
     */
    public function movement(MembershipPeriod $period, ?AgeBands $bands = null): MemberMovementDTO;
}
