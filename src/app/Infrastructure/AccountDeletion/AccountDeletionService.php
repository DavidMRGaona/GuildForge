<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountDeletionDTO;
use App\Application\AccountDeletion\DTOs\AccountDeletionPreviewDTO;
use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\AccountDeletion\DTOs\RequestedAccountDeletionDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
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
use App\Infrastructure\PersonalData\AccountRowLock;
use App\Infrastructure\PersonalData\PersonalDataReader;
use App\Notifications\AccountDeletion\AccountDeletionRequestedNotification;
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
        private MailTestServiceInterface $mail,
        private AssociationMembershipServiceInterface $membership,
        private InactiveModulesInterface $modules,
        private InactiveAccountRule $inactive,
        private AccountUse $use,
    ) {}

    public function preview(string $userId): AccountDeletionPreviewDTO
    {
        return $this->assess($userId, AccountDeletionReason::OwnRequest);
    }

    /**
     * @throws AccountDeletionRefusedException
     */
    private function assess(string $userId, AccountDeletionReason $reason): AccountDeletionPreviewDTO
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
            $this->tellWhatStops($reason, []);

            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::GracePeriodUnavailable);
        }

        $erasure = $this->personalData->previewErasure(AccountErasureSubject::of($user));

        // This person, and perhaps anybody, cannot leave until it is fixed: the administration must
        // know, or the right is lost in silence
        if (! $erasure->isRead()) {
            $this->tellWhatStops($reason, $erasure->failedSources);

            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::PersonalDataUnavailable, $erasure->failedSources);
        }

        try {
            $uninstalled = $this->modules->read()->uninstalled;
        } catch (Throwable) {
            // As when the reader cannot read them: nobody could be told what to do about each one
            $this->tellWhatStops($reason, [PersonalDataReader::MODULES]);

            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::PersonalDataUnavailable, [PersonalDataReader::MODULES]);
        }

        return new AccountDeletionPreviewDTO(
            $dueAt,
            $erasure->retainedByLaw(),
            ModulesLeftOutDTO::tellingApart($erasure->inactiveModules, $erasure->undeclaredModules, $uninstalled),
            $this->mayBeAssociationMember($user),
        );
    }

    public function request(string $userId, AccountDeletionReason $reason): RequestedAccountDeletionDTO
    {
        $preview = $this->assess($userId, $reason);
        /** @var AccountDeletionDTO|null $deletion */
        $deletion = null;
        /** @var bool|null $mailed null until the commit */
        $mailed = null;

        try {
            DB::transaction(function () use ($userId, $reason, $preview, &$deletion, &$mailed): void {
                $user = $this->lockedForDeletion($userId, $reason);

                // Before the account is deactivated: its listeners run after the commit too, in this
                // order, and one that fails would leave its owner without the link to come back
                DB::afterCommit(function () use ($user, $preview, &$deletion, &$mailed): void {
                    if ($deletion instanceof AccountDeletionDTO) {
                        $mailed = $this->announce($user, $deletion, $preview);
                    }
                });

                // Deactivated accounts cannot be used, but a session kept open would work again once
                // cancelled: the seal and the remember token change with it
                $this->seal->renew((string) $user->id);
                $user->delete();

                // After deactivating it, which removes whatever an earlier request left behind
                $deletion = $this->describe(AccountDeletionModel::query()->create([
                    'user_id' => (string) $user->id,
                    'reason' => $reason,
                    'requested_at' => Carbon::now(),
                    'due_at' => $preview->dueAt,
                ]));
            });
        } catch (Throwable $exception) {
            if (! $deletion instanceof AccountDeletionDTO || $mailed === null) {
                throw $exception;
            }

            // Committed and announced: saying it failed would have somebody already out try again
            Log::error('An account was deactivated to be deleted, but something that follows it failed.', [
                'user_id' => $deletion->userId,
                'exception' => $exception::class,
            ]);
        }

        if (! $deletion instanceof AccountDeletionDTO) {
            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::UnknownAccount);
        }

        return new RequestedAccountDeletionDTO($deletion, $mailed === false, $preview->modulesLeftOut);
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
            AccountRowLock::hold($deletion->userId);
            $user = UserModel::query()->withTrashed()->find($deletion->userId);

            // Read again under the account's lock: cancelled, restored or anonymized meanwhile
            if (! $user instanceof UserModel || ! $this->cancellable($deletion->id) instanceof AccountDeletionDTO) {
                return false;
            }

            // Restoring removes the row (ForgetStaleAccountDeletion)
            $user->restore();
            // Like an account the panel restores: a role with a maximum of people may have been given meanwhile
            $this->roleLimits->dropRolesOverLimit($user);
            // Nobody signs in here, and one that left for lack of use would leave again tomorrow (core#1060)
            $this->use->returned($user);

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
     * Somebody asked for it and could not. Accounts leaving for lack of use come in batches, and the daily
     * run tells of all of them together.
     *
     * @param  list<string>  $sources
     */
    private function tellWhatStops(AccountDeletionReason $reason, array $sources): void
    {
        if ($reason === AccountDeletionReason::OwnRequest) {
            $this->notices->blocked($sources);
        }
    }

    /**
     * Whether to say that deleting the account does not end the membership of the association. True when it
     * cannot be told: said to somebody who is no member it is only too much, and left out it misleads one.
     */
    private function mayBeAssociationMember(UserModel $user): bool
    {
        try {
            // Without a usable role in the settings nobody can be told to be one, nor not to be
            return $this->membership->roleName() === null || $this->membership->isAssociationMember($user);
        } catch (Throwable $exception) {
            Log::warning('Whether an account being deleted is of an association member could not be checked.', [
                'user_id' => (string) $user->id,
                'exception' => $exception::class,
            ]);

            return true;
        }
    }

    /**
     * Checked again under the locks: two clicks, or the panel, may have got here first.
     *
     * @throws AccountDeletionRefusedException
     */
    private function lockedForDeletion(string $userId, AccountDeletionReason $reason): UserModel
    {
        $candidate = UserModel::query()->find($userId);

        if ($candidate instanceof UserModel && $this->lastAdministrator->isLast($candidate, lock: true)) {
            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::LastAdministrator);
        }

        AccountRowLock::hold($userId);
        $user = UserModel::query()->whereNull('anonymized_at')->find($userId);

        if (! $user instanceof UserModel) {
            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::UnknownAccount);
        }

        if ($reason === AccountDeletionReason::Inactivity && ! $this->inactive->mayLeave($user)) {
            throw AccountDeletionRefusedException::because(AccountDeletionRefusal::NotInactive);
        }

        return $user;
    }

    /**
     * The account is already deactivated: whatever fails here is logged and undoes nothing. Whether
     * its owner was mailed.
     */
    private function announce(UserModel $user, AccountDeletionDTO $deletion, AccountDeletionPreviewDTO $preview): bool
    {
        Log::info('Account deletion requested', ['user_id' => $deletion->userId, 'reason' => $deletion->reason->value]);
        $mailed = true;

        try {
            $notification = new AccountDeletionRequestedNotification(
                $this->branding->siteName(),
                $deletion->id,
                $deletion->reason,
                (string) $this->timezone->iso($deletion->dueAt),
                $preview->associationMember,
            );

            // Queued, but what the mail settings stop is dropped later without an error
            if (! ($deletion->reason === AccountDeletionReason::Inactivity ? $this->mailAtOnce($user, $notification) : $this->mailLater($user, $notification))) {
                $mailed = false;
                Log::warning('The mail of an account deletion was stopped, by the mail settings or before leaving; the administration can still restore the account.', [
                    'user_id' => $deletion->userId,
                ]);
            }
        } catch (Throwable $exception) {
            $mailed = false;
            Log::error('The mail of an account deletion could not be sent; the administration can still restore the account.', [
                'user_id' => $deletion->userId,
                'exception' => $exception::class,
            ]);
        }

        // Accounts leaving for lack of use come in batches: the daily run tells of them together
        if ($deletion->reason === AccountDeletionReason::OwnRequest && ! $preview->modulesLeftOut->isEmpty()) {
            $this->tellOfModulesLeftOut($deletion, $preview->modulesLeftOut);
        }

        return $mailed;
    }

    /** Whether it will leave, as far as it can be told now */
    private function mailLater(UserModel $user, AccountDeletionRequestedNotification $notification): bool
    {
        $user->notify($notification);

        return $this->mail->whyMailWouldNotLeave() === null;
    }

    /**
     * The daily run deactivates many accounts in a row (core#1060): queued, their mails would not count yet
     * towards the sending limit, and the ones past it would be dropped with nobody knowing. One that does not
     * leave now, with an error or without it, is queued all the same, to be tried again.
     */
    private function mailAtOnce(UserModel $user, AccountDeletionRequestedNotification $notification): bool
    {
        if ($this->mail->whyMailWouldNotLeave() !== null) {
            $user->notify($notification);

            return false;
        }

        $sent = false;

        try {
            $user->notifyNow($notification->telling(static function () use (&$sent): void {
                $sent = true;
            }));
        } finally {
            if (! $sent) {
                $user->notify($notification);
            }
        }

        return $sent;
    }

    private function tellOfModulesLeftOut(AccountDeletionDTO $deletion, ModulesLeftOutDTO $modules): void
    {
        try {
            // Those past their day failed, and the daily run says so: this is about the ones still to come
            $pending = AccountDeletionModel::query()->where('due_at', '>', $this->timezone->toStorage(Carbon::now()));
            $firstDue = (clone $pending)->orderBy('due_at')->first()?->due_at->toImmutable() ?? $deletion->dueAt;

            $this->notices->modulesWouldBeLeftOut($pending->count(), $modules, $firstDue);
        } catch (Throwable $exception) {
            Log::warning('The administration could not be told of modules an account deletion would not cover.', ['exception' => $exception::class]);
        }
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
