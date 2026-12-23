<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands;

use App\Domain\Events\UserProfileUpdated;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Console\CacheCommandMutex;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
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
            ->expectsOutputToContain('users/u1/gone.jpg could not be read')
            ->expectsOutputToContain('1 picture(s) moved, 1 failed')
            ->assertFailed();

        $this->assertSame('users/u1/gone.jpg', $missing->refresh()->avatar_public_id);
        $this->assertStringStartsWith('avatars/', (string) $user->refresh()->avatar_public_id);
    }

    public function test_a_picture_replaced_meanwhile_wins_and_the_copy_is_deleted(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        $this->disk->put('avatars/2026/12/fresh.png', ImageFixtures::png());
        $this->replaceDisk(afterPut: static function () use ($user): void {
            UserModel::query()->whereKey($user->id)->update(['avatar_public_id' => 'avatars/2026/12/fresh.png']);
        });

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain('changed meanwhile')
            ->expectsOutputToContain('0 picture(s) moved, 0 failed')
            ->assertSuccessful();

        $this->assertSame('avatars/2026/12/fresh.png', $user->refresh()->avatar_public_id);
        // Whoever replaced the picture deletes the old one; this run only takes its own copy away
        $this->assertEqualsCanonicalizing(['avatars/2026/12/fresh.png', $old], $this->disk->allFiles());
    }

    public function test_an_account_anonymized_meanwhile_gets_nothing_back(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        $this->replaceDisk(afterPut: static function () use ($user): void {
            UserModel::query()->whereKey($user->id)->update(['avatar_public_id' => null, 'anonymized_at' => now()]);
        });

        $this->artisanCommand(self::COMMAND)->assertSuccessful();

        $this->assertNull($user->refresh()->avatar_public_id);
        $this->assertSame([$old], $this->disk->allFiles());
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

    public function test_an_old_file_that_cannot_be_deleted_is_reported(): void
    {
        $user = $this->userWithPicture(ImageFixtures::jpeg());
        $old = (string) $user->avatar_public_id;
        $this->replaceDisk(deleteResult: false);

        $this->artisanCommand(self::COMMAND)
            ->expectsOutputToContain($old.' could not be deleted (the disk refused it)')
            ->expectsOutputToContain('1 picture(s) moved, 0 failed, 1 unused file(s) left behind')
            ->assertFailed();

        $new = (string) $user->refresh()->avatar_public_id;
        $this->assertStringStartsWith('avatars/', $new);
        $this->disk->assertExists($new);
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
     * Puts a disk over the fake one that can refuse writes and deletes, or run code right after a
     * write (as another process would between this run's copy and its update).
     */
    private function replaceDisk(?Closure $afterPut = null, bool $putResult = true, bool $deleteResult = true): void
    {
        $fake = $this->disk;
        Storage::set('images', new class($fake, $afterPut, $putResult, $deleteResult) extends FilesystemAdapter
        {
            public function __construct(FilesystemAdapter $fake, private readonly ?Closure $afterPut, private readonly bool $putResult, private readonly bool $deleteResult)
            {
                parent::__construct($fake->getDriver(), $fake->getAdapter(), $fake->getConfig());
            }

            public function put($path, $contents, $options = [])
            {
                if (! $this->putResult) {
                    return false;
                }

                $stored = parent::put($path, $contents, $options);

                if ($this->afterPut instanceof Closure) {
                    ($this->afterPut)();
                }

                return $stored;
            }

            /**
             * @param  string|array<mixed>  $paths
             */
            public function delete($paths)
            {
                return $this->deleteResult && parent::delete($paths);
            }
        });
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
