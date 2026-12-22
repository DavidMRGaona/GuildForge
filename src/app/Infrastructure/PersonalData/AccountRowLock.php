<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * Holds an account's `users` row until the transaction ends, before an erasure touches anything else
 * of it (core#1057). Whatever changes several things of an account takes that row first (public name,
 * two-factor authentication, proposals, messages), so taking it last would deadlock with them.
 *
 * `FOR NO KEY UPDATE`, never `lockForUpdate()`: both keep every other change to the row waiting, but
 * `FOR UPDATE` also refuses the share lock PostgreSQL takes on it to insert a row that names the
 * account. Somebody saving their profile holds `user_profiles` and then inserts such a row: they
 * would wait for the erasure while the erasure waits for their profile. SQLite has no row locks.
 */
final class AccountRowLock
{
    /** Call it inside a transaction. Deactivated accounts too: that is how they are usually erased */
    public static function hold(string $userId): void
    {
        UserModel::query()->withBots()->withTrashed()->whereKey($userId)->lock('for no key update')->first(['id']);
    }
}
