<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountErasuresDTO;
use App\Application\AccountDeletion\DTOs\DeactivatedAccountsSweepDTO;
use App\Application\AccountDeletion\DTOs\InactiveAccountsSweepDTO;
use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailPauseServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\Mail\ValueObjects\MailPause;
use App\Domain\SiteNotifications\Repositories\SiteNotificationPreferenceRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Mail\Preferences\EffectiveMailDelivery;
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
        private EffectiveMailDelivery $deliveries,
        private MailPauseServiceInterface $pauses,
        private SiteNotificationPreferenceRepositoryInterface $bellChoices,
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
     * What the accounts erased in one run left: modules that did not follow and what somebody has to review
     * (core#1272). Said once, when it is already done: one that is not sent cannot be repeated later.
     *
     * @return bool whether somebody was told
     */
    public function dataWasLeft(AccountErasuresDTO $erasures): bool
    {
        return $this->tell(fn (): ModulesLeftOutNotification => (new ModulesLeftOutNotification(
            $erasures->leavingData,
            $this->labels->of($erasures->modulesLeftOut->inactive),
            $this->labels->of($erasures->modulesLeftOut->undeclared),
            $erasures->modulesLeftOut->uninstalled,
        ))->reviewing($erasures->toReview));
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
     * One for the whole run over the accounts the administration deactivated (core#1265), with the ones about
     * to be anonymized. Sent at once: they only are once this left with the whole notice, so whether it did has
     * to be known here. Null when it reached nobody.
     *
     * Each person is told the way they chose (NoticeWay). The bell does not make up for a mail that does not
     * leave, paused ones included: it counts only for whoever chose it. Everybody else gets it in the bell
     * besides once somebody was told, or a notice nobody got would be there again every day.
     *
     * @param  ModulesLeftOutDTO  $wouldStay  modules that would not follow in the ones about to go
     */
    public function deactivatedAccounts(DeactivatedAccountsSweepDTO $sweep, AccountErasuresDTO $erasures, ModulesLeftOutDTO $wouldStay): ?GivenNotice
    {
        $notice = $this->aboutDeactivatedAccounts($sweep, $erasures, $wouldStay);
        $since = Carbon::now()->startOfSecond();
        $left = false;
        $mails = [];
        $inBell = false;
        $besides = [];

        foreach ($this->holders->usersWhoCan(AccountDeletionsNotification::PERMISSION) as $holder) {
            $way = $this->wayOf($holder);

            if ($way === NoticeWay::Bell) {
                $inBell = $this->delivers($holder, $notice, HasSiteNotification::CHANNEL) || $inBell;

                continue;
            }

            $besides[] = $holder;

            if ($way === NoticeWay::Mail && $this->mail->leaves() && $this->delivers($holder, $notice, 'mail')) {
                $left = true;
                $mails[] = $this->mail->lastTo($holder->email, $since);
            }
        }

        if (! $left && ! $inBell) {
            return null;
        }

        foreach ($besides as $holder) {
            $this->delivers($holder, $notice, HasSiteNotification::CHANNEL);
        }

        return new GivenNotice(array_values(array_filter($mails)), $inBell);
    }

    /**
     * Whether nobody can be told now of deactivated accounts because of a pause of the mails: somebody would
     * be told without it.
     */
    public function onlyAPauseStopsThem(): bool
    {
        $paused = false;

        foreach ($this->holders->usersWhoCan(AccountDeletionsNotification::PERMISSION) as $holder) {
            $way = $this->wayOf($holder);

            if ($way === NoticeWay::Mail || $way === NoticeWay::Bell) {
                return false;
            }

            $paused = $paused || $way === NoticeWay::Paused;
        }

        return $paused;
    }

    /**
     * Not asked to MailPreferenceServiceInterface::receives(), which gives one answer for everything that holds
     * a mail back and lets it through when that cannot be read.
     */
    private function wayOf(UserModel $holder): NoticeWay
    {
        try {
            $category = $this->category();

            if (! $category instanceof MailCategoryDTO) {
                return NoticeWay::Unknown;
            }

            if ($this->deliveries->forUser($holder, $category) === MailDelivery::None) {
                // Not asked to its service, which shows the notice when this cannot be read
                $silenced = $this->bellChoices->disabledFor(UserId::fromString((string) $holder->id));

                return in_array($category->key, $silenced, true) ? NoticeWay::Nowhere : NoticeWay::Bell;
            }

            return $this->pauses->current($holder) instanceof MailPause ? NoticeWay::Paused : NoticeWay::Mail;
        } catch (Throwable $exception) {
            Log::warning('How somebody wants the notices about account deletions could not be read; they do not count as told.', [
                'user_id' => (string) $holder->id,
                'exception' => $exception::class,
            ]);

            return NoticeWay::Unknown;
        }
    }

    private function category(): ?MailCategoryDTO
    {
        return $this->categories->find(CoreMailCategories::ACCOUNT_DELETIONS);
    }

    /**
     * Only what became of the ones whose day had come: by every way it can.
     *
     * @return bool whether somebody was told
     */
    public function deactivatedAccountsErased(AccountErasuresDTO $erasures): bool
    {
        try {
            $notice = $this->aboutDeactivatedAccounts(new DeactivatedAccountsSweepDTO, $erasures, new ModulesLeftOutDTO);
            $told = false;

            foreach ($this->holders->usersWhoCan(AccountDeletionsNotification::PERMISSION) as $holder) {
                $byMail = $this->delivers($holder, $notice, 'mail');
                $told = $this->delivers($holder, $notice, HasSiteNotification::CHANNEL) || $byMail || $told;
            }

            return $told;
        } catch (Throwable $exception) {
            Log::warning('A notice about account deletions could not be sent.', ['exception' => $exception::class]);

            return false;
        }
    }

    private function aboutDeactivatedAccounts(DeactivatedAccountsSweepDTO $sweep, AccountErasuresDTO $erasures, ModulesLeftOutDTO $wouldStay): DeactivatedAccountsNotification
    {
        return new DeactivatedAccountsNotification(
            $sweep->told,
            $this->timezone->iso($sweep->firstErasesAt),
            $this->named($wouldStay),
            $erasures->failed,
            $erasures->failedSources,
            $erasures->leavingData,
            $this->named($erasures->modulesLeftOut),
            $erasures->toReview,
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

    /** At once, never queued. One that fails costs neither the other channel nor whoever comes next */
    private function delivers(UserModel $holder, DeactivatedAccountsNotification $notice, string $channel): bool
    {
        $delivered = false;

        try {
            $telling = $notice->telling(static function () use (&$delivered): void {
                $delivered = true;
            });
            Notification::sendNow($holder, $telling, [$channel]);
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
