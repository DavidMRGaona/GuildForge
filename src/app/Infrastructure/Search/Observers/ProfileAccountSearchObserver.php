<?php

declare(strict_types=1);

namespace App\Infrastructure\Search\Observers;

use App\Application\Search\Services\SearchIndexerInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Search\Sources\ProfileSearchSource;

/**
 * The account decides part of whether its public profile may be found (core#984): its public name, and
 * whether it is active. A new public name, anonymizing, deactivating, restoring and deleting for good
 * refresh the profile's document, which is removed when it may no longer be found. The profile row's own
 * changes (visibility, address) refresh it from the provider. Bots have no profile.
 */
final readonly class ProfileAccountSearchObserver
{
    public function updated(UserModel $user): void
    {
        if (! $user->isBot() && $user->wasChanged(['display_name', 'anonymized_at'])) {
            $this->refresh($user);
        }
    }

    /** Deactivating (soft delete) and deleting for good */
    public function deleted(UserModel $user): void
    {
        if (! $user->isBot()) {
            $this->refresh($user);
        }
    }

    public function restored(UserModel $user): void
    {
        if (! $user->isBot()) {
            $this->refresh($user);
        }
    }

    private function refresh(UserModel $user): void
    {
        resolve(SearchIndexerInterface::class)->refresh(ProfileSearchSource::TYPE, (string) $user->getKey());
    }
}
