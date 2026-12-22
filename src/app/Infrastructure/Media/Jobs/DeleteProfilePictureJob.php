<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Deletes a profile picture nobody uses any more (core#1092), tried again for some hours while the store
 * does not answer. When it gives up it stays among the failed jobs, where it can be retried, and in the
 * panel's «Errores», which tells the administration. Queued only by ProfilePictureReleaser.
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

    public function handle(): void
    {
        // The disk swallows the store's exceptions and answers false; a file already gone is a success
        if (! Storage::disk('images')->delete($this->storedPath)) {
            throw new RuntimeException('The image store did not delete a profile picture.');
        }
    }

    public function failed(): void
    {
        // The path holds ids only: it is what the administration needs to delete the file by hand
        Log::error('[Media] A profile picture could not be deleted; it is still published.', ['path' => $this->storedPath]);
    }
}
