<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\AccountDeletion\Services\AccountDeactivationInterface;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\AccountRestorationInterface;
use App\Application\AccountDeletion\Services\DeactivatedAccountsInterface;
use App\Application\AccountDeletion\Services\DueAccountDeletionsInterface;
use App\Application\AccountDeletion\Services\InactiveAccountsInterface;
use App\Infrastructure\AccountDeletion\AccountDeactivation;
use App\Infrastructure\AccountDeletion\AccountDeletionService;
use App\Infrastructure\AccountDeletion\AccountRestoration;
use App\Infrastructure\AccountDeletion\AccountUse;
use App\Infrastructure\AccountDeletion\DeactivatedAccounts;
use App\Infrastructure\AccountDeletion\DueAccountDeletions;
use App\Infrastructure\AccountDeletion\ForgetStaleAccountDeletion;
use App\Infrastructure\AccountDeletion\InactiveAccounts;
use App\Infrastructure\AccountDeletion\RecordSignIn;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Leaving the site (core#1057): asking for it, cancelling it, restoring an account (core#1271), the accounts nobody uses (core#1060), the ones the administration deactivated (core#1265) and the daily runs */
final class AccountDeletionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AccountDeletionInterface::class, AccountDeletionService::class);
        $this->app->bind(AccountDeactivationInterface::class, AccountDeactivation::class);
        $this->app->bind(AccountRestorationInterface::class, AccountRestoration::class);
        $this->app->bind(DueAccountDeletionsInterface::class, DueAccountDeletions::class);
        $this->app->bind(InactiveAccountsInterface::class, InactiveAccounts::class);
        $this->app->bind(DeactivatedAccountsInterface::class, DeactivatedAccounts::class);
        $this->app->when(AccountUse::class)
            ->needs(DailyWarnings::class)
            ->give(static fn (): DailyWarnings => new DailyWarnings(AccountUse::WARNING_PREFIX, static fn () => Cache::store()));
    }

    public function boot(): void
    {
        UserModel::observe(ForgetStaleAccountDeletion::class);
        Event::listen(Login::class, RecordSignIn::class);
    }
}
