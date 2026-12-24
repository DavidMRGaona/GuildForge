<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization\Services;

use App\Application\Authorization\DTOs\AccountMembershipsDTO;
use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use DateTimeImmutable;

/**
 * The association member history of a site without a members register (core#1022): who held the
 * configured association member role as each day ended, from the role history (role_audit_log). It
 * takes for members the accounts AssociationMemberCount counts today: not the deactivated (since
 * they were), the anonymized (the same) or the bots (never).
 *
 * What it can tell starts at the latest of three moments (knownSince()): the first entry of the whole
 * role history or, once old entries were deleted from it, what RoleHistoryPruner wrote down for the role;
 * the creation of the role; and the last time another role was chosen as the association one, since
 * nothing keeps which it was before. The day that is today is always known.
 *
 * Every past day is approximate: an account deactivated and restored leaves no trace of it, and one
 * deleted by hand from the database is not there to be counted.
 */
final readonly class AssociationRoleHistory
{
    public function __construct(
        private AssociationMembershipServiceInterface $membership,
        private TimezoneServiceInterface $timezone,
        private RoleHoldingTimelines $timelines,
    ) {}

    /**
     * @param  list<string>  $accountIds  valid ids in lower case
     */
    public function membersOn(MembershipDay $day, array $accountIds, DateTimeImmutable $now): AccountMembershipsDTO
    {
        $role = $this->role();

        if (! $role instanceof RoleModel) {
            return AccountMembershipsDTO::unknown($accountIds, MemberHistoryGap::NotConfigured);
        }

        if (! $this->isKnown($day, $this->knownSince($role), $now)) {
            return AccountMembershipsDTO::unknown($accountIds, MemberHistoryGap::BeforeHistory, AssociationMemberCountSource::Role);
        }

        $dayEnd = $this->endOf($day);
        $statuses = array_fill_keys($accountIds, AssociationMembershipStatus::Unknown);

        if ($accountIds !== []) {
            foreach ($this->timelines->of((string) $role->id, $now, $accountIds) as $accountId => $account) {
                $statuses[$accountId] = match (true) {
                    $account['bot'] => AssociationMembershipStatus::NotMember,
                    // What was erased is not told again
                    $account['anonymized'] => AssociationMembershipStatus::Unknown,
                    default => $account['timeline']->statusBefore($dayEnd),
                };
            }
        }

        return AccountMembershipsDTO::known($statuses, AssociationMemberCountSource::Role, ! $day->equals($this->dayOf($now)));
    }

    /**
     * @param  MembershipPeriod  $period  ending today at the latest
     */
    public function movement(MembershipPeriod $period, DateTimeImmutable $now): MemberMovementDTO
    {
        $role = $this->role();

        if (! $role instanceof RoleModel) {
            return MemberMovementDTO::unknown(MemberHistoryGap::NotConfigured);
        }

        $knownSince = $this->knownSince($role);

        if (! $this->isKnown($period->lastDay, $knownSince, $now)) {
            return MemberMovementDTO::unknown(MemberHistoryGap::BeforeHistory, AssociationMemberCountSource::Role);
        }

        $openingKnown = $this->isKnown($period->dayBefore(), $knownSince, $now);
        $start = $this->endOf($period->dayBefore());
        $close = $this->endOf($period->lastDay);
        $opening = $joined = $left = $closing = 0;
        $traceable = true;

        foreach ($this->timelines->of((string) $role->id, $now) as $account) {
            if ($account['bot']) {
                continue;
            }

            $timeline = $account['timeline'];
            $atStart = $timeline->statusBefore($start);
            $atClose = $timeline->statusBefore($close);

            if ($atClose === AssociationMembershipStatus::Unknown) {
                return MemberMovementDTO::unknown(MemberHistoryGap::UntraceableAccounts, AssociationMemberCountSource::Role);
            }

            // How each day ended only changes on a day with a change
            $days = [$atStart, $atClose];
            foreach ($timeline->changesBetween($start, $close) as $at) {
                $days[] = $timeline->statusBefore($this->endOf($this->dayOf(new DateTimeImmutable('@'.$at))));
            }

            $traceable = $traceable && ! in_array(AssociationMembershipStatus::Unknown, $days, true);
            $member = in_array(AssociationMembershipStatus::Member, $days, true);

            $opening += $atStart === AssociationMembershipStatus::Member ? 1 : 0;
            $closing += $atClose === AssociationMembershipStatus::Member ? 1 : 0;
            $joined += $member && $atStart !== AssociationMembershipStatus::Member ? 1 : 0;
            $left += $member && $atClose !== AssociationMembershipStatus::Member ? 1 : 0;
        }

        if (! $openingKnown || ! $traceable) {
            return MemberMovementDTO::closingOnly(
                $closing,
                $period->lastDay,
                AssociationMemberCountSource::Role,
                ! $period->lastDay->equals($this->dayOf($now)),
                $openingKnown ? MemberHistoryGap::UntraceableAccounts : MemberHistoryGap::BeforeHistory,
            );
        }

        // The start of a period is always a past day
        return MemberMovementDTO::known($opening, $joined, $left, $closing, $period->lastDay, AssociationMemberCountSource::Role, approximate: true);
    }

    /** Null when the setting holds a forbidden role or one that does not exist: nobody is a member then */
    private function role(): ?RoleModel
    {
        $roleName = $this->membership->roleName();
        $role = $roleName === null ? null : RoleModel::query()
            ->where('name', $roleName)
            ->first(['id', 'requires_two_factor', 'created_at', 'history_known_since']);

        if ($role instanceof RoleModel && $role->requires_two_factor) {
            throw AssociationMemberHistoryUnavailableException::roleRequiresTwoFactor();
        }

        return $role;
    }

    /** Since when the history of this role can be told; null when there is no history at all */
    private function knownSince(RoleModel $role): ?int
    {
        // An old entry may be kept for a role still held (core#1266) while the ones around it are gone, so
        // once entries were deleted the first one left says nothing
        $knownSince = $this->timelines->timestamp($role->getRawOriginal('history_known_since'))
            ?? $this->timelines->timestamp(RoleAuditEntryModel::query()->min('created_at'));

        return $knownSince === null ? null : max(
            $knownSince,
            $this->timelines->timestamp($role->getRawOriginal('created_at')) ?? 0,
            $this->chosenAt() ?? 0,
        );
    }

    /**
     * When the association role was last changed. Saving the same value again does not touch the
     * setting's row, and one created with the default role changed nothing.
     */
    private function chosenAt(): ?int
    {
        $setting = SettingModel::query()
            ->where('key', AssociationMembershipServiceInterface::SETTING_KEY)
            ->first(['value', 'created_at', 'updated_at']);

        if (! $setting instanceof SettingModel) {
            return null;
        }

        $createdAt = $this->timelines->timestamp($setting->getRawOriginal('created_at'));
        $updatedAt = $this->timelines->timestamp($setting->getRawOriginal('updated_at'));
        $isDefault = in_array(trim((string) $setting->value), ['', AssociationMembershipServiceInterface::DEFAULT_ROLE], true);

        if ($isDefault && $createdAt === $updatedAt) {
            return null;
        }

        // Another role chosen, nobody knows when: only today is known
        return $updatedAt ?? $createdAt ?? PHP_INT_MAX;
    }

    private function isKnown(MembershipDay $day, ?int $knownSince, DateTimeImmutable $now): bool
    {
        return $day->equals($this->dayOf($now))
            || ($knownSince !== null && $this->endOf($day) > $knownSince);
    }

    private function dayOf(DateTimeImmutable $instant): MembershipDay
    {
        return MembershipDay::of($this->timezone->toDisplay($instant));
    }

    /** The instant the next day starts */
    private function endOf(MembershipDay $day): int
    {
        return $this->timezone->displayDayRange($day->value)[1]->getTimestamp();
    }
}
