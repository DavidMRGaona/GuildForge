<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\AnonymizeUserDTO;
use App\Application\PersonalData\DTOs\AnonymizationResultDTO;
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
     * The result says what could not be reached: installed modules that are not running, and an
     * address that could not be read.
     *
     * @throws UserNotFoundException
     * @throws PersonalDataErasureFailedException when a source failed: nothing was anonymized
     */
    public function anonymize(string $userId): AnonymizationResultDTO;

    /**
     * Anonymize user data with content transfer option.
     * Allows transferring user's content to another user before anonymization.
     *
     * @throws UserNotFoundException
     * @throws PersonalDataErasureFailedException when a source failed: nothing was anonymized
     */
    public function anonymizeWithContentTransfer(AnonymizeUserDTO $dto): AnonymizationResultDTO;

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
