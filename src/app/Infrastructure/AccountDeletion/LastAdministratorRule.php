<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Domain\Enums\UserRole;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;

/**
 * The site never loses its only administrator by itself (core#1057): without one, nobody could answer
 * other people's requests, turn a module back on or restore an account. Read from the stored role, as
 * one paused for want of two-factor authentication comes back when its holder turns it on; deactivated
 * and anonymized accounts and bots do not count.
 */
final readonly class LastAdministratorRule
{
    /**
     * @param  bool  $lock  inside the transaction that deactivates the account: two administrators
     *                      leaving at once wait for each other, so the second one is refused
     */
    public function isLast(UserModel $user, bool $lock = false): bool
    {
        if (! $user->roles()->where('roles.name', UserRole::Admin->value)->exists()) {
            return false;
        }

        if ($lock) {
            RoleModel::query()->where('name', UserRole::Admin->value)->lockForUpdate()->first(['id']);
        }

        return UserModel::query()
            ->whereNull('anonymized_at')
            ->whereKeyNot($user->getKey())
            ->whereHas('roles', static fn (Builder $roles): Builder => $roles->where('name', UserRole::Admin->value))
            ->doesntExist();
    }
}
