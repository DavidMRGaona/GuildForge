<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Events\UserProfileUpdated;
use App\Infrastructure\Images\AvatarPath;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Moves the profile pictures stored under "users/<account id>/", whose address gave the id away to
 * whoever saw the picture, to the random addresses new ones get (core#1176, AvatarPath). Run once by
 * hand after deploying; it can be run again: a picture already moved is no longer under that folder.
 *
 * The picture is copied (original bytes, never re-encoded), the account is pointed at the copy, only if
 * it still has the old picture, and only then the old file is deleted. The copy gets a new name too: the
 * old one would tie the new address to the id. Deactivated accounts and bots are moved as well.
 *
 * Isolated by default (a second run at the same time stops at once). No file an account uses is ever
 * deleted, so an account always points at one that exists. A run killed between the copy and the update
 * leaves that copy unused, and the account as it was.
 */
final class MoveProfilePicturesCommand extends Command implements Isolatable
{
    private const string OLD_FOLDER = 'users/';

    protected $signature = 'users:move-profile-pictures
                            {--dry-run : List the pictures that would be moved without reading or changing anything}';

    protected $description = 'Move the profile pictures stored under the id of their account to addresses without it';

    /** @var bool */
    protected $isolated = true;

    protected $isolatedExitCode = self::FAILURE;

    private int $moved = 0;

    private int $failed = 0;

    private int $leftBehind = 0;

    public function handle(AvatarPath $paths): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $disk = Storage::disk('images');
        // The same instance serves every call within a process
        $this->moved = $this->failed = $this->leftBehind = 0;

        $accounts = UserModel::query()->withBots()->withTrashed()
            ->whereNull('anonymized_at')
            ->where('avatar_public_id', 'like', self::OLD_FOLDER.'%')
            ->select(['id', 'avatar_public_id'])
            ->lazyById(100);

        foreach ($accounts as $account) {
            $old = (string) $account->avatar_public_id;

            if ($dryRun) {
                $this->line("  {$account->id}: {$old}");
                $this->moved++;

                continue;
            }

            $this->move($disk, $paths, (string) $account->id, $old);
        }

        if ($dryRun) {
            $this->components->info("{$this->moved} picture(s) would be moved.");

            return self::SUCCESS;
        }

        $this->components->info("{$this->moved} picture(s) moved, {$this->failed} failed, {$this->leftBehind} unused file(s) left behind.");

        return $this->failed > 0 || $this->leftBehind > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function move(Filesystem $disk, AvatarPath $paths, string $userId, string $old): void
    {
        $contents = $this->read($disk, $old);

        if ($contents === null) {
            $this->reportFailure("{$userId}: {$old} could not be read; left as it is.");

            return;
        }

        $new = $paths->forAccount($contents);

        try {
            $refused = $disk->put($new, $contents) === false ? 'the disk refused it' : null;
        } catch (Throwable $exception) {
            $refused = $exception::class;
        }

        if ($refused !== null) {
            $this->reportFailure("{$userId}: the copy of {$old} could not be stored ({$refused}); left as it is.");
            // It may have been kept all the same, and only its answer lost (core#1095)
            $this->deleteUnused($disk, $userId, $new);

            return;
        }

        try {
            // Query builder: no model events, so nothing lets go of the old picture before the account
            // points at the copy. Guarded on the old value in case the picture changed meanwhile
            $pointed = UserModel::query()->withBots()->withTrashed()
                ->whereKey($userId)
                ->whereNull('anonymized_at')
                ->where('avatar_public_id', $old)
                ->update(['avatar_public_id' => $new]) > 0;
        } catch (Throwable $exception) {
            $this->reportFailure("{$userId}: the account could not be pointed at the copy of {$old} (".$exception::class.').');
            $this->deleteUnused($disk, $userId, $new);

            return;
        }

        if (! $pointed) {
            // Nothing left to do: whoever replaced or took away the picture lets go of the old file
            $this->components->warn("{$userId}: the picture changed meanwhile; the account keeps its current one.");
            $this->deleteUnused($disk, $userId, $new);

            return;
        }

        $this->line("  {$userId}: {$old} -> {$new}");
        $this->moved++;
        $this->deleteUnused($disk, $userId, $old);
        $this->announce($userId);
    }

    private function read(Filesystem $disk, string $path): ?string
    {
        try {
            return $disk->get($path);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Never a file some account has: another one with the same picture still needs it. Not knowing is no
     * reason to delete.
     */
    private function deleteUnused(Filesystem $disk, string $userId, string $path): void
    {
        try {
            if (UserModel::query()->withBots()->withTrashed()->where('avatar_public_id', $path)->exists()) {
                return;
            }

            $refused = $disk->delete($path) ? null : 'the disk refused it';
        } catch (Throwable $exception) {
            $refused = $exception::class;
        }

        if ($refused !== null) {
            $this->leftBehind++;
            $this->components->warn("{$userId}: {$path} could not be deleted ({$refused}); it is no longer used.");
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
