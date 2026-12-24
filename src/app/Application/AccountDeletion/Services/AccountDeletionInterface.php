<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\Services;

use App\Application\AccountDeletion\DTOs\AccountDeletionDTO;
use App\Application\AccountDeletion\DTOs\AccountDeletionPreviewDTO;
use App\Application\AccountDeletion\DTOs\RequestedAccountDeletionDTO;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\AccountDeletion\Exceptions\AccountDeletionRefusedException;

/**
 * Accounts on their way out (core#1057), whoever starts it: the person (`OwnRequest`) or the site for
 * lack of use (`Inactivity`, core#1060). The account is deactivated at once and anonymized when the
 * grace period ends (DueAccountDeletionsInterface); until then the link in its mail brings it back.
 *
 * Whoever calls it has already checked who asks (password, second factor): this only knows accounts.
 */
interface AccountDeletionInterface
{
    /**
     * What asking for it now would mean, or why it cannot be asked for. Changes nothing, but costs as
     * much as an erasure and takes its locks (PersonalDataReaderInterface::previewErasure()): one
     * account at a time, when somebody asks for it, never while a page loads. When the site is what
     * stops it (a personal data source fails, the grace period cannot be read), the administration is
     * told, once a day per cause.
     *
     * @throws AccountDeletionRefusedException
     */
    public function preview(string $userId): AccountDeletionPreviewDTO;

    /**
     * Deactivates the account, closes every session of it («remember me» included), fixes the day its
     * data goes and mails its owner the link to cancel, after the commit. A later change of the grace
     * period does not move that day. Once committed it always answers, whatever fails afterwards.
     * For an account leaving by `OwnRequest`, the administration is told of what stops it and of the
     * installed modules not running that would keep its data; for `Inactivity` whoever runs the batch
     * (InactiveAccountsInterface) tells of all of them together. That reason is refused (`not_inactive`),
     * with the account locked, unless it is really unused and was warned with the whole notice.
     *
     * @throws AccountDeletionRefusedException
     */
    public function request(string $userId, AccountDeletionReason $reason): RequestedAccountDeletionDTO;

    /** One that can still be cancelled; null for any other (cancelled, restored, past its day, unknown) */
    public function cancellable(string $deletionId): ?AccountDeletionDTO;

    /**
     * Brings the account back. Not everything returns with it: its sessions, its browsers subscribed to
     * push notices, roles that reached their maximum of people meanwhile and whatever a module gave up
     * when it was deactivated (a place in an activity to come, for example) do not.
     * False, changing nothing, when it can no longer be cancelled. Signs nobody in.
     */
    public function cancel(string $deletionId): bool;

    /**
     * Which of these accounts wait to be anonymized, by account id.
     *
     * @param  list<string>  $userIds
     * @return array<string, AccountDeletionDTO>
     */
    public function pendingAmong(array $userIds): array;
}
