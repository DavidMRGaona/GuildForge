<?php

declare(strict_types=1);

namespace App\Infrastructure\Services;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Authorization\Services\RoleAuditLoggerInterface;
use App\Application\Calendar\Services\CalendarFeedTokenServiceInterface;
use App\Application\DTOs\AnonymizeUserDTO;
use App\Application\PersonalData\DTOs\AnonymizationResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasuresResultDTO;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Proposals\Services\ProposalServiceInterface;
use App\Application\Services\UserModelQueryServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Events\UserAnonymized;
use App\Domain\Exceptions\UserNotFoundException;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Accounts as the panel manages them. Anonymizing erases the person from every personal data source
 * (core#1055), the core's and the modules', in the same transaction and the account row last. If any
 * of them fails, nothing is anonymized and PersonalDataErasureFailedException names the failing
 * sources.
 */
final readonly class UserService implements UserServiceInterface
{
    public function __construct(
        private UserModelQueryServiceInterface $userModelQuery,
        private AuthorizationServiceInterface $authService,
        private RoleAuditLoggerInterface $audit,
        private CalendarFeedTokenServiceInterface $calendarFeedTokens,
        private ProposalServiceInterface $proposals,
        private PersonalDataReaderInterface $personalData,
    ) {}

    public function canAccessPanel(string $userId): bool
    {
        $userModel = $this->userModelQuery->findModelById(UserId::fromString($userId));

        if (! $userModel instanceof UserModel) {
            return false;
        }

        return $this->authService->can($userModel, 'admin.access');
    }

    public function anonymize(string $userId): AnonymizationResultDTO
    {
        $userModel = $this->userModelQuery->findModelByIdWithTrashed(UserId::fromString($userId));

        if (! $userModel instanceof UserModel) {
            throw UserNotFoundException::withId($userId);
        }

        $subject = $this->subjectOf($userModel, $userId);
        $addressUnreadable = $this->hasVerifiedAddress($userModel) && $subject->email() === null;

        $erasure = DB::transaction(function () use ($userModel, $userId, $subject): PersonalDataErasuresResultDTO {
            AccountRowLock::hold($userId);

            return $this->forgetAccount($userModel, $userId, $subject);
        });

        $this->authService->invalidateCacheFor($userModel);
        $this->announceAnonymized((string) $userModel->id);

        return new AnonymizationResultDTO($erasure->inactiveModules, $addressUnreadable, $erasure->undeclaredModules, $erasure->retainedIndefinitely());
    }

    public function isAdmin(string $userId): bool
    {
        $userModel = $this->userModelQuery->findModelById(UserId::fromString($userId));

        if (! $userModel instanceof UserModel) {
            return false;
        }

        return $this->authService->hasRole($userModel, 'admin');
    }

    public function countUserContent(string $userId): array
    {
        return [
            'articles' => ArticleModel::where('author_id', $userId)->count(),
        ];
    }

    public function anonymizeWithContentTransfer(AnonymizeUserDTO $dto): AnonymizationResultDTO
    {
        $userModel = $this->userModelQuery->findModelByIdWithTrashed(UserId::fromString($dto->userId));

        if (! $userModel instanceof UserModel) {
            throw UserNotFoundException::withId($dto->userId);
        }

        $subject = $this->subjectOf($userModel, $dto->userId);
        $addressUnreadable = $this->hasVerifiedAddress($userModel) && $subject->email() === null;

        $erasure = DB::transaction(function () use ($dto, $userModel, $subject): PersonalDataErasuresResultDTO {
            AccountRowLock::hold($dto->userId);

            // Before any transfer, which would hand them to somebody else: unpublished proposals
            // go, what was published stays (core#570)
            $this->proposals->deleteUnpublishedOf($dto->userId);

            if ($dto->contentAction === 'transfer' && $dto->transferToUserId !== null) {
                $this->transferUserContent($dto->userId, $dto->transferToUserId);
            }

            return $this->forgetAccount($userModel, $dto->userId, $subject);
        });

        $this->authService->invalidateCacheFor($userModel);
        $this->announceAnonymized((string) $userModel->id);

        return new AnonymizationResultDTO($erasure->inactiveModules, $addressUnreadable, $erasure->undeclaredModules, $erasure->retainedIndefinitely());
    }

    /**
     * In the caller's transaction, roles first: a failed history write stops the anonymization
     * before any source runs. The account row is the last source erased; its picture is deleted
     * once everything commits.
     */
    private function forgetAccount(UserModel $userModel, string $userId, PersonalDataSubject $subject): PersonalDataErasuresResultDTO
    {
        $this->removeEveryRole($userModel);
        // The personal calendar address would still tell what the person attends
        $this->calendarFeedTokens->revoke($userId);

        // Everything else the core and the modules keep of the person, the account row last
        $result = $this->personalData->eraseFor($subject);

        if (! $result->isRead()) {
            throw PersonalDataErasureFailedException::forSources($result->failedSources);
        }

        return $result;
    }

    /**
     * The account, with its address only once a link sent to it was followed: an address nobody
     * confirmed may be somebody else's, whose data must not go with this account (core#1055).
     */
    private function subjectOf(UserModel $userModel, string $userId): PersonalDataSubject
    {
        try {
            return PersonalDataSubject::forAccount($userId, $this->hasVerifiedAddress($userModel) ? $userModel->email : null);
        } catch (InvalidArgumentException) {
            // A stored address that cannot be read never stops an anonymization: the id alone
            Log::warning('The address of an account being anonymized cannot be read; it is erased by its id alone.', ['user_id' => $userId]);

            return PersonalDataSubject::forAccount($userId);
        }
    }

    private function hasVerifiedAddress(UserModel $userModel): bool
    {
        return $userModel->email_verified_at !== null && $userModel->anonymized_at === null;
    }

    /**
     * After the commit, and after the cache invalidation registered before it: modules that
     * mirror accounts elsewhere anonymize their copy at once.
     */
    private function announceAnonymized(string $userId): void
    {
        DB::afterCommit(static function () use ($userId): void {
            // Not through Announcement: a module that could not erase its copy must not go unnoticed
            Event::dispatch(new UserAnonymized($userId));
        });
    }

    /**
     * Anonymizing takes every role away, the base role too: one history entry per role, in the
     * caller's transaction.
     */
    private function removeEveryRole(UserModel $userModel): void
    {
        /** @var list<string> $roleNames */
        $roleNames = $userModel->roles()->pluck('roles.name')->all();

        foreach ($roleNames as $roleName) {
            $this->audit->roleRemoved($userModel, $roleName);
        }

        $userModel->roles()->detach();
    }

    private function transferUserContent(string $fromUserId, string $toUserId): void
    {
        ArticleModel::where('author_id', $fromUserId)
            ->update(['author_id' => $toUserId]);
    }
}
