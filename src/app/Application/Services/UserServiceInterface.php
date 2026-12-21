<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\AnonymizeUserDTO;
use App\Domain\Exceptions\UserNotFoundException;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;

interface UserServiceInterface
{
    /**
     * Check if user can access the admin panel.
     */
    public function canAccessPanel(string $userId): bool;

    /**
     * Anonymize user data for GDPR compliance, through every personal data source (core#1055).
     * This action is irreversible.
     *
     * @return list<string> installed modules not running now: they keep their data until they run
     *                      again and the erasure is repeated
     *
     * @throws UserNotFoundException
     * @throws PersonalDataErasureFailedException when a source failed: nothing was anonymized
     */
    public function anonymize(string $userId): array;

    /**
     * Anonymize user data with content transfer option.
     * Allows transferring user's content to another user before anonymization.
     *
     * @return list<string> installed modules not running now, as anonymize()
     *
     * @throws UserNotFoundException
     * @throws PersonalDataErasureFailedException when a source failed: nothing was anonymized
     */
    public function anonymizeWithContentTransfer(AnonymizeUserDTO $dto): array;

    /**
     * Count user's content (articles, etc.).
     *
     * @return array{articles: int}
     */
    public function countUserContent(string $userId): array;

    /**
     * Check if user has admin role.
     */
    public function isAdmin(string $userId): bool;
}
