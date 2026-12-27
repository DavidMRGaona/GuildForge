<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Application\Authorization\Services\AssociationMembersAmongInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\MembersRegisterMemoryInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\AccountDeletion\ValueObjects\InactivityNotice;
use App\Domain\AccountDeletion\ValueObjects\InactivityPeriods;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Enums\UserRole;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\AccountInactivityNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Which accounts may leave for lack of use (core#1060). Everything is read when asked, and what cannot be
 * read throws: whoever asks leaves that account alone. AccountDeletionService asks mayLeave() with the
 * account locked, so no caller deactivates one that is in use or was not warned.
 */
final readonly class InactiveAccountRule
{
    public function __construct(
        private RetentionPolicyInterface $retention,
        private SettingsServiceInterface $settings,
        private AssociationMembershipServiceInterface $membership,
        private AssociationMembersAmongInterface $members,
        private AssociationMemberHistoryInterface $register,
        private MembersRegisterMemoryInterface $registerMemory,
        private AccountUse $use,
        private TimezoneServiceInterface $timezone,
        private OutgoingMail $mail,
    ) {}

    /**
     * Null when nobody leaves for lack of use: the administration switched the period off, or closed the
     * sign-in, and then nobody could use their account to keep it. Without a day to count from it throws, also
     * for the accounts that do not need it: nobody is touched on a base that cannot be trusted.
     *
     * @throws RetentionPolicyUnavailableException
     * @throws RuntimeException
     */
    public function periods(): ?InactivityPeriods
    {
        $inactivity = $this->retention->accountInactivity();

        if (! $inactivity instanceof RetentionPeriod || ! $this->settings->isLoginEnabled()) {
            return null;
        }

        $this->use->countedSince();

        return new InactivityPeriods($inactivity, $this->retention->inactivityNotice());
    }

    /**
     * Accounts nobody uses never touched: deactivated (on their way out too), anonymized, of members of the
     * association, by their role or by the members register (a module may keep it without giving the role),
     * and with any role but the base one, as stored: a role paused for want of two-factor
     * authentication counts. Bots never get here (WithoutBots).
     */
    public function isKept(UserModel $user): bool
    {
        return $this->standingOf($user) !== InactiveAccountStanding::MayLeave;
    }

    public function standingOf(UserModel $user): InactiveAccountStanding
    {
        if ($user->trashed() || $user->anonymized_at !== null || $user->isBot()) {
            return InactiveAccountStanding::Kept;
        }

        if ($user->roles()->where('roles.name', '!=', UserRole::Member->value)->exists()) {
            return InactiveAccountStanding::Kept;
        }

        // Without a usable role in the settings nobody can be told not to be a member
        if ($this->membership->roleName() === null) {
            return InactiveAccountStanding::MembershipUnknown;
        }

        if ($this->members->among([(string) $user->id]) !== []) {
            return InactiveAccountStanding::Kept;
        }

        // The module that kept the register is not running: without it only the role would answer, and a member
        // without the role would pass for somebody who is not (core#1260)
        if ($this->registerMemory->isMissing()) {
            return InactiveAccountStanding::MembershipUnknown;
        }

        $today = MembershipDay::of($this->timezone->today());

        return match ($this->register->membersOn($today, [(string) $user->id])->statusOf((string) $user->id)) {
            AssociationMembershipStatus::NotMember => InactiveAccountStanding::MayLeave,
            AssociationMembershipStatus::Member => InactiveAccountStanding::Kept,
            // Not a no: a members register that only counts, for instance, says it of everybody
            AssociationMembershipStatus::Unknown => InactiveAccountStanding::MembershipUnknown,
        };
    }

    public function mayLeave(UserModel $user): bool
    {
        $periods = $this->periods();

        if (! $periods instanceof InactivityPeriods || $this->isKept($user)) {
            return false;
        }

        $notice = AccountInactivityNoticeModel::query()->find($user->id);
        $told = $notice?->told();

        return $notice instanceof AccountInactivityNoticeModel
            && $told instanceof InactivityNotice
            && $periods->mayLeave($this->use->lastUse($user), $told, Carbon::now()->toImmutable())
            && $this->arrived($user, $notice);
    }

    /**
     * Whether a warning is known to have arrived: its mail is in the log and did not bounce, or some days passed
     * like that. Not finding a bounce is not enough (core#1270): one may have come before there was a row to
     * write it in. A mail to that address that bounced since, that one or any later, undoes it all the same.
     *
     * The mail log forgets after a while, perhaps before the day comes: each run asks about every warning
     * (InactiveAccounts) and keeps the answer.
     */
    public function arrived(UserModel $user, AccountInactivityNoticeModel $notice): bool
    {
        // Without the first, nobody can say from when a bounce counts
        return $notice->created_at !== null
            && $notice->sent_at !== null
            && $notice->undelivered_at === null
            && ($notice->arrived_at !== null || $this->mail->anyArrived(array_filter([$notice->mail_id])))
            && ! $this->mail->didNotArrive($user->email, $notice->created_at);
    }

    /**
     * The accounts to warn now, to be checked again one by one: isKept() knows more than a query.
     *
     * @return Builder<UserModel>
     */
    public function toWarn(InactivityPeriods $periods): Builder
    {
        $stoppedBy = $periods->warnsWhoeverStoppedBy(Carbon::now()->toImmutable());
        $cutoff = $this->timezone->toStorage($stoppedBy);
        $neverUsedCounts = $this->use->countedSince() <= $stoppedBy;

        return UserModel::query()
            ->whereNull('anonymized_at')
            ->whereNotIn('id', AccountInactivityNoticeModel::query()->select('user_id'))
            ->whereDoesntHave('roles', static fn (Builder $roles): Builder => $roles->where('name', '!=', UserRole::Member->value))
            ->where(static function (Builder $accounts) use ($cutoff, $neverUsedCounts): void {
                $accounts->where('last_active_at', '<=', $cutoff);

                if ($neverUsedCounts) {
                    $accounts->orWhere(static fn (Builder $never): Builder => $never
                        ->whereNull('last_active_at')
                        ->where(static fn (Builder $created): Builder => $created->whereNull('created_at')->orWhere('created_at', '<=', $cutoff)));
                }
            });
    }
}
