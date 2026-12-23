<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Events\UserProfileUpdated;
use App\Infrastructure\Images\AvatarPath;
use App\Infrastructure\Media\Services\ProfilePictureReleaser;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Moves the profile pictures stored under "users/<account id>/", whose address gave the id away to
 * whoever saw the picture, to the random addresses new ones get (core#1176, AvatarPath). Run once by
 * hand after deploying; it can be run again: a picture already moved is no longer under that folder.
 *
 * The picture is copied, the copy read back, the account pointed at it, only if it still has the old
 * picture, and only then the old file let go of (ProfilePictureReleaser: a queued job, tried for hours,
 * which keeps any file some account has). The copy is stored like any upload, so a large one may be
 * compressed again. It gets a new name too: the old one would tie the new address to the id. Deactivated
 * accounts and bots are moved as well; anonymized ones have no picture, and are counted if they name one.
 *
 * Isolated by default (a second run at the same time stops at once). Whatever fails, an account always
 * points at a file that exists. The deletion of each file is queued for an hour later before it can be left
 * without an owner, so a run killed half way leaves none for good: the job keeps the one the account has.
 */
final class MoveProfilePicturesCommand extends Command implements Isolatable
{
    private const string OLD_FOLDER = 'users/';

    private const int CLEAN_UP_AFTER_MINUTES = 60;

    /** Well before the clean up: past it, the copy may be going away, and no account is pointed at it */
    private const int POINT_WITHIN_MINUTES = 30;

    protected $signature = 'users:move-profile-pictures
                            {--dry-run : List the pictures that would be moved without reading or changing anything}';

    protected $description = 'Move the profile pictures stored under the id of their account to addresses without it';

    /** @var bool */
    protected $isolated = true;

    protected $isolatedExitCode = self::FAILURE;

    private int $moved = 0;

    private int $failed = 0;

    private int $leftBehind = 0;

    public function handle(AvatarPath $paths, ProfilePictureReleaser $pictures): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $disk = Storage::disk('images');
        // The same instance serves every call within a process
        $this->moved = $this->failed = $this->leftBehind = 0;

        $accounts = $this->withOldPicture()
            ->whereNull('anonymized_at')
            ->select(['id', 'avatar_public_id'])
            ->lazyById(100);

        foreach ($accounts as $account) {
            $old = (string) $account->avatar_public_id;

            if ($dryRun) {
                $this->line("  {$account->id}: {$old}");
                $this->moved++;

                continue;
            }

            $this->move($disk, $paths, $pictures, (string) $account->id, $old);
        }

        $this->components->info($dryRun
            ? "{$this->moved} picture(s) would be moved."
            : "{$this->moved} picture(s) moved, {$this->failed} failed. The old files go once the queue runs.");
        $this->reportAnonymized();

        return $this->failed + $this->leftBehind > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function move(Filesystem $disk, AvatarPath $paths, ProfilePictureReleaser $pictures, string $userId, string $old): void
    {
        $contents = $this->read($disk, $old);

        if ($contents === null) {
            $this->reportFailure("{$userId}: the picture could not be read whole; left as it is.");

            return;
        }

        $new = $paths->forAccount($contents);
        $startedAt = now()->toImmutable();
        $cleanUpAt = $startedAt->addMinutes(self::CLEAN_UP_AFTER_MINUTES);

        if (! $pictures->queueDeletion($new, $cleanUpAt)) {
            $this->reportFailure("{$userId}: the clean up of the copy could not be queued; left as it is.");

            return;
        }

        $refused = $this->store($disk, $new, $contents);

        if ($refused !== null) {
            $this->reportFailure("{$userId}: the copy could not be stored ({$refused}); left as it is.");
            // It may have been kept all the same, and only its answer lost (core#1095)
            $pictures->release($new);

            return;
        }

        if (! $pictures->queueDeletion($old, $cleanUpAt)) {
            $this->reportFailure("{$userId}: the deletion of the old file could not be queued; left as it is.");
            $pictures->release($new);

            return;
        }

        if (now()->greaterThan($startedAt->addMinutes(self::POINT_WITHIN_MINUTES))) {
            $this->reportFailure("{$userId}: it took too long; left as it is.");
            $pictures->release($new);

            return;
        }

        try {
            // Query builder: no model events, so nothing lets go of the old picture before the account
            // points at the copy. Guarded on the old value in case the picture changed meanwhile
            $pointed = $this->withOldPicture()
                ->whereKey($userId)
                ->whereNull('anonymized_at')
                ->where('avatar_public_id', $old)
                ->update(['avatar_public_id' => $new]) > 0;
        } catch (Throwable $exception) {
            $this->reportFailure("{$userId}: the account could not be pointed at the copy (".$exception::class.').');
            // It may have been, and only the answer lost: whichever file the account has is kept
            $pictures->release($new);
            $pictures->release($old);

            return;
        }

        if (! $pointed) {
            // Nothing left to do: whoever replaced or took away the picture lets go of the old file
            $this->components->warn("{$userId}: the picture changed meanwhile; the account keeps its current one.");
            $pictures->release($new);

            return;
        }

        // The id alone: next to the new address it would say what moving it hides
        $this->line("  {$userId}: moved");
        $this->moved++;

        if (! $pictures->queueDeletion($old)) {
            $this->leftBehind++;
            $this->components->error("{$userId}: moved, but the old file may still be published: its deletion failed or could not be queued.");
        }

        $this->announce($userId);
    }

    /**
     * Stores the copy and reads it back: the original goes afterwards, so its word is not enough.
     *
     * @return string|null why there is no copy to rely on, null when there is
     */
    private function store(Filesystem $disk, string $path, string $contents): ?string
    {
        try {
            if ($disk->put($path, $contents) === false) {
                return 'the disk refused it';
            }
        } catch (Throwable $exception) {
            return $exception::class;
        }

        $copy = $this->read($disk, $path);

        if ($copy === null) {
            return 'it could not be read back';
        }

        // Not byte by byte: a large picture is compressed again when stored
        return $this->isPicture($contents) && ! $this->isPicture($copy) ? 'it is not a picture' : null;
    }

    private function read(Filesystem $disk, string $path): ?string
    {
        try {
            $contents = $disk->get($path);
        } catch (Throwable) {
            return null;
        }

        return $contents === '' ? null : $contents;
    }

    private function isPicture(string $contents): bool
    {
        return @getimagesizefromstring($contents) !== false;
    }

    /**
     * @return Builder<UserModel>
     */
    private function withOldPicture(): Builder
    {
        return UserModel::query()->withBots()->withTrashed()->where('avatar_public_id', 'like', self::OLD_FOLDER.'%');
    }

    /**
     * An anonymized account has no picture, so one it still names is no copy to make but a leftover: its
     * file may still be published, and nothing else looks for it.
     */
    private function reportAnonymized(): void
    {
        $anonymized = $this->withOldPicture()->whereNotNull('anonymized_at')->count();

        if ($anonymized > 0) {
            $this->components->warn("{$anonymized} anonymized account(s) still name a picture under ".self::OLD_FOLDER.'. They are left as they are: look for those files in the image service.');
        }
    }

    /**
     * Modules that keep a copy of the account's picture hear about it as about any other change of it.
     */
    private function announce(string $userId): void
    {
        try {
            Event::dispatch(new UserProfileUpdated($userId));
        } catch (Throwable $exception) {
            report($exception);
            $this->components->warn("{$userId}: moved, but a listener of the change failed (".$exception::class.').');
        }
    }

    private function reportFailure(string $message): void
    {
        $this->failed++;
        $this->components->error($message);
    }
}
