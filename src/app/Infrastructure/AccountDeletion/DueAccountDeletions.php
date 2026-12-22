<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountDeletionSweepDTO;
use App\Application\AccountDeletion\Services\DueAccountDeletionsInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Each account in a transaction of its own, checked again once its row is locked (the lock order of
 * AccountDeletionService), and anonymized as the panel does. Its row here goes with it: `core.account`
 * removes it, so a failure keeps it for the next run.
 */
final readonly class DueAccountDeletions implements DueAccountDeletionsInterface
{
    public function __construct(
        private UserServiceInterface $users,
        private InactiveModulesInterface $inactiveModules,
        private AccountDeletionNotices $notices,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function complete(): AccountDeletionSweepDTO
    {
        $completed = 0;
        $failed = 0;
        $left = 0;
        $sources = [];
        $modules = [];

        $due = AccountDeletionModel::query()
            ->where('due_at', '<=', $this->timezone->toStorage(Carbon::now()))
            ->orderBy('due_at')
            ->orderBy('id')
            ->get();

        foreach ($due as $deletion) {
            $context = ['user_id' => $deletion->user_id, 'reason' => $deletion->reason->value];
            /** @var list<string>|null $leftOut null while it was not anonymized */
            $leftOut = null;

            try {
                DB::transaction(function () use ($deletion, &$leftOut): void {
                    $leftOut = $this->anonymize($deletion->id, $deletion->user_id);
                });
            } catch (PersonalDataErasureFailedException $exception) {
                $failed++;
                $sources = [...$sources, ...$exception->failedSources];
                Log::error('Account deletion failed; it is tried again on the next run', [...$context, 'sources' => $exception->failedSources]);

                continue;
            } catch (Throwable $exception) {
                // Something that runs after the commit may fail once the account is anonymized
                if (! $this->isAnonymized($deletion->user_id)) {
                    $failed++;
                    Log::error('Account deletion failed; it is tried again on the next run', [...$context, 'exception' => $exception::class]);

                    continue;
                }

                Log::error('An account was deleted, but something that follows it failed.', [...$context, 'exception' => $exception::class]);
            }

            if ($leftOut === null) {
                continue;
            }

            $completed++;
            $left += $leftOut === [] ? 0 : 1;
            $modules = [...$modules, ...$leftOut];
            Log::info('Account deletion completed', [...$context, 'inactive_modules' => $leftOut]);
        }

        $sources = array_values(array_unique($sources));
        $modules = array_values(array_unique($modules));

        if ($failed > 0) {
            $this->notices->failed($failed, $sources);
        }

        if ($left > 0) {
            $this->notices->modulesKeptTheirData($left, $modules);
        }

        return new AccountDeletionSweepDTO($completed, $failed, $sources, $modules);
    }

    public function remindOfInactiveModules(): int
    {
        try {
            $modules = $this->inactiveModules->names();
        } catch (Throwable $exception) {
            // The erasure itself fails while they cannot be read, and says so
            Log::warning('The installed modules could not be read; nobody was reminded of account deletions.', ['exception' => $exception::class]);

            return 0;
        }

        if ($modules === []) {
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
        if (! $this->notices->modulesWouldKeepTheirData($soon->count(), $modules, $first->due_at)) {
            return 0;
        }

        AccountDeletionModel::query()->whereKey($soon->modelKeys())->update(['modules_reminded_at' => $this->timezone->toStorage($now)]);

        return $soon->count();
    }

    /**
     * Under the account's lock: null when there is nothing to anonymize any more, otherwise the
     * modules that kept their data.
     *
     * @return list<string>|null
     */
    private function anonymize(string $deletionId, string $userId): ?array
    {
        AccountRowLock::hold($userId);
        $user = UserModel::query()->withTrashed()->find($userId);
        $deletion = AccountDeletionModel::query()->lockForUpdate()->find($deletionId);

        if (! $deletion instanceof AccountDeletionModel) {
            return null;
        }

        // Back in use, or anonymized, around everything that removes the row: only the row is stale
        if (! $user instanceof UserModel || ! $user->trashed() || $user->anonymized_at !== null) {
            $deletion->delete();

            return null;
        }

        return $this->users->anonymize($userId)->inactiveModules;
    }

    private function isAnonymized(string $userId): bool
    {
        return UserModel::query()->withTrashed()->whereKey($userId)->whereNotNull('anonymized_at')->exists();
    }
}
