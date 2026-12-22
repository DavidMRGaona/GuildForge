<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * Observes accounts (core#1057): one that comes back, however it does, is no longer on its way out.
 * In the same transaction, so a later deactivation by the administration never finds the old request.
 */
final class ForgetDeletionOfRestoredAccount
{
    public function restored(UserModel $user): void
    {
        AccountDeletionModel::query()->where('user_id', (string) $user->getKey())->delete();
    }
}
