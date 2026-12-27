<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\InactiveAccountsSweepDTO;
use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\InactiveAccountsInterface;
use App\Application\Authorization\Services\MembersRegisterMemoryInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use App\Domain\AccountDeletion\Exceptions\AccountDeletionRefusedException;
use App\Domain\AccountDeletion\ValueObjects\InactivityNotice;
use App\Domain\AccountDeletion\ValueObjects\InactivityPeriods;
use App\Infrastructure\Persistence\Eloquent\Models\AccountInactivityNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use App\Notifications\AccountDeletion\AccountInactivityNotification;
use DateTimeImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Warnings first come true or are forgotten, then new ones go out. A warning only counts while nothing has
 * changed since: each run forgets the one of an account that is used again, joined the association, got a
 * role or has a longer period now, so whatever happens later, it is warned again from the start.
 *
 * A warning is written down and committed first, then sent with nothing pending, and counts only once it is
 * written down that it left and nothing says that it bounced (core#1270), as the notices about deactivated
 * accounts do (DeactivatedAccounts).
 *
 * Both send mail, to the same limit per run: the deactivations first, since theirs brings the link back.
 */
final readonly class InactiveAccounts implements InactiveAccountsInterface
{
    private const int CHUNK = 100;

    public function __construct(
        private InactiveAccountRule $rule,
        private AccountUse $use,
        private MembersRegisterMemoryInterface $registerMemory,
        private AccountDeletionInterface $deletions,
        private AccountDeletionNotices $notices,
        private OutgoingMail $mail,
        private SiteBrandingServiceInterface $branding,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function sweep(): InactiveAccountsSweepDTO
    {
        try {
            // Also while the period is switched off: accounts count from when use began to be written down
            $begins = $this->use->startCounting();
            // The same for the members register, whose absence must be told from never having had one (core#1260)
            $this->registerMemory->remember();
            $periods = $this->rule->periods();

            if (! $periods instanceof InactivityPeriods) {
                // Told of a day that no longer holds: switched on again, everybody is warned from the start
                AccountInactivityNoticeModel::query()->delete();

                return new InactiveAccountsSweepDTO;
            }

            // It is the first run, or the day to count from was lost: whoever is left with one is warned tomorrow
            if ($begins) {
                return new InactiveAccountsSweepDTO;
            }

            // Neither the warning nor the link to come back would reach anybody
            if (! $this->mail->leaves()) {
                Log::info('Inactive accounts were not looked for: no mail would leave now.');

                return new InactiveAccountsSweepDTO;
            }

            $this->forgetWarningsThatProveNothing();
        } catch (Throwable $exception) {
            Log::warning('Inactive accounts could not be looked for; nothing was done this time.', ['exception' => $exception::class]);

            return new InactiveAccountsSweepDTO;
        }

        $sweep = $this->deactivate($periods);

        if ($sweep->deactivated + $sweep->failed + $sweep->unreachable > 0) {
            $this->notices->inactiveAccounts($sweep);
        }

        return $this->warnNext($periods, $sweep);
    }

    private function deactivate(InactivityPeriods $periods): InactiveAccountsSweepDTO
    {
        $deactivated = 0;
        $failed = 0;
        $unreachable = 0;
        $unmailed = 0;
        $firstDue = null;
        $sources = [];
        $modules = new ModulesLeftOutDTO;

        foreach ($this->warned() as $notice) {
            // Until more is known, the day it was told
            $owed = $notice->undelivered_at === null && ! $notice->leaves_at->isFuture();

            try {
                $user = UserModel::query()->find($notice->user_id);
                $told = $notice->told();

                if (! $user instanceof UserModel || ! $told instanceof InactivityNotice) {
                    $this->asRead($notice)->delete();

                    continue;
                }

                $now = Carbon::now()->toImmutable();
                $lastUse = $this->use->lastUse($user);
                $owed = $periods->mayLeave($lastUse, $told, $now);

                // It no longer counts
                if (! $periods->stands($lastUse, $told, $now) || $this->rule->isKept($user)) {
                    $this->asRead($notice)->delete();

                    continue;
                }

                // Asked about every one, whatever its day: the mail log may have forgotten it by then
                if (! $this->arrived($user, $notice)) {
                    $unreachable++;

                    continue;
                }

                // The mail with the link to come back goes with it: without it, tomorrow
                if (! $owed || $deactivated >= AccountDeletionRules::INACTIVITY_MAILS_PER_RUN || ! $this->mail->leaves()) {
                    continue;
                }

                $requested = $this->deletions->request($notice->user_id, AccountDeletionReason::Inactivity);
                $deactivated++;
                $unmailed += $requested->mailFailed ? 1 : 0;
                $firstDue ??= $requested->deletion->dueAt;
                $modules = $modules->with($requested->modulesLeftOut);
            } catch (AccountDeletionRefusedException $refused) {
                // Used, or deactivated by somebody else, since it was read here
                if (in_array($refused->reason, [AccountDeletionRefusal::NotInactive, AccountDeletionRefusal::UnknownAccount], true)) {
                    continue;
                }

                $failed++;
                $sources = [...$sources, ...$refused->failedSources];
                Log::error('An inactive account could not be deactivated; it is tried again on the next run', [
                    'user_id' => $notice->user_id,
                    'reason' => $refused->reason->value,
                    'sources' => $refused->failedSources,
                ]);
            } catch (Throwable $exception) {
                // Something could not be read, but it was not to leave yet: nothing failed
                if (! $owed) {
                    Log::warning('An inactive account already warned could not be checked; it is tried again on the next run.', [
                        'user_id' => $notice->user_id,
                        'exception' => $exception::class,
                    ]);

                    continue;
                }

                $failed++;
                Log::error('An inactive account could not be deactivated; it is tried again on the next run', [
                    'user_id' => $notice->user_id,
                    'exception' => $exception::class,
                ]);
            }
        }

        return new InactiveAccountsSweepDTO(
            deactivated: $deactivated,
            firstDue: $firstDue,
            modulesLeftOut: $modules,
            failed: $failed,
            failedSources: array_values(array_unique($sources)),
            unreachable: $unreachable,
            unmailed: $unmailed,
        );
    }

    /**
     * The ones of a run that died while sending: whether they left is not known, so they go again. Not one just
     * begun, which another run may be sending. And the ones from before the mail log was followed (core#1270),
     * whose bounce may have been lost: nobody leaves with one of those, and waiting for them to expire would
     * only delay the one that counts.
     */
    private function forgetWarningsThatProveNothing(): void
    {
        AccountInactivityNoticeModel::query()
            ->whereNull('undelivered_at')
            ->where(static fn (Builder $notices): Builder => $notices
                ->whereNull('created_at')
                ->orWhere(static fn (Builder $cut): Builder => $cut->whereNull('sent_at')->where('created_at', '<', Carbon::now()->subHour())))
            ->delete();
    }

    /**
     * The warning while it is still the one that was read: the account may have been warned again since, in the
     * same row.
     *
     * @return Builder<AccountInactivityNoticeModel>
     */
    private function asRead(AccountInactivityNoticeModel $notice): Builder
    {
        return AccountInactivityNoticeModel::query()->whereKey($notice->user_id)->where('created_at', $notice->getRawOriginal('created_at'));
    }

    /**
     * Not the ones being sent now by another run. Those that cannot be read wait for the next run: what was done
     * with the others still has to be told.
     *
     * @return Generator<AccountInactivityNoticeModel>
     */
    private function warned(): Generator
    {
        try {
            yield from AccountInactivityNoticeModel::query()->whereNotNull('sent_at')->lazyById(self::CHUNK, 'user_id');
        } catch (Throwable $exception) {
            Log::warning('The inactive accounts already warned could not be read; the rest wait for the next run.', ['exception' => $exception::class]);
        }
    }

    /**
     * False the first time it is found out that it did not, or that nothing shows it did: it warned nobody. It
     * stays written down, so that it is told once and the address is not written to every day, until it no
     * longer counts and the account is warned again.
     */
    private function arrived(UserModel $user, AccountInactivityNoticeModel $notice): bool
    {
        if ($notice->undelivered_at !== null) {
            return true;
        }

        if (! $this->rule->arrived($user, $notice)) {
            $this->asRead($notice)->update(['undelivered_at' => Carbon::now()]);
            Log::info('An inactive account stays in use: its warning is not known to have arrived.', ['user_id' => $notice->user_id]);

            return false;
        }

        if ($notice->arrived_at === null && $notice->sent_at !== null && $this->mail->bounceWouldBeKnown($notice->sent_at)) {
            $this->asRead($notice)->update(['arrived_at' => Carbon::now()]);
        }

        return true;
    }

    private function warnNext(InactivityPeriods $periods, InactiveAccountsSweepDTO $done): InactiveAccountsSweepDTO
    {
        $warned = 0;
        $notWarned = 0;
        $membershipUnknown = 0;

        try {
            // In no order: the ones whose mail always fails would otherwise leave no room for the rest
            foreach ($this->rule->toWarn($periods)->pluck('id')->shuffle() as $userId) {
                if ($done->deactivated + $warned + $notWarned >= AccountDeletionRules::INACTIVITY_MAILS_PER_RUN || ! $this->mail->leaves()) {
                    break;
                }

                $userId = (string) $userId;

                try {
                    match ($this->warn($userId, $periods)) {
                        InactiveAccountWarning::Sent => $warned++,
                        InactiveAccountWarning::MembershipUnknown => $membershipUnknown++,
                        InactiveAccountWarning::NotNeeded => null,
                    };
                } catch (Throwable $exception) {
                    $notWarned++;
                    Log::warning('An inactive account could not be warned; it is tried again on the next run.', [
                        'user_id' => $userId,
                        'exception' => $exception::class,
                    ]);
                }
            }
        } catch (Throwable $exception) {
            Log::warning('The inactive accounts to warn could not be read; the rest wait for the next run.', ['exception' => $exception::class]);
        }

        if ($membershipUnknown > 0) {
            // Otherwise nobody would learn why accounts past their period are still there
            Log::warning('Accounts past their period of inactivity were left alone: whether they are members of the association is not known.', ['accounts' => $membershipUnknown]);
        }

        return $done->withWarnings($warned, $notWarned, $membershipUnknown);
    }

    /**
     * Written down first, so that of two runs at once only one warns, and sent with nothing locked nor pending: a
     * mail that bounces at once finds its row in the mail log. One that left and could not be written down as
     * sent goes again tomorrow.
     *
     * @throws InactivityNoticeNotSentException
     */
    private function warn(string $userId, InactivityPeriods $periods): InactiveAccountWarning
    {
        $claimed = $this->claim($userId, $periods);

        if ($claimed instanceof InactiveAccountWarning) {
            return $claimed;
        }

        [$user, $notice] = $claimed;

        $since = Carbon::now()->startOfSecond();

        try {
            $this->send($user, $notice->leaves_at->toImmutable());
            // No row to write on when the account was deactivated or erased, or the period switched off, meanwhile
            $this->asRead($notice)->update([
                'sent_at' => Carbon::now()->startOfSecond(),
                'mail_id' => $this->mail->lastTo($user->email, $since),
            ]);
        } catch (Throwable $exception) {
            $this->release($notice);

            throw $exception;
        }

        return InactiveAccountWarning::Sent;
    }

    /** It did not leave: tried again on the next run. If this fails too, forgetWarningsThatProveNothing() does it */
    private function release(AccountInactivityNoticeModel $notice): void
    {
        try {
            $this->asRead($notice)->delete();
        } catch (Throwable $exception) {
            Log::warning('The warning of an inactive account that did not leave could not be forgotten yet.', [
                'user_id' => $notice->user_id,
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @return array{UserModel, AccountInactivityNoticeModel}|InactiveAccountWarning the warning to send, or why there is none
     */
    private function claim(string $userId, InactivityPeriods $periods): array|InactiveAccountWarning
    {
        return DB::transaction(function () use ($userId, $periods): array|InactiveAccountWarning {
            AccountRowLock::hold($userId);
            $user = UserModel::query()->find($userId);
            $now = Carbon::now()->startOfSecond()->toImmutable();

            if (! $user instanceof UserModel) {
                return InactiveAccountWarning::NotNeeded;
            }

            $lastUse = $this->use->lastUse($user);

            if (! $periods->toBeWarned($lastUse, $now) || AccountInactivityNoticeModel::query()->whereKey($userId)->exists()) {
                return InactiveAccountWarning::NotNeeded;
            }

            $standing = $this->rule->standingOf($user);

            if ($standing !== InactiveAccountStanding::MayLeave) {
                return $standing === InactiveAccountStanding::MembershipUnknown && $periods->isOver($lastUse, $now)
                    ? InactiveAccountWarning::MembershipUnknown
                    : InactiveAccountWarning::NotNeeded;
            }

            return [$user, AccountInactivityNoticeModel::query()->create(['user_id' => $userId, 'created_at' => $now, 'leaves_at' => $periods->leavesAt($lastUse, $now)])];
        });
    }

    /**
     * Not queued: whether it left has to be known here. A mail stopped by the mail settings or by a listener
     * ends without an error, and then nothing says it was sent.
     *
     * @throws InactivityNoticeNotSentException
     */
    private function send(UserModel $user, DateTimeImmutable $leavesAt): void
    {
        $sent = false;

        $user->notifyNow(new AccountInactivityNotification(
            $this->branding->siteName(),
            (string) $this->timezone->iso($leavesAt),
            static function () use (&$sent): void {
                $sent = true;
            },
        ));

        if (! $sent) {
            throw new InactivityNoticeNotSentException('The warning was stopped before it was sent.');
        }
    }
}
