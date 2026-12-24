<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Authorization\DTOs\MembersByAgeDTO;
use App\Application\Authorization\DTOs\ProvidedAccountMembershipsDTO;
use App\Application\Authorization\DTOs\ProvidedMemberMovementDTO;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use Throwable;

/**
 * A members register with history for tests (core#1022): keeps its records in memory and answers
 * from them. `answer…` replaces an answer (to stand for a provider breaking the contract), and
 * `failure` makes it throw. It keeps what it was asked.
 */
class FakeAssociationMemberHistoryProvider implements AssociationMemberHistoryProviderInterface
{
    /** @var list<FakeRegisterMember> */
    public array $members = [];

    public ?ProvidedAccountMembershipsDTO $answerMembers = null;

    public ?ProvidedMemberMovementDTO $answerMovement = null;

    public ?Throwable $failure = null;

    public bool $approximate = false;

    /** @var list<array{day: string, accounts: list<string>}> */
    public array $askedMembers = [];

    /** @var list<array{first: string, last: string}> */
    public array $askedMovements = [];

    public function membersOn(MembershipDay $day, array $accountIds): ProvidedAccountMembershipsDTO
    {
        $this->askedMembers[] = ['day' => $day->value, 'accounts' => $accountIds];
        $this->fail();

        $statuses = array_fill_keys($accountIds, AssociationMembershipStatus::NotMember);

        foreach ($this->members as $member) {
            if ($member->accountId !== null && isset($statuses[$member->accountId]) && $member->isMemberOn($day)) {
                $statuses[$member->accountId] = AssociationMembershipStatus::Member;
            }
        }

        return $this->answerMembers ?? new ProvidedAccountMembershipsDTO($statuses, $this->approximate);
    }

    public function movement(MembershipPeriod $period, ?AgeBands $bands): ProvidedMemberMovementDTO
    {
        $this->askedMovements[] = ['first' => $period->firstDay->value, 'last' => $period->lastDay->value];
        $this->fail();

        if ($this->answerMovement instanceof ProvidedMemberMovementDTO) {
            return $this->answerMovement;
        }

        $opening = $joined = $left = 0;
        $closing = [];

        foreach ($this->members as $member) {
            $atStart = $member->isMemberOn($period->dayBefore());
            $atClose = $member->isMemberOn($period->lastDay);
            $during = $member->isMemberSomeDayBetween($period->firstDay, $period->lastDay);

            $opening += $atStart ? 1 : 0;
            $joined += ! $atStart && $during ? 1 : 0;
            $left += ! $atClose && ($atStart || $during) ? 1 : 0;

            if ($atClose) {
                $closing[] = $member;
            }
        }

        return new ProvidedMemberMovementDTO(
            $opening,
            $joined,
            $left,
            count($closing),
            $bands instanceof AgeBands ? $this->byAge($closing, $bands, $period->lastDay) : null,
            $this->approximate,
        );
    }

    /**
     * @param  list<FakeRegisterMember>  $members
     */
    private function byAge(array $members, AgeBands $bands, MembershipDay $on): MembersByAgeDTO
    {
        $counts = array_fill(0, count($bands->starts), 0);
        $withoutBirthDate = 0;

        foreach ($members as $member) {
            $band = $bands->indexOf($member->bornOn, $on);

            if ($band === null) {
                $withoutBirthDate++;
            } else {
                $counts[$band]++;
            }
        }

        return new MembersByAgeDTO($bands, array_values($counts), $withoutBirthDate);
    }

    private function fail(): void
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }
    }
}
