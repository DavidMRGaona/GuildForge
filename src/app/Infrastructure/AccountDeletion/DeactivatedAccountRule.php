<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\AccountDeletion\ValueObjects\InactivityPeriods;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Which deactivated accounts may be anonymized, and when (core#1265). Everything is read when asked, and what
 * cannot be read throws: whoever asks leaves that account alone.
 */
final readonly class DeactivatedAccountRule
{
    public function __construct(
        private RetentionPolicyInterface $retention,
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * Null when the administration switched the period off.
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function periods(): ?InactivityPeriods
    {
        $period = $this->retention->accountInactivity();

        return $period instanceof RetentionPeriod
            ? new InactivityPeriods($period, $this->retention->inactivityNotice())
            : null;
    }

    /**
     * Deactivated, and not on its way out: whoever asked for their deletion, or left for lack of use, has a
     * row in `account_deletions` and a day of their own. Bots never get here (WithoutBots).
     */
    public function isOne(?UserModel $user): bool
    {
        return $user instanceof UserModel
            && $user->trashed()
            && $user->anonymized_at === null
            && ! $user->isBot()
            && ! AccountDeletionModel::query()->where('user_id', (string) $user->id)->exists();
    }

    /**
     * From when its period counts: the day it was deactivated or, if later, was last kept. A notice given
     * before that moment is worth nothing (InactivityPeriods::stands()), so one deactivated again starts from
     * zero even if its row outlived its return.
     */
    public function countsFrom(UserModel $user, ?DeactivatedAccountModel $row): DateTimeImmutable
    {
        $deactivated = ($user->deleted_at ?? Carbon::now())->toImmutable();
        $kept = $row?->kept_at?->toImmutable();

        return $kept instanceof DateTimeImmutable ? max($deactivated, $kept) : $deactivated;
    }

    /** Asked with the account locked, right before its data goes: nothing read earlier counts */
    public function mayBeErased(?UserModel $user): bool
    {
        if (! $user instanceof UserModel || ! $this->isOne($user)) {
            return false;
        }

        $row = DeactivatedAccountModel::query()->lockForUpdate()->find($user->id);
        $notice = $row?->notice();
        $periods = $this->periods();

        return $notice !== null
            && $periods instanceof InactivityPeriods
            && $periods->mayLeave($this->countsFrom($user, $row), $notice, Carbon::now()->toImmutable());
    }

    /**
     * The accounts to tell of now, to be checked again one by one.
     *
     * @return Builder<UserModel>
     */
    public function toTellOf(InactivityPeriods $periods): Builder
    {
        $cutoff = $this->timezone->toStorage($periods->warnsWhoeverStoppedBy(Carbon::now()->toImmutable()));

        return UserModel::query()
            ->onlyTrashed()
            ->whereNull('anonymized_at')
            ->where('deleted_at', '<=', $cutoff)
            ->whereNotIn('id', AccountDeletionModel::query()->select('user_id'))
            ->whereNotIn('id', DeactivatedAccountModel::query()->select('user_id')
                ->where(static fn (Builder $rows): Builder => $rows->whereNotNull('notice_sent_at')->orWhere('kept_at', '>', $cutoff)));
    }
}
