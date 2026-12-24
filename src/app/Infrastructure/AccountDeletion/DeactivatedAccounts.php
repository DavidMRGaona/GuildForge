<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountErasuresDTO;
use App\Application\AccountDeletion\DTOs\DeactivatedAccountsSweepDTO;
use App\Application\AccountDeletion\DTOs\DeactivatedAccountsWaitingDTO;
use App\Application\AccountDeletion\Services\DeactivatedAccountsInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\AccountDeletion\ValueObjects\InactivityNotice;
use App\Domain\AccountDeletion\ValueObjects\InactivityPeriods;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Notices first come true or are forgotten, then a new one goes out, as with the accounts nobody uses
 * (InactiveAccounts), whose periods these follow. Here nobody can sign in to keep the account: it is the
 * administration that is told, once for all of them, and that may keep any.
 */
final readonly class DeactivatedAccounts implements DeactivatedAccountsInterface
{
    /** Why they go, for the log: the ones on their way out say `self` or `inactive` */
    private const string REASON = 'deactivated';

    private const int CHUNK = 100;

    public function __construct(
        private DeactivatedAccountRule $rule,
        private AccountEraser $eraser,
        private ModulesThatWouldStay $modules,
        private AccountDeletionNotices $notices,
        private ImpersonationContextInterface $impersonation,
    ) {}

    public function sweep(): DeactivatedAccountsSweepDTO
    {
        try {
            $periods = $this->rule->periods();

            if (! $periods instanceof InactivityPeriods) {
                // Told of a day that no longer holds: switched on again, everything is told from the start
                DeactivatedAccountNoticeModel::query()->delete();
                $this->forgetRowsThatSayNothing();

                return new DeactivatedAccountsSweepDTO;
            }

            $this->forgetNoticesCutShort();
            $due = $this->due($periods);
        } catch (Throwable $exception) {
            Log::warning('Deactivated accounts could not be looked for; nothing was done this time.', ['exception' => $exception::class]);

            return new DeactivatedAccountsSweepDTO;
        }

        $erasures = $this->eraser->erase(array_fill_keys($due, self::REASON), fn (?UserModel $user): bool => $this->rule->mayBeErased($user));

        return $this->tell($periods, $erasures);
    }

    public function keep(string $userId): bool
    {
        if ($this->impersonation->isActive() || ! Str::isUuid($userId)) {
            return false;
        }

        return DB::transaction(function () use ($userId): bool {
            AccountRowLock::hold($userId);

            // Restored, anonymized or on its way out since it was on somebody's screen
            if (! $this->rule->isOne(UserModel::query()->withTrashed()->find($userId))) {
                return false;
            }

            DeactivatedAccountModel::query()->updateOrCreate(['user_id' => $userId], ['kept_at' => Carbon::now()->startOfSecond(), 'notice_id' => null, 'erases_at' => null]);

            return true;
        });
    }

    public function keptUntilAmong(array $userIds): array
    {
        $periods = $this->periodsToShow();

        if ($userIds === [] || ! $periods instanceof InactivityPeriods) {
            return [];
        }

        $rows = DeactivatedAccountModel::query()->with('notice')->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $now = Carbon::now()->toImmutable();
        $until = [];

        $accounts = UserModel::query()
            ->onlyTrashed()
            ->whereNull('anonymized_at')
            ->whereIn('id', $userIds)
            ->whereNotIn('id', AccountDeletionModel::query()->select('user_id'))
            ->get(['id', 'deleted_at']);

        foreach ($accounts as $user) {
            $row = $rows->get((string) $user->id);
            $until[(string) $user->id] = $periods->earliestEnd($this->rule->countsFrom($user, $row), $row?->told(), $now);
        }

        return $until;
    }

    public function keptUntilFromNow(): ?DateTimeImmutable
    {
        $now = Carbon::now()->toImmutable();

        return $this->periodsToShow()?->earliestEnd($now, null, $now);
    }

    public function waitingForANotice(): DeactivatedAccountsWaitingDTO
    {
        $periods = $this->periodsToShow();

        $accounts = $periods instanceof InactivityPeriods ? $this->rule->waitingForANotice($periods)->count() : 0;

        return new DeactivatedAccountsWaitingDTO($accounts, $accounts > 0 && $this->notices->onlyAPauseStopsThem());
    }

    private function periodsToShow(): ?InactivityPeriods
    {
        try {
            return $this->rule->periods();
        } catch (RetentionPolicyUnavailableException) {
            // Its reader has warned already, and nothing is anonymized while it lasts
            return null;
        }
    }

    /**
     * The accounts whose day has come. Goes over every one told of: a notice that no longer counts is
     * forgotten.
     *
     * @return list<string>
     */
    private function due(InactivityPeriods $periods): array
    {
        $due = [];
        /** @var array<string, bool> $reached by notice */
        $reached = [];

        $rows = DeactivatedAccountModel::query()
            ->with('notice')
            ->whereHas('notice', static fn (Builder $notice): Builder => $notice->whereNotNull('sent_at'))
            ->lazyById(self::CHUNK, 'user_id');

        foreach ($rows as $row) {
            try {
                $user = UserModel::query()->withTrashed()->find($row->user_id);
                $told = $row->told();
                $now = Carbon::now()->toImmutable();

                if (! $user instanceof UserModel || ! $this->rule->isOne($user)) {
                    $this->asRead($row)->delete();

                    continue;
                }

                $from = $this->rule->countsFrom($user, $row);

                if (! $told instanceof InactivityNotice || ! $row->notice instanceof DeactivatedAccountNoticeModel || ! $periods->stands($from, $told, $now)) {
                    $this->forgetNotice($row);

                    continue;
                }

                // Asked whatever the day: by then the mail log may have forgotten it
                if (! ($reached[$row->notice->id] ??= $this->reachedSomebody($row->notice))) {
                    // Told of again from the start: the whole notice counts from the new one
                    if ($this->rule->isTimeForAnother($row->notice)) {
                        $this->forgetNotice($row);
                    }

                    continue;
                }

                if ($periods->mayLeave($from, $told, $now)) {
                    $due[] = $row->user_id;
                }
            } catch (Throwable $exception) {
                Log::warning('A deactivated account could not be checked; it is tried again on the next run.', [
                    'user_id' => $row->user_id,
                    'exception' => $exception::class,
                ]);
            }
        }

        return $due;
    }

    /** Written down either way, so that it is found out once and does not depend on the mail log for ever */
    private function reachedSomebody(DeactivatedAccountNoticeModel $notice): bool
    {
        if ($notice->undelivered_at !== null) {
            return false;
        }

        $now = Carbon::now()->startOfSecond();

        if (! $this->rule->reachedSomebody($notice)) {
            $notice->update(['undelivered_at' => $now]);
            Log::warning('Deactivated accounts are not anonymized: the notice to the administration is not known to have arrived.', ['notice_id' => $notice->id]);

            return false;
        }

        if ($notice->arrived_at === null && $notice->sent_at?->copy()->addDays(AccountDeletionRules::NOTICE_ARRIVED_AFTER_DAYS)->lte($now)) {
            $notice->update(['arrived_at' => $now]);
        }

        return true;
    }

    /**
     * One notice for the whole run. The accounts it names are taken first, so that of two runs at once only
     * one tells of them, and it is sent with nothing locked nor pending: a mail that bounces at once finds its
     * row in the mail log. It counts only once it is written down that it left.
     */
    private function tell(InactivityPeriods $periods, AccountErasuresDTO $erasures): DeactivatedAccountsSweepDTO
    {
        $notice = null;
        $claimed = 0;

        try {
            [$notice, $claimed, $firstErasesAt] = DB::transaction(fn (): array => $this->claim($periods));

            if ($notice instanceof DeactivatedAccountNoticeModel) {
                $sweep = $this->describe($erasures, $claimed, $firstErasesAt);
                $given = $this->notices->deactivatedAccounts($sweep, $erasures, $this->modules->now());

                if (! $given instanceof GivenNotice) {
                    throw new InactivityNoticeNotSentException('The notice reached nobody.');
                }

                $now = Carbon::now()->startOfSecond();
                $notice->update(['sent_at' => $now, 'mails' => $given->mails, 'arrived_at' => $given->arrived ? $now : null]);

                return $sweep;
            }
        } catch (Throwable $exception) {
            Log::warning('The administration could not be told of deactivated accounts about to be anonymized; they are kept until it is.', [
                'accounts' => $claimed,
                'exception' => $exception::class,
            ]);
            $this->release($notice);
        }

        // What already happened is told all the same
        $this->tellOfErasures($erasures);

        return $this->describe($erasures, notTold: $claimed);
    }

    /**
     * @return array{?DeactivatedAccountNoticeModel, int, ?DateTimeImmutable} the notice to send, null with nothing to tell, how many it names and the first day any of them may be anonymized from
     */
    private function claim(InactivityPeriods $periods): array
    {
        if ($this->rule->oneFailedNotLongAgo()) {
            return [null, 0, null];
        }

        // In one order, so that two runs at once never wait for each other
        $candidates = $this->rule->toTellOf($periods)->orderBy('id')->get(['id', 'deleted_at']);

        if ($candidates->isEmpty()) {
            return [null, 0, null];
        }

        $notice = DeactivatedAccountNoticeModel::query()->create();
        $now = Carbon::now()->startOfSecond()->toImmutable();
        $days = array_values(array_filter($candidates
            ->map(fn (UserModel $user): ?DateTimeImmutable => $this->claimOne($user, $notice, $periods, $now))
            ->all()));

        if ($days === []) {
            $notice->delete();

            return [null, 0, null];
        }

        return [$notice, count($days), min($days)];
    }

    /**
     * @return DateTimeImmutable|null the day it may be anonymized from; null when it is not to be told of any more
     */
    private function claimOne(UserModel $user, DeactivatedAccountNoticeModel $notice, InactivityPeriods $periods, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $userId = (string) $user->id;
        DeactivatedAccountModel::query()->insertOrIgnore(['user_id' => $userId]);
        // Waits for whoever holds it: kept, restored or told of by another run meanwhile
        $row = DeactivatedAccountModel::query()->lockForUpdate()->find($userId);

        if (! $row instanceof DeactivatedAccountModel || $row->notice_id !== null) {
            return null;
        }

        $from = $this->rule->countsFrom($user, $row);

        if (! $periods->toBeWarned($from, $now)) {
            return null;
        }

        $erasesAt = $periods->leavesAt($from, $now);
        $row->update(['notice_id' => $notice->id, 'erases_at' => $erasesAt]);

        return $erasesAt;
    }

    /** It did not leave: what it named is told of again on the next run. If this fails too, forgetNoticesCutShort() does it */
    private function release(?DeactivatedAccountNoticeModel $notice): void
    {
        try {
            $notice?->delete();
            $this->forgetRowsThatSayNothing();
        } catch (Throwable $exception) {
            Log::warning('A notice about deactivated accounts that did not leave could not be forgotten yet.', ['exception' => $exception::class]);
        }
    }

    /** The ones of a run that died while sending, and the ones that name nobody any more. Not one just begun: another run may be sending it */
    private function forgetNoticesCutShort(): void
    {
        DeactivatedAccountNoticeModel::query()
            ->where('created_at', '<', Carbon::now()->subHour())
            ->where(static fn (Builder $notices): Builder => $notices
                ->whereNull('sent_at')
                ->orWhereNotIn('id', DeactivatedAccountModel::query()->select('notice_id')->whereNotNull('notice_id')))
            ->delete();
        $this->forgetRowsThatSayNothing();
    }

    /** Neither kept nor told of: the same as having no row */
    private function forgetRowsThatSayNothing(): void
    {
        DeactivatedAccountModel::query()->whereNull('notice_id')->whereNull('kept_at')->delete();
        DeactivatedAccountModel::query()->whereNull('notice_id')->whereNotNull('erases_at')->update(['erases_at' => null]);
    }

    /** With nothing about to go: only when there is something to put right */
    private function tellOfErasures(AccountErasuresDTO $erasures): void
    {
        if ($erasures->failed + $erasures->withModulesLeftOut === 0) {
            return;
        }

        if (! $this->notices->deactivatedAccountsErased($erasures) && $erasures->withModulesLeftOut > 0) {
            $this->eraser->logModulesNobodyWasToldOf($erasures);
        }
    }

    private function forgetNotice(DeactivatedAccountModel $row): void
    {
        $this->asRead($row)->whereNull('kept_at')->delete();
        $this->asRead($row)->update(['notice_id' => null, 'erases_at' => null]);
    }

    /**
     * The row while it still holds the notice it was read with: one kept since then has none, and must not
     * be lost.
     *
     * @return Builder<DeactivatedAccountModel>
     */
    private function asRead(DeactivatedAccountModel $row): Builder
    {
        return DeactivatedAccountModel::query()->whereKey($row->user_id)->where('notice_id', $row->notice_id);
    }

    private function describe(AccountErasuresDTO $erasures, int $told = 0, ?DateTimeImmutable $firstErasesAt = null, int $notTold = 0): DeactivatedAccountsSweepDTO
    {
        return new DeactivatedAccountsSweepDTO($told, $firstErasesAt, $notTold, $erasures->completed, $erasures->failed, $erasures->failedSources);
    }
}
