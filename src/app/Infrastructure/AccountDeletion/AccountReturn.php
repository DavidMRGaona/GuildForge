<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Infrastructure\Authorization\Services\RoleHolderLimitGuard;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What every way back of a deactivated account has in common (core#1271): the panel (AccountRestoration) and
 * the link of the mail (AccountDeletionService).
 */
final readonly class AccountReturn
{
    public function __construct(private RoleHolderLimitGuard $roleLimits) {}

    /**
     * Inside the caller's transaction, with the account locked and read after that. Its request to be deleted,
     * warnings and notices go with it (ForgetStaleAccountDeletion).
     *
     * @return list<string> visible names of the roles it comes back without, given to others meanwhile
     */
    public function of(UserModel $user): array
    {
        // In a transaction of its own: what waits for the commit runs in the order those end, and modules hear
        // of the account (UserRestored) before the roles it lost (UserRolesChanged)
        DB::transaction(static function () use ($user): void {
            if (! $user->restore()) {
                throw new RuntimeException('The account could not be restored.');
            }
        });

        return $this->roleLimits->dropRolesOverLimit($user);
    }
}
