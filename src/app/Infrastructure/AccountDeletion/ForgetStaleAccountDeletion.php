<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * Observes accounts (core#1057), in the same transaction as the change: one that comes back is no
 * longer on its way out, and one deactivated now has nothing to do with an earlier request that
 * outlived its return (restored around the model's events, say). Without it the daily run would
 * anonymize an account the administration only deactivated. AccountDeletionService writes its own row
 * after deactivating.
 */
final class ForgetStaleAccountDeletion
{
    public function restored(UserModel $user): void
    {
        $this->forget($user);
    }

    public function deleting(UserModel $user): void
    {
        // Deactivated again while already on its way out: the request stands, and so does its day
        if (! $user->trashed()) {
            $this->forget($user);
        }
    }

    private function forget(UserModel $user): void
    {
        AccountDeletionModel::query()->where('user_id', (string) $user->getKey())->delete();
    }
}
