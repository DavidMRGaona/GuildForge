<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Services;

use App\Application\Media\Services\MediaFileReleaserInterface;
use App\Infrastructure\Media\Exceptions\ProfilePictureNotDeletedException;
use App\Infrastructure\Media\Jobs\DeleteProfilePictureJob;
use App\Infrastructure\Media\Sources\AvatarMediaSource;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\Bus;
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
            if ($this->isProfilePicture($storedPath)) {
                $this->queueDeletion($storedPath);

                return;
            }

            $this->guarded($storedPath, fn () => $this->sharedFiles->release($storedPath));
        });
    }

    /**
     * Queues the deletion of a file in the folders of profile pictures without waiting for any commit. With a
     * time, it is what cleans up after whoever stops half way: the job keeps the file if some account has it by
     * then, so whoever is still at work must be done with it well before.
     *
     * @return bool false when it could not be queued, or when the sync queue ran it and the file is still there
     */
    public function queueDeletion(string $storedPath, ?DateTimeInterface $at = null): bool
    {
        return $this->isProfilePicture($storedPath)
            && $this->guarded($storedPath, static fn () => Bus::dispatch(new DeleteProfilePictureJob($storedPath)->delay($at)));
    }

    /**
     * @param  Closure(): mixed  $letGo
     */
    private function guarded(string $storedPath, Closure $letGo): bool
    {
        try {
            $letGo();

            return true;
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

        return false;
    }

    private function isProfilePicture(string $storedPath): bool
    {
        $path = ltrim(str_replace('\\', '/', $storedPath), '/');

        return ! str_contains($path, '..')
            && array_any(AvatarMediaSource::FOLDERS, static fn (string $folder): bool => str_starts_with($path, $folder));
    }
}
