<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountErasuresDTO;
use App\Application\AccountDeletion\DTOs\DeactivatedAccountsSweepDTO;
use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\AccountDeletion\Services\DeactivatedAccountsInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\AccountDeletion\ValueObjects\InactivityNotice;
use App\Domain\AccountDeletion\ValueObjects\InactivityPeriods;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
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
                DeactivatedAccountModel::query()->whereNull('kept_at')->delete();
                DeactivatedAccountModel::query()->update($this->withoutNotice());

                return new DeactivatedAccountsSweepDTO;
            }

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

            DeactivatedAccountModel::query()->updateOrCreate(['user_id' => $userId], ['kept_at' => Carbon::now()->startOfSecond(), ...$this->withoutNotice()]);

            return true;
        });
    }

    public function keptUntilAmong(array $userIds): array
    {
        $periods = $this->periodsToShow();

        if ($userIds === [] || ! $periods instanceof InactivityPeriods) {
            return [];
        }

        $rows = DeactivatedAccountModel::query()->whereIn('user_id', $userIds)->get()->keyBy('user_id');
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
            $until[(string) $user->id] = $periods->earliestEnd($this->rule->countsFrom($user, $row), $row?->notice(), $now);
        }

        return $until;
    }

    public function keptUntilFromNow(): ?DateTimeImmutable
    {
        $now = Carbon::now()->toImmutable();

        return $this->periodsToShow()?->earliestEnd($now, null, $now);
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
     * The accounts whose day has come. Goes over every notice given: the ones that no longer count are
     * forgotten, and the ones that reached nobody are marked, whatever their day, since by then the mail log
     * may have forgotten it.
     *
     * @return list<string>
     */
    private function due(InactivityPeriods $periods): array
    {
        $due = [];
        /** @var array<int, bool> $reached whether each notice reached somebody, by when it was sent */
        $reached = [];

        foreach (DeactivatedAccountModel::query()->whereNotNull('notice_sent_at')->lazyById(self::CHUNK, 'user_id') as $row) {
            try {
                $user = UserModel::query()->withTrashed()->find($row->user_id);
                $notice = $row->notice();
                $now = Carbon::now()->toImmutable();

                if (! $user instanceof UserModel || ! $this->rule->isOne($user)) {
                    $this->asRead($row)->delete();

                    continue;
                }

                $from = $this->rule->countsFrom($user, $row);

                if (! $notice instanceof InactivityNotice || ! $periods->stands($from, $notice, $now)) {
                    $this->forgetNotice($row);

                    continue;
                }

                if (! $notice->undelivered && ! ($reached[$notice->sentAt->getTimestamp()] ??= $this->notices->reachedSomebody($notice->sentAt))) {
                    $this->asRead($row)->update(['notice_undelivered_at' => Carbon::now()->startOfSecond()]);
                    Log::warning('A deactivated account is not anonymized: the notice to the administration reached nobody.', ['user_id' => $row->user_id]);

                    continue;
                }

                if ($periods->mayLeave($from, $notice, $now)) {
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

    /**
     * One notice for the whole run. What it tells of is written down in the transaction that sends it, so that
     * only a notice that reached somebody counts, and of two runs at once only one gives it: the other waits
     * for these rows and finds them told.
     */
    private function tell(InactivityPeriods $periods, AccountErasuresDTO $erasures): DeactivatedAccountsSweepDTO
    {
        $claimed = 0;

        try {
            return DB::transaction(function () use ($periods, $erasures, &$claimed): DeactivatedAccountsSweepDTO {
                [$claimed, $firstErasesAt] = $this->claim($periods);
                $sweep = $this->describe($erasures, $claimed, $firstErasesAt);

                if ($claimed === 0) {
                    $this->tellOfErasures($erasures);

                    return $sweep;
                }

                if (! $this->notices->deactivatedAccounts($sweep, $erasures, $this->modules->now())) {
                    throw new InactivityNoticeNotSentException('The notice reached nobody.');
                }

                return $sweep;
            });
        } catch (Throwable $exception) {
            Log::warning('The administration could not be told of deactivated accounts about to be anonymized; they are kept until it is.', [
                'accounts' => $claimed,
                'exception' => $exception::class,
            ]);
        }

        // What already happened is told all the same
        if ($claimed > 0) {
            $this->tellOfErasures($erasures);
        }

        return $this->describe($erasures, notTold: $claimed);
    }

    /**
     * @return array{int, ?DateTimeImmutable} how many, and the first day any of them may be anonymized from
     */
    private function claim(InactivityPeriods $periods): array
    {
        $now = Carbon::now()->startOfSecond()->toImmutable();
        $claimed = 0;
        $first = null;

        // In one order, so that two runs at once never wait for each other
        foreach ($this->rule->toTellOf($periods)->orderBy('id')->get(['id', 'deleted_at']) as $user) {
            $userId = (string) $user->id;
            DeactivatedAccountModel::query()->insertOrIgnore(['user_id' => $userId]);
            // Waits for whoever holds it: kept, or told of by another run, meanwhile
            $row = DeactivatedAccountModel::query()->lockForUpdate()->findOrFail($userId);
            $from = $this->rule->countsFrom($user, $row);

            if ($row->notice_sent_at !== null || ! $periods->toBeWarned($from, $now)) {
                continue;
            }

            $erasesAt = $periods->leavesAt($from, $now);
            $row->update(['notice_sent_at' => $now, 'erases_at' => $erasesAt, 'notice_undelivered_at' => null]);
            $claimed++;
            $first = $first instanceof DateTimeImmutable ? min($first, $erasesAt) : $erasesAt;
        }

        return [$claimed, $first];
    }

    /** With nothing about to go: only when there is something to put right */
    private function tellOfErasures(AccountErasuresDTO $erasures): void
    {
        if ($erasures->failed + $erasures->withModulesLeftOut === 0) {
            return;
        }

        if (! $this->notices->deactivatedAccounts($this->describe($erasures), $erasures, new ModulesLeftOutDTO) && $erasures->withModulesLeftOut > 0) {
            $this->eraser->logModulesNobodyWasToldOf($erasures);
        }
    }

    private function forgetNotice(DeactivatedAccountModel $row): void
    {
        $this->asRead($row)->whereNull('kept_at')->delete();
        $this->asRead($row)->update($this->withoutNotice());
    }

    /**
     * The row while it still holds the notice it was read with: one kept since then has none, and must not
     * be lost.
     *
     * @return Builder<DeactivatedAccountModel>
     */
    private function asRead(DeactivatedAccountModel $row): Builder
    {
        return DeactivatedAccountModel::query()->whereKey($row->user_id)->where('notice_sent_at', $row->getRawOriginal('notice_sent_at'));
    }

    private function describe(AccountErasuresDTO $erasures, int $told = 0, ?DateTimeImmutable $firstErasesAt = null, int $notTold = 0): DeactivatedAccountsSweepDTO
    {
        return new DeactivatedAccountsSweepDTO($told, $firstErasesAt, $notTold, $erasures->completed, $erasures->failed, $erasures->failedSources);
    }

    /**
     * @return array<string, null>
     */
    private function withoutNotice(): array
    {
        return ['notice_sent_at' => null, 'erases_at' => null, 'notice_undelivered_at' => null];
    }
}
