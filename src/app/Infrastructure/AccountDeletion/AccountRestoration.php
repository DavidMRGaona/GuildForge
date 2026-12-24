<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountRestorationDTO;
use App\Application\AccountDeletion\Services\AccountRestorationInterface;
use App\Domain\AccountDeletion\Enums\AccountRestorationOutcome;
use App\Infrastructure\Authorization\Services\RoleHolderLimitGuard;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Takes the account's row before reading it, as whatever anonymizes accounts does (AccountEraser,
 * AccountAnonymizer): either the erasure waits and finds the account in use, or it is over and there is
 * nobody left to restore. A copy read earlier, such as the one a panel page holds, decides nothing.
 */
final readonly class AccountRestoration implements AccountRestorationInterface
{
    public function __construct(private RoleHolderLimitGuard $roleLimits) {}

    public function restore(string $userId): AccountRestorationDTO
    {
        if (! Str::isUuid($userId)) {
            return new AccountRestorationDTO(AccountRestorationOutcome::UnknownAccount);
        }

        return DB::transaction(function () use ($userId): AccountRestorationDTO {
            AccountRowLock::hold($userId);
            $user = $this->account($userId);
            $obstacle = $this->obstacleOf($user);

            if (! $user instanceof UserModel || $obstacle instanceof AccountRestorationOutcome) {
                return new AccountRestorationDTO($obstacle ?? AccountRestorationOutcome::UnknownAccount);
            }

            // Its request to be deleted, warnings and notices go with it (ForgetStaleAccountDeletion)
            if (! $user->restore()) {
                throw new RuntimeException('The account could not be restored.');
            }

            return new AccountRestorationDTO(AccountRestorationOutcome::Restored, $this->roleLimits->dropRolesOverLimit($user));
        });
    }

    public function obstacle(string $userId): ?AccountRestorationOutcome
    {
        return $this->obstacleOf(Str::isUuid($userId) ? $this->account($userId) : null);
    }

    private function account(string $userId): ?UserModel
    {
        return UserModel::query()->withTrashed()->find($userId);
    }

    private function obstacleOf(?UserModel $user): ?AccountRestorationOutcome
    {
        return match (true) {
            ! $user instanceof UserModel => AccountRestorationOutcome::UnknownAccount,
            // First: one anonymized while active is not somebody who came back
            $user->anonymized_at !== null => AccountRestorationOutcome::Anonymized,
            ! $user->trashed() => AccountRestorationOutcome::AlreadyActive,
            default => null,
        };
    }
}
