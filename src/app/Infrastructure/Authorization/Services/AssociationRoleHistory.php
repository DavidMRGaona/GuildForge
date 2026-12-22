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
use App\Domain\Authorization\Enums\RoleAuditEvent;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * The association member history of a site without a members register (core#1022): who held the
 * configured association member role as each day ended, from the role history (role_audit_log). It
 * takes for members the accounts AssociationMemberCount counts today: not the deactivated (since
 * they were), the anonymized (the same) or the bots (never).
 *
 * What it can tell starts at the latest of three moments (knownSince()): the first entry of the whole
 * role history, the creation of the role, and the last time another role was chosen as the association
 * one, since nothing keeps which it was before. The day that is today is always known.
 *
 * Every past day is approximate: an account deactivated and restored leaves no trace of it, and one
 * deleted by hand from the database is not there to be counted.
 */
final readonly class AssociationRoleHistory
{
    public function __construct(
        private AssociationMembershipServiceInterface $membership,
        private TimezoneServiceInterface $timezone,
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
            foreach ($this->timelines($role, $now, $accountIds) as $accountId => $account) {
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

        foreach ($this->timelines($role, $now) as $account) {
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
            ->first(['id', 'requires_two_factor', 'created_at']);

        if ($role instanceof RoleModel && $role->requires_two_factor) {
            throw AssociationMemberHistoryUnavailableException::roleRequiresTwoFactor();
        }

        return $role;
    }

    /** Since when the history of this role can be told; null when there is no history at all */
    private function knownSince(RoleModel $role): ?int
    {
        $firstEntry = $this->timestamp(RoleAuditEntryModel::query()->min('created_at'));

        return $firstEntry === null ? null : max(
            $firstEntry,
            $this->timestamp($role->getRawOriginal('created_at')) ?? 0,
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

        $createdAt = $this->timestamp($setting->getRawOriginal('created_at'));
        $updatedAt = $this->timestamp($setting->getRawOriginal('updated_at'));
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

    /**
     * Every account that holds or ever held the role, or the ones asked about, in two queries. An
     * account that no longer exists is not among them.
     *
     * @param  list<string>|null  $accountIds
     * @return array<string, array{timeline: RoleHoldingTimeline, bot: bool, anonymized: bool}>
     */
    private function timelines(RoleModel $role, DateTimeImmutable $now, ?array $accountIds = null): array
    {
        $entries = [];
        $history = RoleAuditEntryModel::query()
            ->where('role_id', $role->id)
            ->whereNotNull('user_id')
            ->whereIn('event', [RoleAuditEvent::Assigned->value, RoleAuditEvent::Removed->value])
            ->when($accountIds !== null, static fn (Builder $query): Builder => $query->whereIn('user_id', $accountIds))
            ->orderBy('created_at')
            // UUIDv7: the order of the entries written in the same second
            ->orderBy('id')
            ->toBase()
            ->get(['user_id', 'event', 'created_at']);

        foreach ($history as $entry) {
            $entries[strtolower((string) $entry->user_id)][] = [
                'at' => (int) $this->timestamp($entry->created_at),
                'given' => $entry->event === RoleAuditEvent::Assigned->value,
            ];
        }

        $accounts = UserModel::query()
            ->withBots()
            ->withTrashed()
            ->leftJoin('user_role', static fn (JoinClause $join): JoinClause => $join
                ->on('user_role.user_id', '=', 'users.id')
                ->where('user_role.role_id', $role->id))
            ->when(
                $accountIds !== null,
                static fn (Builder $query): Builder => $query->whereIn('users.id', $accountIds),
                static fn (Builder $query): Builder => $query->where(static fn (Builder $either): Builder => $either
                    ->whereNotNull('user_role.role_id')
                    ->orWhereIn('users.id', RoleAuditEntryModel::query()->select('user_id')->where('role_id', $role->id)->whereNotNull('user_id'))),
            )
            ->toBase()
            ->get(['users.id', 'users.bot_key', 'users.created_at', 'users.deleted_at', 'users.anonymized_at', 'user_role.role_id as held_role', 'user_role.created_at as held_since']);

        $timelines = [];
        foreach ($accounts as $account) {
            $id = strtolower((string) $account->id);
            $ends = array_filter(
                [$this->timestamp($account->deleted_at), $this->timestamp($account->anonymized_at)],
                static fn (?int $end): bool => $end !== null,
            );

            $timelines[$id] = [
                'timeline' => RoleHoldingTimeline::of(
                    $entries[$id] ?? [],
                    $account->held_role !== null,
                    $this->timestamp($account->held_since),
                    $this->timestamp($account->created_at),
                    $ends === [] ? null : min($ends),
                    $now->getTimestamp(),
                ),
                'bot' => $account->bot_key !== null,
                'anonymized' => $account->anonymized_at !== null,
            ];
        }

        return $timelines;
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

    /** A stored wall time read in the storage zone, as columns keep them */
    private function timestamp(mixed $stored): ?int
    {
        return is_string($stored) && $stored !== ''
            ? (new DateTimeImmutable($stored, $this->timezone->storageTimezone()))->getTimestamp()
            : null;
    }
}
