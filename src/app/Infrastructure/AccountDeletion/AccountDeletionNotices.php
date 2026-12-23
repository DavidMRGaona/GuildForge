<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\InactiveAccountsSweepDTO;
use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use App\Infrastructure\PersonalData\ModuleLabels;
use App\Notifications\AccountDeletion\AccountDeletionsNotification;
use App\Notifications\AccountDeletion\DeletionsBlockedNotification;
use App\Notifications\AccountDeletion\DeletionsFailedNotification;
use App\Notifications\AccountDeletion\InactiveAccountsNotification;
use App\Notifications\AccountDeletion\ModulesLeftOutNotification;
use App\Notifications\AccountDeletion\ModulesToBeLeftOutNotification;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Carbon;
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
