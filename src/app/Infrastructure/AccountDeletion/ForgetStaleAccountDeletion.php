<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Infrastructure\Persistence\Eloquent\Models\AccountDeactivationReasonModel;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\AccountInactivityNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;

/**
 * Observes accounts (core#1057), in the same transaction as the change: one that comes back is no
 * longer on its way out, and one deactivated now has nothing to do with an earlier request that
 * outlived its return (restored around the model's events, say). Without it the daily run would
 * anonymize an account the administration only deactivated. AccountDeletionService writes its own row
 * after deactivating.
 *
 * The warning for lack of use (core#1060) goes both times too: deactivated, its owner could not sign in to
 * keep the account, so once back it is owed a whole new one. So do how long a deactivated account was kept and
 * the notice about it (core#1265): deactivated again, it starts from zero. And why it was deactivated
 * (core#1317), which its owner was told while it was.
 */
final class ForgetStaleAccountDeletion
{
    public function restored(UserModel $user): void
    {
        $this->requestsOf($user)->delete();
        $this->forgetInactivityNotice($user);
        $this->forgetDeactivation($user);
    }

    public function deleting(UserModel $user): void
    {
        // Only while the account is still active: deactivated again when already on its way out, the
        // request stands, and so does its day. The deletion itself asks the database, never this copy,
        // which may have been read before the owner asked for it
        $this->requestsOf($user)
            ->whereIn('user_id', UserModel::query()->withBots()->select('id')->whereKey($user->getKey()))
            ->delete();
        $this->forgetInactivityNotice($user);
        $this->forgetDeactivation($user);
    }

    private function forgetInactivityNotice(UserModel $user): void
    {
        AccountInactivityNoticeModel::query()->whereKey($user->getKey())->delete();
    }

    private function forgetDeactivation(UserModel $user): void
    {
        DeactivatedAccountModel::query()->whereKey($user->getKey())->delete();
        AccountDeactivationReasonModel::query()->where('user_id', (string) $user->getKey())->delete();
    }

    /**
     * @return Builder<AccountDeletionModel>
     */
    private function requestsOf(UserModel $user): Builder
    {
        return AccountDeletionModel::query()->where('user_id', (string) $user->getKey());
    }
}
