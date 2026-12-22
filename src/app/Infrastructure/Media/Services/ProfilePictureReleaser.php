<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Services;

use App\Application\Media\Services\MediaFileReleaserInterface;
use App\Infrastructure\Media\Exceptions\ProfilePictureNotDeletedException;
use App\Infrastructure\Media\Jobs\DeleteProfilePictureJob;
use App\Infrastructure\Media\Sources\AvatarMediaSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lets go of the picture an account no longer uses: replaced, taken away, or the account anonymized or
 * deleted for good (core#1092). Once the change is committed, and never at the expense of whatever else
 * waits for that commit.
 *
 * Only a file in the folders of profile pictures is deleted directly, unless some account has it by then:
 * pictures are never shared with other records, and the media library hides those folders, so nothing else
 * would ever delete it. Any other path (never an upload of this field) may be somebody else's image: it is
 * released and kept while in use.
 */
final readonly class ProfilePictureReleaser
{
    public function __construct(
        private MediaFileReleaserInterface $sharedFiles,
    ) {}

    public function release(string $storedPath): void
    {
        if ($storedPath === '') {
            return;
        }

        DB::afterCommit(function () use ($storedPath): void {
            try {
                if ($this->isProfilePicture($storedPath)) {
                    DeleteProfilePictureJob::dispatch($storedPath);
                } else {
                    $this->sharedFiles->release($storedPath);
                }
            } catch (ProfilePictureNotDeletedException) {
                // The sync queue ran it right here: the job itself has already said so
            } catch (Throwable $exception) {
                // No failed job will tell: «Errores» does, and the log says which file (the path holds ids only)
                report($exception);
                Log::error('[Media] The deletion of a profile picture could not be queued; it is still published.', [
                    'path' => $storedPath,
                    'exception' => $exception::class,
                ]);
            }
        });
    }

    private function isProfilePicture(string $storedPath): bool
    {
        $path = ltrim(str_replace('\\', '/', $storedPath), '/');

        return ! str_contains($path, '..')
            && array_any(AvatarMediaSource::FOLDERS, static fn (string $folder): bool => str_starts_with($path, $folder));
    }
}
