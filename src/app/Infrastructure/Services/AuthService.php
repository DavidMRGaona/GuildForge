<?php

declare(strict_types=1);

namespace App\Infrastructure\Services;

use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Application\Authorization\Services\MemberRoleServiceInterface;
use App\Application\DTOs\CreateUserDTO;
use App\Application\DTOs\ImageOptimizationSettingsDTO;
use App\Application\DTOs\LoginAttemptDTO;
use App\Application\DTOs\Response\UserResponseDTO;
use App\Application\DTOs\UpdateUserDTO;
use App\Application\Factories\ResponseDTOFactoryInterface;
use App\Application\Registration\Services\RegistrationLegalInterface;
use App\Application\Services\AuthServiceInterface;
use App\Application\Services\ImageOptimizationServiceInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\UserModelQueryServiceInterface;
use App\Application\Services\VerificationLinkLimiterInterface;
use App\Application\TwoFactor\Services\TwoFactorStatusReaderInterface;
use App\Domain\Events\RegistrationFieldsSubmitted;
use App\Domain\Events\UserLoggedIn;
use App\Domain\Events\UserLoggedOut;
use App\Domain\Events\UserPasswordChanged;
use App\Domain\Events\UserProfileUpdated;
use App\Domain\Events\UserRegistered;
use App\Domain\Exceptions\UserNotFoundException;
use App\Domain\Profiles\PublicName;
use App\Domain\Registration\Exceptions\TermsNotAcceptedException;
use App\Domain\Repositories\UserRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Images\AvatarPath;
use App\Infrastructure\Media\Services\ProfilePictureReleaser;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountRowLock;
use App\Infrastructure\Support\Announcement;
use App\Notifications\VerifyPendingEmailNotification;
use App\Notifications\WelcomeNotification;
use Closure;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final readonly class AuthService implements AuthServiceInterface
{
    public function __construct(
        private ResponseDTOFactoryInterface $dtoFactory,
        private ImageOptimizationServiceInterface $imageOptimizer,
        private UserRepositoryInterface $userRepository,
        private UserModelQueryServiceInterface $userModelQuery,
        private MemberRoleServiceInterface $memberRole,
        private SiteBrandingServiceInterface $siteBranding,
        private TwoFactorStatusReaderInterface $twoFactor,
        private UsagePublisherInterface $usage,
        private VerificationLinkLimiterInterface $verificationLinks,
        private ProfilePictureReleaser $pictures,
        private RegistrationLegalInterface $legal,
        private AvatarPath $avatarPaths = new AvatarPath,
    ) {}

    public function register(CreateUserDTO $dto, array $registrationFields = []): UserResponseDTO
    {
        // Here too, so whoever creates an account through this service asks for the same as the form (core#1308)
        if (! $dto->acceptsTerms && $this->legal->termsAsked()) {
            throw TermsNotAcceptedException::make();
        }

        $acceptance = $dto->acceptsTerms ? $this->legal->acceptTerms() : null;
        $user = $this->userRepository->create($dto->withTermsAcceptance($acceptance));

        if ($acceptance?->unknownReason !== null) {
            Log::warning('[AuthService] The version of the terms accepted on registering could not be known', [
                'userId' => $user->id()->value,
                'reason' => $acceptance->unknownReason,
            ]);
        }
        $userModel = $this->userModelQuery->findModelById($user->id());

        if (! $userModel instanceof UserModel) {
            throw new RuntimeException('Failed to retrieve user after creation');
        }

        // Before the events: their listeners must see the account with its base role
        $this->memberRole->assignTo($userModel);

        event(new Registered($userModel));
        // The link Registered sent is the first of the account's allowance (core#1032)
        $this->recordVerificationLink($user->id()->value);
        Announcement::aboutUser(new UserRegistered($user->id()->value, $user->email()), $user->id()->value);
        $this->announceRegistrationFields($user->id()->value, $registrationFields);
        $this->usage->record('core.account.registered');

        // Send welcome email
        $userModel->notify(new WelcomeNotification($this->siteBranding->siteName()));

        return $this->dtoFactory->createUserDTO($userModel);
    }

    public function attemptLogin(string $email, #[\SensitiveParameter] string $password, bool $remember = false): LoginAttemptDTO
    {
        $credentials = [
            'email' => strtolower($email),
            'password' => $password,
        ];
        $guard = Auth::guard('web');

        // validate() only checks: nothing is signed in and no «remember me» cookie is queued
        // before the second factor (core#770)
        if (! $guard->validate($credentials)) {
            return LoginAttemptDTO::failed();
        }

        $user = $guard->getLastAttempted();

        // Bots are hidden from the guard by their global scope; this is the second lock (core#863)
        if (! $user instanceof UserModel || $user->isBot()) {
            return LoginAttemptDTO::failed();
        }

        $guard->getProvider()->rehashPasswordIfRequired($user, $credentials);
        $userId = (string) $user->id;

        if ($this->twoFactor->isEnabled($userId)) {
            return LoginAttemptDTO::twoFactorRequired($userId);
        }

        $guard->login($user, $remember);
        Announcement::aboutUser(new UserLoggedIn($userId, $user->email), $userId);

        return LoginAttemptDTO::signedIn($userId);
    }

    public function logout(): void
    {
        /** @var UserModel|null $user */
        $user = Auth::user();

        if ($user !== null) {
            Announcement::aboutUser(new UserLoggedOut((string) $user->id), (string) $user->id);
        }

        Auth::guard('web')->logout();
    }

    public function getCurrentUser(): ?UserResponseDTO
    {
        /** @var UserModel|null $user */
        $user = Auth::user();

        if ($user === null) {
            return null;
        }

        return $this->dtoFactory->createUserDTO($user);
    }

    public function sendPasswordResetLink(string $email): void
    {
        Password::sendResetLink(['email' => $email]);
    }

    public function resetPassword(string $token, string $email, string $password): bool
    {
        $savedFor = null;

        $status = Password::reset(
            [
                'email' => $email,
                'password' => $password,
                'token' => $token,
            ],
            function (UserModel $user, string $password) use (&$savedFor): void {
                $userId = (string) $user->id;

                if ($this->changingAccount($userId, static fn (UserModel $userModel): bool => $userModel->update(['password' => $password]))) {
                    $savedFor = $userId;
                }
            }
        );

        // The broker says the link was good even when the account was erased or left meanwhile and
        // nothing was saved
        if ($status !== Password::PASSWORD_RESET || $savedFor === null) {
            return false;
        }

        Announcement::aboutUser(new UserPasswordChanged($savedFor), $savedFor);

        return true;
    }

    public function sendEmailVerificationNotification(string $userId): void
    {
        $userModel = $this->getUserModelOrFail($userId);
        $userModel->sendEmailVerificationNotification();
    }

    public function sendPendingEmailVerificationNotification(string $userId): bool
    {
        $userModel = $this->getUserModelOrFail($userId);

        if ($userModel->pending_email === null) {
            return false;
        }

        $userModel->notify(new VerifyPendingEmailNotification($userModel->pending_email));

        return true;
    }

    public function verifyEmail(string $userId, string $hash): bool
    {
        return $this->changingAccount($userId, static function (UserModel $userModel) use ($hash): bool {
            if (! hash_equals(sha1($userModel->getEmailForVerification()), $hash)) {
                return false;
            }

            return $userModel->hasVerifiedEmail() || $userModel->markEmailAsVerified();
        });
    }

    public function updateProfile(string $userId, UpdateUserDTO $dto): UserResponseDTO
    {
        $requestsNewEmail = false;

        $userModel = $this->savingPicture($userId, $dto->avatarPublicId, static function (UserModel $userModel) use ($dto, &$requestsNewEmail): void {
            // The current email cancels a pending change; the pending one keeps it without a new link
            $requestsNewEmail = $dto->email !== $userModel->email && $dto->email !== $userModel->pending_email;
            $pendingEmail = $dto->email === $userModel->email ? null : $dto->email;

            $userModel->update([
                'name' => $dto->name,
                'display_name' => $dto->displayName,
                'pending_email' => $pendingEmail,
                'avatar_public_id' => $dto->avatarPublicId ?? $userModel->avatar_public_id,
            ]);
        });

        if ($requestsNewEmail) {
            $userModel->notify(new VerifyPendingEmailNotification($dto->email));
        }

        Announcement::aboutUser(new UserProfileUpdated((string) $userModel->id), (string) $userModel->id);

        /** @var UserModel $freshUser */
        $freshUser = $userModel->fresh();

        return $this->dtoFactory->createUserDTO($freshUser);
    }

    public function choosePublicName(string $userId, string $publicName): bool
    {
        // The row is held: two tabs sending the screen at once must not both write it
        $chosen = $this->changingAccount(
            $userId,
            // Through the model: UserProfileObserver moves the profile address to follow it
            static fn (UserModel $userModel): bool => PublicName::isMissing($userModel->display_name)
                && $userModel->update(['display_name' => $publicName]),
        );

        if ($chosen) {
            Announcement::aboutUser(new UserProfileUpdated($userId), $userId);
        }

        return $chosen;
    }

    public function updateAvatar(string $userId, string $avatarPublicId): UserResponseDTO
    {
        $userModel = $this->savingPicture($userId, $avatarPublicId, static function (UserModel $userModel) use ($avatarPublicId): void {
            // The model lets go of the replaced picture once it is saved (DeletesCloudinaryImages)
            $userModel->update(['avatar_public_id' => $avatarPublicId]);
        });

        Announcement::aboutUser(new UserProfileUpdated((string) $userModel->id), (string) $userModel->id);

        /** @var UserModel $freshUser */
        $freshUser = $userModel->fresh();

        return $this->dtoFactory->createUserDTO($freshUser);
    }

    public function changePassword(string $userId, string $currentPassword, string $newPassword): bool
    {
        $changed = $this->changingAccount(
            $userId,
            static fn (UserModel $userModel): bool => Hash::check($currentPassword, $userModel->password)
                && $userModel->update(['password' => $newPassword]),
        );

        if ($changed) {
            Announcement::aboutUser(new UserPasswordChanged($userId), $userId);
        }

        return $changed;
    }

    public function verifyPendingEmail(string $userId, string $hash): bool
    {
        return $this->changingAccount($userId, static function (UserModel $userModel) use ($hash): bool {
            if ($userModel->pending_email === null || ! hash_equals(sha1($userModel->pending_email), $hash)) {
                return false;
            }

            // The signed link reached the new address, so it is verified as well. Not mass
            // assignable on purpose: forceFill, like markEmailAsVerified()
            return $userModel->forceFill([
                'email' => $userModel->pending_email,
                'pending_email' => null,
                'email_verified_at' => $userModel->email_verified_at ?? now(),
            ])->save();
        });
    }

    public function uploadAvatar(string $userId, string $contents, string $mimeType): string
    {
        $avatarSettings = ImageOptimizationSettingsDTO::withOverrides([
            'maxWidth' => 512,
            'maxHeight' => 512,
            'quality' => 90,
            'minSizeBytes' => 0, // Always optimize avatars
        ]);

        $optimizedContents = $this->imageOptimizer->optimize(
            $contents,
            $mimeType,
            $avatarSettings
        );

        // Never named after the account: whoever sees the picture sees its address (core#1176)
        $fullPath = $this->avatarPaths->forAccount($optimizedContents);

        try {
            if (Storage::disk('images')->put($fullPath, $optimizedContents) === false) {
                throw new RuntimeException('The profile picture could not be stored.');
            }
        } catch (Throwable $exception) {
            // It may have kept the file all the same, and only its answer was lost (core#1095)
            $this->pictures->release($fullPath);

            throw $exception;
        }

        return $fullPath;
    }

    public function uploadAvatarFromFile(string $userId, UploadedFile $file): string
    {
        return $this->uploadAvatar(
            $userId,
            $file->getContent(),
            $file->getMimeType() ?? 'image/jpeg'
        );
    }

    public function hasVerifiedEmail(string $userId): bool
    {
        $userModel = $this->userModelQuery->findModelById(UserId::fromString($userId));

        return $userModel instanceof UserModel && $userModel->hasVerifiedEmail();
    }

    /**
     * Saves an account whose new picture, if any, is already stored (core#1095). Its row is held before it is
     * read: of two uploads at once, the second one replaces the picture of the first, and an account
     * anonymized meanwhile counts as gone and gets nothing back. Not saved, the new picture goes,
     * unless whoever calls this undoes a transaction of its own.
     *
     * @param  Closure(UserModel): void  $save
     */
    private function savingPicture(string $userId, ?string $newPicture, Closure $save): UserModel
    {
        try {
            return DB::transaction(function () use ($userId, $save): UserModel {
                $userModel = $this->heldAccount($userId) ?? throw UserNotFoundException::withId($userId);

                $save($userModel);

                return $userModel;
            });
        } catch (Throwable $exception) {
            $this->pictures->release((string) $newPicture);

            throw $exception;
        }
    }

    /**
     * Changes an account with its row held (core#1192). False, and nothing saved, when it is gone.
     *
     * @param  Closure(UserModel): bool  $change
     */
    private function changingAccount(string $userId, Closure $change): bool
    {
        return DB::transaction(function () use ($userId, $change): bool {
            $userModel = $this->heldAccount($userId);

            return $userModel instanceof UserModel && $change($userModel);
        });
    }

    /**
     * The account, read once its row is held: anonymizing it at the same moment either waits and erases
     * what is written here, or came first and counts as gone, so nothing of the person comes back.
     * Must run inside a transaction.
     */
    private function heldAccount(string $userId): ?UserModel
    {
        AccountRowLock::hold($userId);
        $userModel = $this->userModelQuery->findModelById(UserId::fromString($userId));

        return $userModel instanceof UserModel && $userModel->anonymized_at === null ? $userModel : null;
    }

    private function recordVerificationLink(string $userId): void
    {
        try {
            $this->verificationLinks->record($userId);
        } catch (Throwable $exception) {
            // Never worth losing the registration over: the resend still checks its limits
            Log::warning('[AuthService] The verification link sent on registering could not be counted', [
                'userId' => $userId,
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * Module fields of the form (core#699). Listeners are the modules' and should be queued; one
     * that throws is logged without personal data and never undoes nor stops the registration.
     *
     * @param  array<string, bool>  $values
     */
    private function announceRegistrationFields(string $userId, array $values): void
    {
        if ($values === []) {
            return;
        }

        try {
            Event::dispatch(new RegistrationFieldsSubmitted($userId, $values));
        } catch (Throwable $exception) {
            Log::error('[AuthService] A RegistrationFieldsSubmitted listener failed', [
                'userId' => $userId,
                'fields' => array_keys($values),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @throws UserNotFoundException
     */
    private function getUserModelOrFail(string $userId): UserModel
    {
        $userModel = $this->userModelQuery->findModelById(
            UserId::fromString($userId)
        );

        if (! $userModel instanceof UserModel) {
            throw UserNotFoundException::withId($userId);
        }

        return $userModel;
    }
}
