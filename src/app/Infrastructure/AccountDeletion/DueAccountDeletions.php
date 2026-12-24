<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountDeletionSweepDTO;
use App\Application\AccountDeletion\Services\DueAccountDeletionsInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Each account is checked again once its row is locked (the lock order of AccountDeletionService) and
 * anonymized by AccountEraser. Its row here goes with it: `core.account` removes it, so a failure keeps it
 * for the next run.
 */
final readonly class DueAccountDeletions implements DueAccountDeletionsInterface
{
    public function __construct(
        private AccountEraser $eraser,
        private ModulesThatWouldStay $modules,
        private AccountDeletionNotices $notices,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function complete(): AccountDeletionSweepDTO
    {
        $reasons = [];
        $deletions = [];

        $due = AccountDeletionModel::query()
            ->where('due_at', '<=', $this->timezone->toStorage(Carbon::now()))
            ->orderBy('due_at')
            ->orderBy('id')
            ->get();

        foreach ($due as $deletion) {
            $reasons[$deletion->user_id] = $deletion->reason->value;
            $deletions[$deletion->user_id] = $deletion->id;
        }

        $done = $this->eraser->erase($reasons, fn (?UserModel $user, string $userId): bool => $this->isStillDue($user, $deletions[$userId]));

        if ($done->failed > 0) {
            $this->notices->failed($done->failed, $done->failedSources);
        }

        if ($done->withModulesLeftOut > 0 && ! $this->notices->modulesWereLeftOut($done->withModulesLeftOut, $done->modulesLeftOut)) {
            $this->eraser->logModulesNobodyWasToldOf($done);
        }

        return new AccountDeletionSweepDTO($done->completed, $done->failed, $done->failedSources, $done->modulesLeftOut);
    }

    public function remindOfModulesLeftOut(): int
    {
        try {
            $modules = $this->modules->now();
        } catch (Throwable $exception) {
            // The erasure itself fails while they cannot be read, and says so
            Log::warning('The installed modules could not be read; nobody was reminded of account deletions.', ['exception' => $exception::class]);

            return 0;
        }

        if ($modules->isEmpty()) {
            return 0;
        }

        $now = Carbon::now();
        $soon = AccountDeletionModel::query()
            ->whereNull('modules_reminded_at')
            ->where('due_at', '>', $this->timezone->toStorage($now))
            ->where('due_at', '<=', $this->timezone->toStorage($now->copy()->addDays(AccountDeletionRules::MODULES_REMINDER_DAYS)))
            ->orderBy('due_at')
            ->get();

        $first = $soon->first();

        if (! $first instanceof AccountDeletionModel) {
            return 0;
        }

        // Marked only once sent: one that failed is tried again on the next run
        if (! $this->notices->modulesWouldBeLeftOut($soon->count(), $modules, $first->due_at)) {
            return 0;
        }

        AccountDeletionModel::query()->whereKey($soon->modelKeys())->update(['modules_reminded_at' => $this->timezone->toStorage($now)]);

        return $soon->count();
    }

    /** Under the account's lock */
    private function isStillDue(?UserModel $user, string $deletionId): bool
    {
        $deletion = AccountDeletionModel::query()->lockForUpdate()->find($deletionId);

        if (! $deletion instanceof AccountDeletionModel) {
            return false;
        }

        // Back in use, or anonymized, around everything that removes the row: only the row is stale
        if (! $user instanceof UserModel || ! $user->trashed() || $user->anonymized_at !== null) {
            $deletion->delete();

            return false;
        }

        return true;
    }
}
