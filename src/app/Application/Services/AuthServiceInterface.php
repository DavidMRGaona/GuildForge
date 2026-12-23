<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\CreateUserDTO;
use App\Application\DTOs\LoginAttemptDTO;
use App\Application\DTOs\Response\UserResponseDTO;
use App\Application\DTOs\UpdateUserDTO;
use Illuminate\Http\UploadedFile;

interface AuthServiceInterface
{
    /**
     * Register a new user. When modules added fields to the form, their checked values (keyed by
     * field key) are announced with RegistrationFieldsSubmitted once the account exists (core#699).
     *
     * @param  array<string, bool>  $registrationFields
     */
    public function register(CreateUserDTO $dto, array $registrationFields = []): UserResponseDTO;

    /**
     * Checks an email and a password. An account without two-factor authentication is signed in
     * (with «remember me» when asked). One with it on is not: nothing is signed in and no cookie
     * is queued until the sign-in challenge accepts a code (core#770, TwoFactorChallengeInterface).
     */
    public function attemptLogin(string $email, #[\SensitiveParameter] string $password, bool $remember = false): LoginAttemptDTO;

    /**
     * Log out the current user.
     */
    public function logout(): void;

    /**
     * Get the currently authenticated user.
     */
    public function getCurrentUser(): ?UserResponseDTO;

    /**
     * Send a password reset link to the user.
     */
    public function sendPasswordResetLink(string $email): void;

    /**
     * Reset the user's password.
     *
     * Returns false when the token is invalid or expired, or no account has that email (any more).
     */
    public function resetPassword(string $token, string $email, string $password): bool;

    /**
     * Send email verification notification.
     */
    public function sendEmailVerificationNotification(string $userId): void;

    /**
     * Send again the link that confirms the pending email change, to the pending address.
     * Returns false (and sends nothing) when the user has no pending email.
     */
    public function sendPendingEmailVerificationNotification(string $userId): bool;

    /**
     * Verify the user's email address. False, and nothing saved, when the link is not the current one or the
     * account is gone (deactivated or anonymized meanwhile).
     */
    public function verifyEmail(string $userId, string $hash): bool;

    /**
     * Update the user's profile.
     */
    public function updateProfile(string $userId, UpdateUserDTO $dto): UserResponseDTO;

    /**
     * Give an account without a public name the one the person chose (core#855), through the model
     * so the profile address follows it. Never replaces one: false, and nothing saved, when the
     * account already has a public name or is gone.
     */
    public function choosePublicName(string $userId, string $publicName): bool;

    /**
     * Replace the user's avatar, leaving the other profile fields and any pending email change alone.
     */
    public function updateAvatar(string $userId, string $avatarPublicId): UserResponseDTO;

    /**
     * Change the user's password. False when the current one is wrong or the account is gone.
     */
    public function changePassword(string $userId, string $currentPassword, string $newPassword): bool;

    /**
     * Verify and apply the pending email change. False, and nothing saved, when the link is not the current one
     * or the account is gone.
     */
    public function verifyPendingEmail(string $userId, string $hash): bool;

    /**
     * Upload and optimize a user avatar.
     *
     * @param  string  $userId  The user ID, never part of the address of the picture
     * @param  string  $contents  The raw file contents
     * @param  string  $mimeType  The file MIME type
     * @return string|null The avatar public ID, or null if upload failed
     */
    public function uploadAvatar(string $userId, string $contents, string $mimeType): ?string;

    /**
     * Upload and optimize a user avatar from an uploaded file.
     *
     * @param  string  $userId  The user ID
     * @param  UploadedFile  $file  The uploaded file
     * @return string|null The avatar public ID, or null if upload failed
     */
    public function uploadAvatarFromFile(string $userId, UploadedFile $file): ?string;

    /**
     * Check if the user has verified their email address.
     */
    public function hasVerifiedEmail(string $userId): bool;
}
