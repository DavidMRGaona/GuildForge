<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountDeactivationDTO;
use App\Application\AccountDeletion\Services\AccountDeactivationInterface;
use App\Application\Mail\Services\MailTestServiceInterface;
use App\Domain\Moderation\ValueObjects\DecisionReason;
use App\Infrastructure\Moderation\DecisionNotices;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeactivationReasonModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use App\Notifications\Moderation\AccountDeactivatedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The account's row is held and read again: one its owner deleted, or somebody else deactivated, while the
 * dialog was open is left as it is, with its own mail and its own day.
 */
final readonly class AccountDeactivation implements AccountDeactivationInterface
{
    public function __construct(
        private DecisionNotices $notices,
        private MailTestServiceInterface $mail,
    ) {}

    public function deactivate(string $actorId, string $userId, ?string $reason): AccountDeactivationDTO
    {
        $why = $reason === null ? null : DecisionReason::fromInput($reason);
        $told = true;

        $deactivated = Str::isUuid($userId) && DB::transaction(function () use ($actorId, $userId, $why, &$told): bool {
            AccountRowLock::hold($userId);
            $user = UserModel::query()->find($userId);

            if (! $user instanceof UserModel) {
                return false;
            }

            /** @var AccountDeactivationReasonModel|null $written */
            $written = null;

            // Before deactivating it: whatever follows a deactivation runs after the commit too, in this order
            DB::afterCommit(function () use ($actorId, $user, &$written, &$told): void {
                Log::info('Account deactivated from the panel', ['actor_id' => $actorId, 'user_id' => (string) $user->id, 'told' => $written instanceof AccountDeactivationReasonModel]);

                if ($written instanceof AccountDeactivationReasonModel) {
                    $told = $this->notices->tell((string) $user->id, new AccountDeactivatedNotification($written->id))
                        // Queued, but what the mail settings stop is dropped later without an error
                        && $this->mail->whyMailWouldNotLeave() === null;
                }
            });

            $user->delete();

            // After deactivating it, which forgets the reason of an earlier time. An anonymized account has nobody to tell
            if ($why instanceof DecisionReason && $user->anonymized_at === null) {
                $written = AccountDeactivationReasonModel::query()->create(['user_id' => (string) $user->id, 'reason' => $why->text]);
            }

            return true;
        });

        return new AccountDeactivationDTO($deactivated, $deactivated && ! $told);
    }
}
