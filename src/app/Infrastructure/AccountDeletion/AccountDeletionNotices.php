<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use App\Infrastructure\PersonalData\ModuleLabels;
use App\Notifications\AccountDeletion\AccountDeletionsNotification;
use App\Notifications\AccountDeletion\DeletionsBlockedNotification;
use App\Notifications\AccountDeletion\DeletionsFailedNotification;
use App\Notifications\AccountDeletion\InactiveModulesNotification;
use App\Notifications\AccountDeletion\ModulesLeftOutNotification;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * What the administration hears about accounts on their way out (core#1057): how many, until when and
 * which modules or sources, never whose. A notice that cannot be sent is logged and stops nothing.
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
     * @param  list<string>  $modules
     */
    public function modulesWouldKeepTheirData(int $accounts, array $modules, DateTimeInterface $firstDue): void
    {
        $this->tell(new InactiveModulesNotification($accounts, $this->labels->of($modules), (string) $this->timezone->iso($firstDue)));
    }

    /**
     * @param  list<string>  $modules
     */
    public function modulesKeptTheirData(int $accounts, array $modules): void
    {
        $this->tell(new ModulesLeftOutNotification($accounts, $this->labels->of($modules)));
    }

    /**
     * @param  list<string>  $sources  empty when it was not a personal data source that failed
     */
    public function failed(int $accounts, array $sources): void
    {
        $this->tell(new DeletionsFailedNotification($accounts, $sources));
    }

    /**
     * Somebody could not ask for their deletion, and nobody can until it is fixed. Told once a day per
     * cause, however many times it is tried.
     *
     * @param  list<string>  $sources  what fails; empty when the grace period cannot be read
     */
    public function blocked(array $sources): void
    {
        sort($sources, SORT_STRING);

        try {
            if (! $this->cache->add(self::BLOCKED_PREFIX.hash('sha256', implode('|', $sources)), true, Carbon::now()->addDay())) {
                return;
            }
        } catch (Throwable) {
            // Without the cache, one notice too many beats none
        }

        $this->tell(new DeletionsBlockedNotification($sources));
    }

    private function tell(AccountDeletionsNotification $notification): void
    {
        try {
            Notification::send($this->holders->usersWhoCan(AccountDeletionsNotification::PERMISSION), $notification);
        } catch (Throwable $exception) {
            Log::warning('A notice about account deletions could not be sent.', [
                'notification' => $notification::class,
                'exception' => $exception::class,
            ]);
        }
    }
}
