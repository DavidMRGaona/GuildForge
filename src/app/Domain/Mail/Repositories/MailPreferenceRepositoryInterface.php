<?php

declare(strict_types=1);

namespace App\Domain\Mail\Repositories;

use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\ValueObjects\UserId;

/**
 * Each person's choice per mail category. A category without a row has no choice: what that
 * means is up to the category (sent at once, or not at all when its mail is off by default,
 * core#1071), never to this repository.
 */
interface MailPreferenceRepositoryInterface
{
    /**
     * @return array<string, MailDelivery> What the person chose, by category key; a category they never chose is not there.
     */
    public function choicesFor(UserId $userId): array;

    /**
     * Save the given categories, leaving the others as they are. A boolean is the switch:
     * true means at once, false not at all.
     *
     * @param  array<string, bool|MailDelivery>  $preferences
     */
    public function save(UserId $userId, array $preferences): void;

    /**
     * Forget every mail choice of the person: category preferences, the pause, the things they
     * muted and the notices kept for their daily digest.
     */
    public function deleteForUser(UserId $userId): void;
}
