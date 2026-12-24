<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

use App\Application\AccountDeletion\DTOs\AccountErasuresDTO;
use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Anonymizes, as the panel does, the accounts a daily run found due: the ones on their way out (core#1057)
 * and the ones the administration deactivated long ago (core#1265). Each in a transaction of its own, asked
 * again whether it is due once its row is locked. One that fails stays as it was, for the next run, and
 * stops nobody.
 */
final readonly class AccountEraser
{
    public function __construct(
        private UserServiceInterface $users,
        private InactiveModulesInterface $inactiveModules,
    ) {}

    /**
     * @param  array<string, string>  $accounts  account id => why it goes, for the log
     * @param  Closure(?UserModel, string): bool  $isDue  with the account locked, deactivated ones included; null when it is gone
     */
    public function erase(array $accounts, Closure $isDue): AccountErasuresDTO
    {
        $completed = 0;
        $failed = 0;
        $left = 0;
        $sources = [];
        $modules = new ModulesLeftOutDTO;

        foreach ($accounts as $userId => $reason) {
            $userId = (string) $userId;
            $context = ['user_id' => $userId, 'reason' => $reason];
            /** @var ModulesLeftOutDTO|null $leftOut null while it was not anonymized */
            $leftOut = null;

            try {
                DB::transaction(function () use ($userId, $isDue, &$leftOut): void {
                    $leftOut = $this->anonymize($userId, $isDue);
                });
            } catch (PersonalDataErasureFailedException $exception) {
                $failed++;
                $sources = [...$sources, ...$exception->failedSources];
                Log::error('Account deletion failed; it is tried again on the next run', [...$context, 'sources' => $exception->failedSources]);

                continue;
            } catch (Throwable $exception) {
                // Something that runs after the commit may fail once the account is anonymized
                if (! $this->isAnonymized($userId)) {
                    $failed++;
                    Log::error('Account deletion failed; it is tried again on the next run', [...$context, 'exception' => $exception::class]);

                    continue;
                }

                Log::error('An account was deleted, but something that follows it failed.', [...$context, 'exception' => $exception::class]);
            }

            if (! $leftOut instanceof ModulesLeftOutDTO) {
                continue;
            }

            $completed++;
            $left += $leftOut->isEmpty() ? 0 : 1;
            $modules = $modules->with($leftOut);
            Log::info('Account deletion completed', [
                ...$context,
                'inactive_modules' => $leftOut->inactive,
                'undeclared_modules' => $leftOut->undeclared,
                'uninstalled_modules' => $leftOut->uninstalled,
            ]);
        }

        return new AccountErasuresDTO($completed, $failed, array_values(array_unique($sources)), $left, $modules);
    }

    /**
     * For whoever could not tell the administration of modules that kept data: nothing is left to try again
     * tomorrow, so this is where it can still be found.
     */
    public function logModulesNobodyWasToldOf(AccountErasuresDTO $erasures): void
    {
        Log::error('Modules kept data of accounts deleted, and nobody was told.', [
            'accounts' => $erasures->withModulesLeftOut,
            'inactive_modules' => $erasures->modulesLeftOut->inactive,
            'undeclared_modules' => $erasures->modulesLeftOut->undeclared,
            'uninstalled_modules' => $erasures->modulesLeftOut->uninstalled,
        ]);
    }

    /**
     * Under the account's lock: null when it is not due any more, otherwise the modules that did not follow.
     *
     * @param  Closure(?UserModel, string): bool  $isDue
     */
    private function anonymize(string $userId, Closure $isDue): ?ModulesLeftOutDTO
    {
        AccountRowLock::hold($userId);

        if (! $isDue(UserModel::query()->withTrashed()->find($userId), $userId)) {
            return null;
        }

        // Before the erasure, which cannot be repeated: while they cannot be read, it waits for the next run
        $uninstalled = $this->inactiveModules->read()->uninstalled;
        $result = $this->users->anonymize($userId);

        return ModulesLeftOutDTO::tellingApart($result->inactiveModules, $result->undeclaredModules, $uninstalled);
    }

    private function isAnonymized(string $userId): bool
    {
        return UserModel::query()->withTrashed()->whereKey($userId)->whereNotNull('anonymized_at')->exists();
    }
}
