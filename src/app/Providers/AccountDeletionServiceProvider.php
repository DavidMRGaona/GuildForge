<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\DueAccountDeletionsInterface;
use App\Infrastructure\AccountDeletion\AccountDeletionService;
use App\Infrastructure\AccountDeletion\DueAccountDeletions;
use App\Infrastructure\AccountDeletion\ForgetDeletionOfRestoredAccount;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\ServiceProvider;

/** Leaving the site (core#1057): asking for it, cancelling it and the daily run that completes it */
final class AccountDeletionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AccountDeletionInterface::class, AccountDeletionService::class);
        $this->app->bind(DueAccountDeletionsInterface::class, DueAccountDeletions::class);
    }

    public function boot(): void
    {
        UserModel::observe(ForgetDeletionOfRestoredAccount::class);
    }
}
