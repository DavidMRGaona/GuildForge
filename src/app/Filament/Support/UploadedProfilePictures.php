<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Infrastructure\Media\Services\ProfilePictureReleaser;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Throwable;

/**
 * The profile pictures the user form stored in this request: it stores them before the account is saved, and
 * one no account ends up with would stay published for ever (core#1095). Kept here and not in the page, whose
 * public methods and properties the browser can reach.
 */
final class UploadedProfilePictures
{
    /** @var list<string> */
    private array $paths = [];

    public function __construct(
        private readonly ProfilePictureReleaser $releaser,
    ) {}

    /**
     * Before storing it: a store that fails may have kept it all the same.
     */
    public function add(string $path): void
    {
        $this->paths[] = $path;
    }

    /**
     * Once the save has ended, whatever way it did, and its transaction with it.
     *
     * @return bool whether there was any
     */
    public function letGoOfUnsaved(): bool
    {
        $unsaved = array_filter($this->paths, fn (string $path): bool => ! $this->isSaved($path));
        $this->paths = [];

        foreach ($unsaved as $path) {
            $this->releaser->release($path);
        }

        return $unsaved !== [];
    }

    /**
     * Not knowing, it is let go of: the job that deletes it asks again, and keeps one in use.
     */
    private function isSaved(string $path): bool
    {
        try {
            return UserModel::query()->withBots()->withTrashed()
                ->whereNull('anonymized_at')
                ->where('avatar_public_id', $path)
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }
}
