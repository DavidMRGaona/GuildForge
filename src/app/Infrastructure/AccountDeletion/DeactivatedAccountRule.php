<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\AccountDeletion\ValueObjects\InactivityNotice;
use App\Domain\AccountDeletion\ValueObjects\InactivityPeriods;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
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

    /**
     * Whether a notice that left may still count. Whoever wants these notices by mail is told by mail, so once
     * every mail bounced, or the mail log no longer says what became of them, nobody is known to have it.
     */
    public function reachedSomebody(DeactivatedAccountNoticeModel $notice): bool
    {
        return $notice->undelivered_at === null && ($notice->arrived_at !== null || EmailLogModel::query()
            ->whereKey($notice->mails ?? [])
            ->whereNotIn('status', [EmailStatus::Bounced, EmailStatus::Failed])
            ->exists());
    }

    /**
     * Whether it is time to give another one instead of a notice that reached nobody. In days, whatever the
     * hour: the run of the last one would otherwise come some seconds too early.
     */
    public function isTimeForAnother(DeactivatedAccountNoticeModel $failed): bool
    {
        return $failed->sent_at === null || $failed->sent_at->lt($this->lastFailedNoticeCountsSince());
    }

    /**
     * Whether a notice reached nobody not long ago. Another one, whatever accounts it named, would most likely
     * end the same way.
     */
    public function oneFailedNotLongAgo(): bool
    {
        return DeactivatedAccountNoticeModel::query()
            ->whereNotNull('undelivered_at')
            ->where('sent_at', '>=', $this->timezone->toStorage($this->lastFailedNoticeCountsSince()))
            ->exists();
    }

    private function lastFailedNoticeCountsSince(): Carbon
    {
        return Carbon::now()->startOfDay()->subDays(AccountDeletionRules::BOUNCED_NOTICE_AGAIN_AFTER_DAYS - 1);
    }

    /** Asked with the account locked, right before its data goes: nothing read earlier counts */
    public function mayBeErased(?UserModel $user): bool
    {
        if (! $user instanceof UserModel || ! $this->isOne($user)) {
            return false;
        }

        $row = DeactivatedAccountModel::query()->lockForUpdate()->find($user->id);

        if (! $row instanceof DeactivatedAccountModel || ! $row->notice instanceof DeactivatedAccountNoticeModel) {
            return false;
        }

        $told = $row->told();
        $periods = $this->periods();

        return $told instanceof InactivityNotice
            && $periods instanceof InactivityPeriods
            && $periods->mayLeave($this->countsFrom($user, $row), $told, Carbon::now()->toImmutable())
            && $this->reachedSomebody($row->notice);
    }

    /**
     * The accounts to tell of now, to be checked again one by one. Never one that a notice names already, also
     * while another run is sending it.
     *
     * @return Builder<UserModel>
     */
    public function toTellOf(InactivityPeriods $periods): Builder
    {
        return $this->whoseTimeRunsSince(
            $periods->warnsWhoeverStoppedBy(Carbon::now()->toImmutable()),
            static fn (Builder $rows): Builder => $rows->whereNotNull('notice_id'),
        );
    }

    /**
     * The accounts kept because no notice about them reached anybody: the ones with their period over and, once
     * a notice failed, every one that should have been told of by now, while there is time to put it right.
     *
     * @return Builder<UserModel>
     */
    public function waitingForANotice(InactivityPeriods $periods): Builder
    {
        $now = Carbon::now()->toImmutable();
        $oneFailed = DeactivatedAccountModel::query()
            ->whereHas('notice', static fn (Builder $notice): Builder => $notice->whereNotNull('undelivered_at'))
            ->exists();

        return $this->whoseTimeRunsSince(
            $oneFailed ? $periods->warnsWhoeverStoppedBy($now) : $periods->isOverForWhoeverStoppedBy($now),
            static fn (Builder $rows): Builder => $rows->whereHas('notice', static fn (Builder $notice): Builder => $notice->whereNotNull('sent_at')->whereNull('undelivered_at')),
        );
    }

    /**
     * Accounts the administration deactivated by that moment, and that nobody kept since.
     *
     * @param  Closure(Builder<DeactivatedAccountModel>): Builder<DeactivatedAccountModel>  $except  rows to leave out besides
     * @return Builder<UserModel>
     */
    private function whoseTimeRunsSince(DateTimeImmutable $moment, Closure $except): Builder
    {
        $cutoff = $this->timezone->toStorage($moment);

        return UserModel::query()
            ->onlyTrashed()
            ->whereNull('anonymized_at')
            ->where('deleted_at', '<=', $cutoff)
            ->whereNotIn('id', AccountDeletionModel::query()->select('user_id'))
            ->whereNotIn('id', DeactivatedAccountModel::query()->select('user_id')
                ->where(static fn (Builder $rows): Builder => $except($rows)->orWhere('kept_at', '>', $cutoff)));
    }
}
