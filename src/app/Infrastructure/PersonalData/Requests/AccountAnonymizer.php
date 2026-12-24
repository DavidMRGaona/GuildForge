<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Requests;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\DTOs\AnonymizeUserDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\DTOs\AnonymizationResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasurePreviewDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Application\Services\UserServiceInterface;
use App\Application\TwoFactor\Services\TwoFactorSessionSealInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Domain\PersonalData\Exceptions\PersonalDataRequestRefusedException;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\Requests\PersonalDataRequestRefusal;
use App\Infrastructure\AccountDeletion\LastAdministratorRule;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataRequestModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountErasureSubject;
use App\Infrastructure\PersonalData\AccountRowLock;
use App\Infrastructure\PersonalData\PersonalDataReader;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The administration anonymizing an account (core#1059), from the user pages or from «Datos personales»:
 * the account and the entry of the log go in one transaction, so neither is ever kept without the other.
 * An account still in use is deactivated first, as every other way of leaving does, closing its sessions.
 *
 * Locks as AccountDeletionService takes them: the administrator role, then the account.
 */
final readonly class AccountAnonymizer
{
    public function __construct(
        private UserServiceInterface $users,
        private LastAdministratorRule $lastAdministrator,
        private TwoFactorSessionSealInterface $seal,
        private InactiveModulesInterface $modules,
        private PersonalDataRequestLog $log,
    ) {}

    /**
     * @param  string|null  $transferArticlesTo  the account that gets the person's articles
     * @param  Closure(UserModel): void|null  $check  on the account once held; it throws to stop everything
     * @param  Closure(PersonalDataErasurePreviewDTO): void|null  $accept  on what is kept; it throws to undo everything
     *
     * @throws PersonalDataRequestRefusedException
     * @throws PersonalDataErasureFailedException
     */
    public function anonymize(string $actorId, string $userId, ?string $transferArticlesTo = null, ?Closure $check = null, ?Closure $accept = null): AnonymizationResultDTO
    {
        /** @var AnonymizationResultDTO|null $result */
        $result = null;
        /** @var PersonalDataRequestModel|null $entry */
        $entry = null;

        try {
            DB::transaction(function () use ($actorId, $userId, $transferArticlesTo, $check, $accept, &$result, &$entry): void {
                $user = $this->held($actorId, $userId);

                if ($check instanceof Closure) {
                    $check($user);
                }

                if ($transferArticlesTo !== null) {
                    $this->assertMayReceive($transferArticlesTo, $userId);
                }

                $subject = AccountErasureSubject::of($user);
                $uninstalled = $this->uninstalledModules();

                if (! $user->trashed()) {
                    $this->seal->renew((string) $user->id);
                    $user->delete();
                }

                $result = $this->users->countUserContent((string) $user->id)['articles'] === 0
                    ? $this->users->anonymize((string) $user->id)
                    : $this->users->anonymizeWithContentTransfer(new AnonymizeUserDTO(
                        (string) $user->id,
                        $transferArticlesTo === null ? 'anonymize' : 'transfer',
                        $transferArticlesTo,
                    ));
                $kept = self::keptOf($result->erasures);
                $modules = ModulesLeftOutDTO::tellingApart($result->inactiveModules, $result->undeclaredModules, $uninstalled);

                if ($accept instanceof Closure) {
                    $accept(new PersonalDataErasurePreviewDTO($kept, $modules));
                }

                $entry = $this->log->erased($actorId, $subject, $kept, $modules);
            });
        } catch (Throwable $exception) {
            // Something that runs after the commit failed: the account is anonymized all the same, and
            // saying it was not would have somebody try again what can no longer be done
            if (! $result instanceof AnonymizationResultDTO || ! $entry instanceof PersonalDataRequestModel || ! PersonalDataRequestModel::query()->whereKey($entry->id)->exists()) {
                throw $exception;
            }

            Log::error('An account was anonymized, but something that follows it failed.', [
                'user_id' => $userId,
                'exception' => $exception::class,
            ]);
            $result = $result->withFollowUpFailed();
        }

        // Always there after the commit
        return $result ?? throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::UnknownAccount);
    }

    /**
     * @param  list<PersonalDataSourceErasureDTO>  $erasures
     * @return list<PersonalDataSourceErasureDTO>
     */
    public static function keptOf(array $erasures): array
    {
        return array_values(array_filter(
            $erasures,
            static fn (PersonalDataSourceErasureDTO $source): bool => $source->erasure->outcome === PersonalDataErasureOutcome::RetainedByLaw,
        ));
    }

    private function held(string $actorId, string $userId): UserModel
    {
        if (strtolower($actorId) === strtolower($userId)) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::OwnAccount);
        }

        $candidate = UserModel::query()->withTrashed()->find($userId);

        if ($candidate instanceof UserModel && $this->lastAdministrator->isLast($candidate, lock: true)) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::LastAdministrator);
        }

        AccountRowLock::hold($userId);
        $user = UserModel::query()->withTrashed()->whereNull('anonymized_at')->find($userId);

        return $user instanceof UserModel ? $user : throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::UnknownAccount);
    }

    /** An account in use, and not the one that goes */
    private function assertMayReceive(string $receiverId, string $userId): void
    {
        if (strtolower($receiverId) === strtolower($userId) || ! UserModel::query()->whereNull('anonymized_at')->whereKey($receiverId)->exists()) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::TransferRefused);
        }
    }

    /**
     * Before the erasure, which cannot be repeated.
     *
     * @return list<string>
     */
    private function uninstalledModules(): array
    {
        try {
            return $this->modules->read()->uninstalled;
        } catch (Throwable) {
            throw PersonalDataErasureFailedException::forSources([PersonalDataReader::MODULES]);
        }
    }
}
