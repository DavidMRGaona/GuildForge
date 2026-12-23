<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands;

use App\Domain\Events\UserProfileUpdated;
use App\Infrastructure\Media\Jobs\DeleteProfilePictureJob;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Storage\Cloudinary\CloudinaryPathMapper;
use App\Infrastructure\Storage\Cloudinary\CloudinaryStorageAdapter;
use Closure;
use Cloudinary\Api\Admin\AdminApi;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;
use DateTimeInterface;
use Illuminate\Console\CacheCommandMutex;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use RuntimeException;
use Tests\Support\Images\ImageFixtures;
use Tests\TestCase;

/**
 * Profile pictures stored under "users/<account id>/" are moved once to an address without the id
 * (core#1176). Whatever fails, an account always points at a file that exists.
 */
final class MoveProfilePicturesCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string COMMAND = 'users:move-profile-pictures';

    private const string NEW_PATH = '#^avatars/\d{4}/\d{2}/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    private FilesystemAdapter $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = Storage::fake('images');
    }

    public function test_a_picture_is_copied_the_account_pointed_at_it_and_the_old_one_deleted(): void
    {
        $picture = ImageFixtures::jpeg();
        $user = $this->userWithPicture($picture);
        $old = (string) $user->avatar_public_id;
        Event::fake([UserProfileUpdated::class]);

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('1 picture(s) moved, 0 failed')
            // Next to the id, the new address would say what moving it hides
            ->doesntExpectOutputToContain('avatars/')
            ->assertSuccessful();

        $new = (string) $user->refresh()->avatar_public_id;
        $this->assertMatchesRegularExpression(self::NEW_PATH.'\.jpg$#', $new);
        $this->assertStringNotContainsString($user->id, $new);
        // Nor the old name, which would tie the new address to the old one
        $this->assertStringNotContainsString(pathinfo($old, PATHINFO_FILENAME), $new);
        $this->assertSame($picture, $this->disk->get($new));
        $this->disk->assertMissing($old);
        Event::assertDispatchedTimes(UserProfileUpdated::class, 1);
        Event::assertDispatched(UserProfileUpdated::class, static fn (UserProfileUpdated $event): bool => $event->userId === $user->id);
    }

    public function test_an_animated_picture_keeps_its_mark(): void
    {
        $gif = ImageFixtures::gif(2);
        $user = $this->userWithPicture($gif, '0d1c2b3a-animated.gif');

        $this->artisanCommand(self::COMMAND)->assertSuccessful();

        $new = (string) $user->refresh()->avatar_public_id;
        $this->assertMatchesRegularExpression(self::NEW_PATH.'-animated\.gif$#', $new);
        $this->assertSame($gif, $this->disk->get($new));
    }

    public function test_deactivated_accounts_and_bots_are_moved_too(): void
    {
        $deactivated = $this->userWithPicture(ImageFixtures::jpeg());
        $deactivated->delete();
        $bot = $this->userWithPicture(ImageFixtures::jpeg());
        $bot->forceFill(['bot_key' => 'core.test'])->save();

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('2 picture(s) moved')
            ->assertSuccessful();

        foreach ([$deactivated, $bot] as $account) {
            $current = UserModel::query()->withBots()->withTrashed()->findOrFail($account->id);
            $this->assertMatchesRegularExpression(self::NEW_PATH.'#', (string) $current->avatar_public_id);
        }
    }

    public function test_other_pictures_are_left_alone_and_never_read(): void
    {
        // Not on the disk: reading either would be reported as a failure
        $fromThePanel = UserModel::factory()->create(['avatar_public_id' => 'avatars/2026/11/0d1c2b3a.jpg']);
        UserModel::factory()->create(['avatar_public_id' => null]);
        $updatedAt = $fromThePanel->updated_at;

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('0 picture(s) moved, 0 failed')
            ->assertSuccessful();

        $this->assertSame('avatars/2026/11/0d1c2b3a.jpg', $fromThePanel->refresh()->avatar_public_id);
        $this->assertEquals($updatedAt, $fromThePanel->updated_at);
    }

    public function test_dry_run_lists_the_pictures_without_changing_anything(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;

        $this->artisanCommand(self::COMMAND, ['--dry-run' => true])
            ->expectsOutputToContain($old)
            ->expectsOutputToContain('1 picture(s) would be moved')
            ->assertSuccessful();

        $this->assertSame($old, $user->refresh()->avatar_public_id);
        $this->assertSame([$old], $this->disk->allFiles());
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $this->artisanCommand(self::COMMAND)->assertSuccessful();
        $new = $user->refresh()->avatar_public_id;

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('0 picture(s) moved')
            ->assertSuccessful();

        $this->assertSame($new, $user->refresh()->avatar_public_id);
        $this->assertSame([$new], $this->disk->allFiles());
    }

    public function test_a_second_run_at_the_same_time_stops_without_touching_anything(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = $user->avatar_public_id;
        $command = $this->app->make(Kernel::class)->all()[self::COMMAND];
        $this->assertInstanceOf(Command::class, $command);
        $mutex = $this->app->make(CacheCommandMutex::class);
        $this->assertTrue($mutex->create($command));

        try {
            $this->artisanCommand(self::COMMAND)
                ->expectsOutputToContain('already running')
                ->assertFailed();
        } finally {
            $mutex->forget($command);
        }

        $this->assertSame($old, $user->refresh()->avatar_public_id);
        $this->assertSame([$old], $this->disk->allFiles());
    }

    public function test_a_picture_that_cannot_be_read_is_reported_and_the_rest_are_moved(): void
    {
        $missing = UserModel::factory()->create(['avatar_public_id' => 'users/u1/gone.jpg']);
        $user = $this->userWithPicture(ImageFixtures::jpeg());

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('could not be read whole')
            ->expectsOutputToContain('1 picture(s) moved, 1 failed')
            ->assertFailed();

        $this->assertSame('users/u1/gone.jpg', $missing->refresh()->avatar_public_id);
        $this->assertStringStartsWith('avatars/', (string) $user->refresh()->avatar_public_id);
    }

    public function test_a_picture_replaced_meanwhile_wins_and_the_copy_is_deleted(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $this->disk->put('avatars/2026/12/fresh.png', ImageFixtures::png());
        $this->replaceDisk(afterPut: static function () use ($user): void {
            UserModel::query()->whereKey($user->id)->update(['avatar_public_id' => 'avatars/2026/12/fresh.png']);
        });

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('changed meanwhile')
            ->expectsOutputToContain('0 picture(s) moved, 0 failed')
            ->assertSuccessful();

        $this->assertSame('avatars/2026/12/fresh.png', $user->refresh()->avatar_public_id);
        // Nobody has the old one any more either, so the deletion queued beforehand takes it away
        $this->assertSame(['avatars/2026/12/fresh.png'], $this->disk->allFiles());
    }

    public function test_an_account_anonymized_meanwhile_gets_nothing_back(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $this->replaceDisk(afterPut: static function () use ($user): void {
            UserModel::query()->whereKey($user->id)->update(['avatar_public_id' => null, 'anonymized_at' => now()]);
        });

        $this->artisanCommand(self::COMMAND)->assertSuccessful();

        $this->assertNull($user->refresh()->avatar_public_id);
        $this->assertSame([], $this->disk->allFiles());
    }

    public function test_a_copy_the_disk_refuses_leaves_the_account_as_it_was(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        $this->replaceDisk(putResult: false);

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('could not be stored (the disk refused it)')
            ->expectsOutputToContain('0 picture(s) moved, 1 failed')
            ->assertFailed();

        $this->assertSame($old, $user->refresh()->avatar_public_id);
        $this->assertSame([$old], $this->disk->allFiles());
    }

    public function test_a_copy_that_throws_after_being_stored_is_not_left_behind(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        $this->replaceDisk(afterPut: static function (): never {
            throw new RuntimeException('the answer was lost');
        });

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('could not be stored (RuntimeException)')
            ->assertFailed();

        $this->assertSame($old, $user->refresh()->avatar_public_id);
        $this->assertSame([$old], $this->disk->allFiles());
    }

    public function test_a_copy_that_cannot_be_read_back_whole_keeps_the_original(): void
    {
        $picture = ImageFixtures::jpeg();
        $user = $this->userWithPicture($picture);
        $old = (string) $user->avatar_public_id;

        // Missing, or anything but a picture
        foreach ([null, 'not a picture'] as $copy) {
            $this->replaceDisk(copyReadAs: static fn (): ?string => $copy);

            $this->artisanCommand(self::COMMAND)
                ->expectsOutputToContain('the copy could not be stored')
                ->expectsOutputToContain('0 picture(s) moved, 1 failed')
                ->assertFailed();

            $this->assertSame($old, $user->refresh()->avatar_public_id);
            $this->assertSame([$old], $this->disk->allFiles());
            $this->assertSame($picture, $this->disk->get($old));
        }
    }

    public function test_a_picture_that_arrives_cut_short_is_not_moved(): void
    {
        // The real disk, over a store whose answer ends before the length it announced
        $user = UserModel::factory()->create(['avatar_public_id' => 'users/u1/0d1c2b3a.jpg']);
        $picture = ImageFixtures::jpeg();
        $admin = $this->createStub(AdminApi::class);
        $admin->method('asset')->willReturn(new ApiResponse(['secure_url' => 'https://res.cloudinary.com/test-cloud/a', 'bytes' => strlen($picture)], []));
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method($this->anything());
        $cloudinary = $this->createStub(Cloudinary::class);
        $cloudinary->method('adminApi')->willReturn($admin);
        $cloudinary->method('uploadApi')->willReturn($upload);
        $http = new Factory;
        $http->fake(['*' => Factory::response(substr($picture, 0, -100), 200, ['Content-Length' => (string) strlen($picture)])]);
        $adapter = new CloudinaryStorageAdapter($cloudinary, new CloudinaryPathMapper('site'), null, $http);
        Storage::set('images', new FilesystemAdapter(new Filesystem($adapter), $adapter, []));

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('could not be read whole')
            ->expectsOutputToContain('0 picture(s) moved, 1 failed')
            ->assertFailed();

        $this->assertSame('users/u1/0d1c2b3a.jpg', $user->refresh()->avatar_public_id);
    }

    public function test_a_run_killed_at_any_point_leaves_the_file_nobody_uses_to_the_queue(): void
    {
        $this->freezeSecond();
        Bus::fake([DeleteProfilePictureJob::class]);
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        $beforeTheCopy = $beforePointing = [];
        $this->replaceDisk(beforePut: function () use (&$beforeTheCopy): void {
            $beforeTheCopy = $this->queuedDeletions();
        });
        DB::beforeExecuting(function (string $query) use (&$beforePointing): void {
            if (str_starts_with($query, 'update "users"')) {
                $beforePointing = $this->queuedDeletions();
            }
        });

        $this->artisanCommand(self::COMMAND)->assertSuccessful();

        $new = (string) $user->refresh()->avatar_public_id;
        $inAnHour = now()->addHour()->toDateTimeString();
        $this->assertSame([[$new, $inAnHour]], $beforeTheCopy);
        $this->assertSame([[$new, $inAnHour], [$old, $inAnHour]], $beforePointing);
        // The usual end does not wait for them
        $this->assertSame([[$new, $inAnHour], [$old, $inAnHour], [$old, null]], $this->queuedDeletions());
    }

    public function test_an_account_is_never_pointed_at_a_copy_the_queue_may_be_deleting(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        // As when the machine sleeps half way
        $this->replaceDisk(afterPut: fn () => $this->travel(31)->minutes());

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('it took too long')
            ->expectsOutputToContain('0 picture(s) moved, 1 failed')
            ->assertFailed();

        $this->assertSame($old, $user->refresh()->avatar_public_id);
        $this->assertSame([$old], $this->disk->allFiles());
    }

    public function test_the_deletion_queued_beforehand_keeps_the_picture_the_account_has(): void
    {
        config(['queue.default' => 'database']);
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $this->artisanCommand(self::COMMAND)->assertSuccessful();

        $this->travel(61)->minutes();
        // The whole suite runs in this process: past the worker's usual limit it would stop with the jobs untouched
        $this->artisanCommand('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096])->assertSuccessful();

        $this->assertDatabaseEmpty('jobs');
        $this->assertSame([$user->refresh()->avatar_public_id], $this->disk->allFiles());
    }

    public function test_nothing_is_copied_while_the_queue_takes_no_deletions(): void
    {
        Exceptions::fake();
        config(['queue.default' => 'missing']);
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('could not be queued')
            ->expectsOutputToContain('0 picture(s) moved, 1 failed')
            ->assertFailed();

        $this->assertSame($old, $user->refresh()->avatar_public_id);
        $this->assertSame([$old], $this->disk->allFiles());
    }

    public function test_an_old_file_that_may_stay_published_is_not_a_success(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        // The sync queue runs it right there, with no later tries
        $this->replaceDisk(keeps: 'users/');

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('the old file may still be published')
            ->expectsOutputToContain('1 picture(s) moved, 0 failed')
            ->assertFailed();

        $this->assertStringStartsWith('avatars/', (string) $user->refresh()->avatar_public_id);
        $this->disk->assertExists($old);
    }

    public function test_an_account_that_cannot_be_pointed_at_the_copy_keeps_its_picture(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        DB::beforeExecuting(static function (string $query): void {
            if (str_starts_with($query, 'update "users"')) {
                throw new RuntimeException('the database is gone');
            }
        });

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('could not be pointed at the copy (RuntimeException)')
            ->expectsOutputToContain('0 picture(s) moved, 1 failed')
            ->assertFailed();

        $this->assertSame($old, $user->refresh()->avatar_public_id);
        $this->assertSame([$old], $this->disk->allFiles());
    }

    public function test_an_account_pointed_at_the_copy_whose_answer_was_lost_keeps_the_copy(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        DB::listen(static function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'update "users"')) {
                throw new RuntimeException('the answer was lost');
            }
        });

        $this->artisanCommand(self::COMMAND)->assertFailed();

        $new = (string) $user->refresh()->avatar_public_id;
        $this->assertStringStartsWith('avatars/', $new);
        $this->assertSame([$new], $this->disk->allFiles());
    }

    public function test_a_listener_that_fails_never_stops_the_rest(): void
    {
        Exceptions::fake();
        $users = [$this->userWithPicture(ImageFixtures::jpeg()), $this->userWithPicture(ImageFixtures::jpeg())];
        Event::listen(UserProfileUpdated::class, static function (): never {
            throw new RuntimeException('the module failed');
        });

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('a listener of the change failed (RuntimeException)')
            ->expectsOutputToContain('2 picture(s) moved, 0 failed')
            ->assertSuccessful();

        $paths = array_map(static fn (UserModel $user): string => (string) $user->refresh()->avatar_public_id, $users);
        $this->assertEqualsCanonicalizing($paths, $this->disk->allFiles());
        Exceptions::assertReportedCount(2);
    }

    public function test_an_anonymized_account_that_still_names_a_picture_is_counted_and_left_alone(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        $user->update(['anonymized_at' => now()]);

        foreach ([[], ['--dry-run' => true]] as $options) {
            $this->artisanCommand(self::COMMAND, $options)
                ->expectsOutputToContain('0 picture(s)')
                ->expectsOutputToContain('1 anonymized account(s) still name a picture')
                ->assertSuccessful();
        }

        $this->assertSame($old, $user->refresh()->avatar_public_id);
        $this->disk->assertExists($old);
    }

    public function test_a_file_another_account_still_uses_is_kept_until_that_one_is_moved(): void
    {
        $first = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $first->avatar_public_id;
        $second = UserModel::factory()->create(['avatar_public_id' => $old]);

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('2 picture(s) moved, 0 failed')
            ->assertSuccessful();

        $paths = [(string) $first->refresh()->avatar_public_id, (string) $second->refresh()->avatar_public_id];
        $this->assertNotSame($paths[0], $paths[1]);
        $this->assertEqualsCanonicalizing($paths, $this->disk->allFiles());
    }

    /**
     * Puts a disk over the fake one that can refuse writes or deletions, give the copy back as something else, or run
     * code right after a write (as another process would between this run's copy and its update).
     */
    private function replaceDisk(?Closure $afterPut = null, bool $putResult = true, ?Closure $copyReadAs = null, ?Closure $beforePut = null, ?string $keeps = null): void
    {
        $fake = $this->disk;
        Storage::set('images', new class($fake, $afterPut, $putResult, $copyReadAs, $beforePut, $keeps) extends FilesystemAdapter
        {
            public function __construct(FilesystemAdapter $fake, private readonly ?Closure $afterPut, private readonly bool $putResult, private readonly ?Closure $copyReadAs, private readonly ?Closure $beforePut, private readonly ?string $keeps)
            {
                parent::__construct($fake->getDriver(), $fake->getAdapter(), $fake->getConfig());
            }

            public function put($path, $contents, $options = [])
            {
                if ($this->beforePut instanceof Closure) {
                    ($this->beforePut)();
                }

                if (! $this->putResult) {
                    return false;
                }

                $stored = parent::put($path, $contents, $options);

                if ($this->afterPut instanceof Closure) {
                    ($this->afterPut)();
                }

                return $stored;
            }

            /** @param  string|array<int, string>  $paths */
            public function delete($paths)
            {
                return ! ($this->keeps !== null && is_string($paths) && str_starts_with($paths, $this->keeps)) && parent::delete($paths);
            }

            public function get($path)
            {
                return $this->copyReadAs instanceof Closure && str_starts_with($path, 'avatars/') ? ($this->copyReadAs)() : parent::get($path);
            }
        });
    }

    /**
     * @return list<array{string, string|null}> each path and when its deletion is due, null right away
     */
    private function queuedDeletions(): array
    {
        return array_values(Bus::dispatched(DeleteProfilePictureJob::class)
            ->map(static fn (DeleteProfilePictureJob $job): array => [
                $job->storedPath,
                $job->delay instanceof DateTimeInterface ? $job->delay->format('Y-m-d H:i:s') : null,
            ])->all());
    }

    private function userWithPicture(string $contents, string $name = '0d1c2b3a.jpg'): UserModel
    {
        $user = UserModel::factory()->create();
        $path = 'users/'.$user->id.'/'.$name;
        $this->disk->put($path, $contents);
        $user->update(['avatar_public_id' => $path]);

        return $user;
    }
}
