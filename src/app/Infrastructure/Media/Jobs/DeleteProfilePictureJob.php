<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Jobs;

use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Infrastructure\Media\Exceptions\ProfilePictureNotDeletedException;
use App\Infrastructure\Media\Sources\AvatarMediaSource;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes a profile picture nobody uses any more (core#1092), tried again for some hours while the store
 * does not answer. When it gives up, the panel's «Errores» tells the administration, it stays among the
 * failed jobs while they are kept, where it can be retried, and the log says which file. Queued only by
 * ProfilePictureReleaser.
 */
final class DeleteProfilePictureJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public function __construct(
        public readonly string $storedPath,
    ) {}

    /**
     * @return list<int> seconds before each new try
     */
    public function backoff(): array
    {
        return [60, 600, 3600, 21600];
    }

    /**
     * @throws ProfilePictureNotDeletedException to be tried again
     */
    public function handle(AvatarMediaSource $pictures, MediaFileIdResolverInterface $ids): void
    {
        // It may run hours later, or be retried by hand after days, and an account may have it back (a form
        // opened before it was replaced, say)
        if ($this->isInUse($pictures, $ids)) {
            Log::info('[Media] A profile picture to delete is in use again; it was kept.', ['path' => $this->storedPath]);

            return;
        }

        try {
            // The disk swallows the store's exceptions and answers false; a file already gone is a success
            $deleted = Storage::disk('images')->delete($this->storedPath);
        } catch (Throwable $exception) {
            // One that cannot even be built, say
            throw ProfilePictureNotDeletedException::storeFailed($exception::class);
        }

        if (! $deleted) {
            throw ProfilePictureNotDeletedException::storeRefused();
        }
    }

    public function failed(): void
    {
        // The path holds ids only: it is what the administration needs to delete the file by hand
        Log::error('[Media] A profile picture could not be deleted; it is still published.', ['path' => $this->storedPath]);
    }

    /**
     * By any account but the anonymized: deactivated ones, which can come back, and bots included. Not
     * knowing is no reason to delete.
     */
    private function isInUse(AvatarMediaSource $pictures, MediaFileIdResolverInterface $ids): bool
    {
        try {
            $file = $ids->fromStoredPath($this->storedPath);
            $inUse = $file instanceof MediaFileId ? $pictures->usesFile($file) : null;
        } catch (Throwable $exception) {
            throw ProfilePictureNotDeletedException::useUnknown($exception::class);
        }

        return $inUse ?? throw ProfilePictureNotDeletedException::useUnknown('unreadable path');
    }
}
