<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountErasuresDTO;
use App\Application\AccountDeletion\DTOs\DeactivatedAccountsSweepDTO;
use App\Application\AccountDeletion\DTOs\InactiveAccountsSweepDTO;
use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\ModuleLabels;
use App\Notifications\AccountDeletion\AccountDeletionsNotification;
use App\Notifications\AccountDeletion\DeactivatedAccountsNotification;
use App\Notifications\AccountDeletion\DeletionsBlockedNotification;
use App\Notifications\AccountDeletion\DeletionsFailedNotification;
use App\Notifications\AccountDeletion\InactiveAccountsNotification;
use App\Notifications\AccountDeletion\ModulesLeftOutNotification;
use App\Notifications\AccountDeletion\ModulesToBeLeftOutNotification;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * What the administration hears about accounts on their way out (core#1057): how many, until when and
 * which modules or sources, never whose. A notice that cannot be sent is logged and stops nothing, and
 * whoever remembers having told something does so only when told it was sent.
 */
final readonly class AccountDeletionNotices
{
    /** Held for a day once the administration was told of a cause */
    public const string BLOCKED_PREFIX = 'account_deletions:blocked:';

    public function __construct(
        private PermissionHolderFinder $holders,
        private ModuleLabels $labels,
        private TimezoneServiceInterface $timezone,
        private Cache $cache,
        private MailCategoryRegistryInterface $categories,
        private MailPreferenceServiceInterface $preferences,
        private OutgoingMail $mail,
    ) {}

    /**
     * @return bool whether somebody was told
     */
    public function modulesWouldBeLeftOut(int $accounts, ModulesLeftOutDTO $modules, DateTimeInterface $firstDue): bool
    {
        return $this->tell(fn (): ModulesToBeLeftOutNotification => new ModulesToBeLeftOutNotification(
            $accounts,
            $this->labels->of($modules->inactive),
            $this->labels->of($modules->undeclared),
            $modules->uninstalled,
            (string) $this->timezone->iso($firstDue),
        ));
    }

    /**
     * Said once, when it is already done: one that is not sent cannot be repeated later.
     *
     * @return bool whether somebody was told
     */
    public function modulesWereLeftOut(int $accounts, ModulesLeftOutDTO $modules): bool
    {
        return $this->tell(fn (): ModulesLeftOutNotification => new ModulesLeftOutNotification(
            $accounts,
            $this->labels->of($modules->inactive),
            $this->labels->of($modules->undeclared),
            $modules->uninstalled,
        ));
    }

    /**
     * @param  list<string>  $sources  empty when it was not a personal data source that failed
     */
    public function failed(int $accounts, array $sources): void
    {
        $this->tell(static fn (): DeletionsFailedNotification => new DeletionsFailedNotification($accounts, $sources));
    }

    /**
     * One for the whole run over the accounts nobody uses (core#1060), whatever happened to each.
     */
    public function inactiveAccounts(InactiveAccountsSweepDTO $sweep): void
    {
        $this->tell(fn (): InactiveAccountsNotification => new InactiveAccountsNotification(
            $sweep->deactivated,
            $this->timezone->iso($sweep->firstDue),
            $this->labels->of($sweep->modulesLeftOut->inactive),
            $this->labels->of($sweep->modulesLeftOut->undeclared),
            $sweep->modulesLeftOut->uninstalled,
            $sweep->failed,
            $sweep->failedSources,
            $sweep->unreachable,
            $sweep->unmailed,
        ));
    }

    /**
     * One for the whole run over the accounts the administration deactivated (core#1265). Sent at once: they
     * are only anonymized once this left with the whole notice, so whether it did has to be known here.
     *
     * @param  ModulesLeftOutDTO  $wouldStay  modules that would not follow in the ones about to go
     * @return bool whether it reached somebody (see reach())
     */
    public function deactivatedAccounts(DeactivatedAccountsSweepDTO $sweep, AccountErasuresDTO $erasures, ModulesLeftOutDTO $wouldStay): bool
    {
        return $this->tellNow(fn (): DeactivatedAccountsNotification => new DeactivatedAccountsNotification(
            $sweep->told,
            $this->timezone->iso($sweep->firstErasesAt),
            $this->named($wouldStay),
            $erasures->failed,
            $erasures->failedSources,
            $erasures->withModulesLeftOut,
            $this->named($erasures->modulesLeftOut),
        ));
    }

    /**
     * Whether a notice sent then may still count: false once it is known that it bounced for every one of the
     * people it is for and none of them has it in the bell, or when there is nobody left to act on it.
     */
    public function reachedSomebody(DateTimeInterface $sentAt): bool
    {
        return $this->holders->usersWhoCan(AccountDeletionsNotification::PERMISSION)->contains(
            fn (UserModel $holder): bool => ! $this->mail->didNotArrive($holder->email, $sentAt)
                || SiteNotificationModel::query()
                    ->where('user_id', (string) $holder->id)
                    ->where('category', CoreMailCategories::ACCOUNT_DELETIONS)
                    ->where('created_at', '>=', $this->timezone->toStorage($sentAt))
                    ->exists(),
        );
    }

    /**
     * Somebody could not ask for their deletion: with a source that fails, perhaps only that person;
     * without a readable grace period, nobody can. Told once a day per cause, however many times it is
     * tried; a notice that was not sent does not count.
     *
     * @param  list<string>  $sources  what fails; empty when the grace period cannot be read
     */
    public function blocked(array $sources): void
    {
        sort($sources, SORT_STRING);
        $key = self::BLOCKED_PREFIX.hash('sha256', implode('|', $sources));

        try {
            // Taken before sending, so two attempts at once never both tell
            if (! $this->cache->add($key, true, Carbon::now()->addDay())) {
                return;
            }
        } catch (Throwable) {
            // Without the cache, one notice too many beats none
        }

        if ($this->tell(static fn (): DeletionsBlockedNotification => new DeletionsBlockedNotification($sources))) {
            return;
        }

        try {
            $this->cache->forget($key);
        } catch (Throwable) {
            // It lasts a day at most
        }
    }

    /**
     * As tell(), but not queued: true only when it is known to have reached somebody.
     *
     * @param  Closure(): DeactivatedAccountsNotification  $notification
     */
    private function tellNow(Closure $notification): bool
    {
        try {
            $notice = $notification();
            $reached = false;

            foreach ($this->holders->usersWhoCan(AccountDeletionsNotification::PERMISSION) as $holder) {
                $reached = $this->reach($holder, $notice) || $reached;
            }

            return $reached;
        } catch (Throwable $exception) {
            Log::warning('A notice about account deletions could not be sent.', ['exception' => $exception::class]);

            return false;
        }
    }

    /**
     * By mail, or in the bell for whoever chose not to get these by mail: a mail somebody expects and that
     * never leaves is not made up for by a bell they may not look at.
     */
    private function reach(UserModel $holder, DeactivatedAccountsNotification $notice): bool
    {
        $byMail = $this->mail->leaves() && $this->delivers($holder, $notice, 'mail');
        $inBell = $this->delivers($holder, $notice, HasSiteNotification::CHANNEL);
        $category = $this->categories->forNotification($notice);

        return $category instanceof MailCategoryDTO && ! $this->preferences->receives($holder, $category) ? $inBell : $byMail;
    }

    /** In a savepoint: one that fails costs neither the other channel nor whoever comes next */
    private function delivers(UserModel $holder, DeactivatedAccountsNotification $notice, string $channel): bool
    {
        $delivered = false;

        try {
            $telling = $notice->telling(static function () use (&$delivered): void {
                $delivered = true;
            });
            DB::transaction(static fn () => Notification::sendNow($holder, $telling, [$channel]));
        } catch (Throwable $exception) {
            Log::warning('A notice about account deletions could not be sent to one of the people it is for.', [
                'user_id' => (string) $holder->id,
                'channel' => $channel,
                'exception' => $exception::class,
            ]);

            return false;
        }

        return $delivered;
    }

    /** The names people read, where only the technical ones are known */
    private function named(ModulesLeftOutDTO $modules): ModulesLeftOutDTO
    {
        return new ModulesLeftOutDTO($this->labels->of($modules->inactive), $this->labels->of($modules->undeclared), $modules->uninstalled);
    }

    /**
     * Whether it reached somebody: false when it could not be sent, or there is nobody to tell yet.
     *
     * @param  Closure(): AccountDeletionsNotification  $notification
     */
    private function tell(Closure $notification): bool
    {
        try {
            $holders = $this->holders->usersWhoCan(AccountDeletionsNotification::PERMISSION);
            Notification::send($holders, $notification());

            return $holders->isNotEmpty();
        } catch (Throwable $exception) {
            Log::warning('A notice about account deletions could not be sent.', ['exception' => $exception::class]);

            return false;
        }
    }
}
