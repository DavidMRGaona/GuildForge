<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountDeletionDTO;
use App\Application\AccountDeletion\DTOs\AccountDeletionPreviewDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\TwoFactor\Services\TwoFactorSessionSealInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use App\Domain\AccountDeletion\Exceptions\AccountDeletionRefusedException;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Infrastructure\Authorization\Services\RoleHolderLimitGuard;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountErasureSubject;
use App\Notifications\AccountDeletion\AccountDeletionRequestedNotification;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Deactivates an account as the panel does (soft delete), so whatever follows a deactivation follows
 * this one, and keeps the day its data goes in `account_deletions`. That row is what tells an account
 * on its way out from one the administration deactivated: restoring or anonymizing the account removes
 * it, and without it no link brings anybody back.
 *
 * Locks, always in this order: the administrator role, the account, its row here.
 */
final readonly class AccountDeletionService implements AccountDeletionInterface
{
    public function __construct(
        private RetentionPolicyInterface $retention,
        private PersonalDataReaderInterface $personalData,
        private TwoFactorSessionSealInterface $seal,
        private RoleHolderLimitGuard $roleLimits,
        private LastAdministratorRule $lastAdministrator,
        private AccountDeletionNotices $notices,
        private SiteBrandingServiceInterface $branding,
        private TimezoneServiceInterface $timezone,
        private ImpersonationContextInterface $impersonation,
    ) {}

    public function preview(string $userId): AccountDeletionPreviewDTO
    {
        if ($this->impersonation->isActive()) {
            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::Impersonating);
        }

        $user = Str::isUuid($userId) ? UserModel::query()->whereNull('anonymized_at')->find($userId) : null;

        if (! $user instanceof UserModel) {
            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::UnknownAccount);
        }

        if ($this->lastAdministrator->isLast($user)) {
            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::LastAdministrator);
        }

        try {
            $dueAt = $this->retention->deletionGrace()->after(Carbon::now()->startOfSecond()->toImmutable());
        } catch (RetentionPolicyUnavailableException) {
            $this->notices->blocked([]);

            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::GracePeriodUnavailable);
        }

        $erasure = $this->personalData->previewErasure(AccountErasureSubject::of($user));

        // Nobody can leave until it is fixed: the administration must know, or the right is lost in silence
        if (! $erasure->isRead()) {
            $this->notices->blocked($erasure->failedSources);

            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::PersonalDataUnavailable);
        }

        return new AccountDeletionPreviewDTO($dueAt, $erasure->retainedByLaw(), $erasure->inactiveModules);
    }

    public function request(string $userId, AccountDeletionReason $reason): AccountDeletionDTO
    {
        $preview = $this->preview($userId);

        return DB::transaction(function () use ($userId, $reason, $preview): AccountDeletionDTO {
            $candidate = UserModel::query()->find($userId);

            if ($candidate instanceof UserModel && $this->lastAdministrator->isLast($candidate, lock: true)) {
                throw AccountDeletionRefusedException::because(AccountDeletionRefusal::LastAdministrator);
            }

            // Checked again under the lock: two clicks, or the panel, may have got here first
            $user = UserModel::query()->whereNull('anonymized_at')->lockForUpdate()->find($userId);

            if (! $user instanceof UserModel) {
                throw AccountDeletionRefusedException::because(AccountDeletionRefusal::UnknownAccount);
            }

            $row = AccountDeletionModel::query()->create([
                'user_id' => (string) $user->id,
                'reason' => $reason,
                'requested_at' => Carbon::now(),
                'due_at' => $preview->dueAt,
            ]);

            // Deactivated accounts cannot be used, but a session kept open would work again once
            // cancelled: the seal and the remember token change with it
            $this->seal->renew((string) $user->id);
            $user->delete();

            $deletion = $this->describe($row);
            DB::afterCommit(function () use ($user, $deletion, $preview): void {
                $this->announce($user, $deletion, $preview->inactiveModules);
            });

            return $deletion;
        });
    }

    public function cancellable(string $deletionId): ?AccountDeletionDTO
    {
        if (! Str::isUuid($deletionId)) {
            return null;
        }

        $row = AccountDeletionModel::query()->find($deletionId);

        if (! $row instanceof AccountDeletionModel || ! $row->due_at->isFuture()) {
            return null;
        }

        $waits = UserModel::query()->onlyTrashed()->whereNull('anonymized_at')->whereKey($row->user_id)->exists();

        return $waits ? $this->describe($row) : null;
    }

    public function cancel(string $deletionId): bool
    {
        if ($this->impersonation->isActive()) {
            return false;
        }

        $deletion = $this->cancellable($deletionId);

        if (! $deletion instanceof AccountDeletionDTO) {
            return false;
        }

        return DB::transaction(function () use ($deletion): bool {
            $user = UserModel::query()->withTrashed()->lockForUpdate()->find($deletion->userId);

            // Read again under the account's lock: cancelled, restored or anonymized meanwhile
            if (! $user instanceof UserModel || ! $this->cancellable($deletion->id) instanceof AccountDeletionDTO) {
                return false;
            }

            // Restoring removes the row (ForgetDeletionOfRestoredAccount)
            $user->restore();
            // Like an account the panel restores: a role with a maximum of people may have been given meanwhile
            $this->roleLimits->dropRolesOverLimit($user);

            DB::afterCommit(static function () use ($deletion): void {
                Log::info('Account deletion cancelled', ['user_id' => $deletion->userId, 'reason' => $deletion->reason->value]);
            });

            return true;
        });
    }

    public function pendingAmong(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $pending = [];
        foreach (AccountDeletionModel::query()->whereIn('user_id', $userIds)->get() as $row) {
            $pending[$row->user_id] = $this->describe($row);
        }

        return $pending;
    }

    /**
     * The account is already deactivated: whatever fails here is logged and undoes nothing.
     *
     * @param  list<string>  $inactiveModules
     */
    private function announce(UserModel $user, AccountDeletionDTO $deletion, array $inactiveModules): void
    {
        Log::info('Account deletion requested', ['user_id' => $deletion->userId, 'reason' => $deletion->reason->value]);

        try {
            $user->notify(new AccountDeletionRequestedNotification(
                $this->branding->siteName(),
                $deletion->id,
                $deletion->reason,
                (string) $this->timezone->iso($deletion->dueAt),
            ));
        } catch (Throwable $exception) {
            Log::error('The mail of an account deletion could not be sent; the administration can still restore the account.', [
                'user_id' => $deletion->userId,
                'exception' => $exception::class,
            ]);
        }

        if ($inactiveModules !== []) {
            $this->notices->modulesWouldKeepTheirData(
                AccountDeletionModel::query()->count(),
                $inactiveModules,
                $this->firstDue() ?? $deletion->dueAt,
            );
        }
    }

    private function firstDue(): ?DateTimeImmutable
    {
        return AccountDeletionModel::query()->orderBy('due_at')->first()?->due_at->toImmutable();
    }

    private function describe(AccountDeletionModel $row): AccountDeletionDTO
    {
        return new AccountDeletionDTO(
            $row->id,
            $row->user_id,
            $row->reason,
            $row->requested_at->toImmutable(),
            $row->due_at->toImmutable(),
        );
    }
}
