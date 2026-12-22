<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Application\DTOs\UpdateUserDTO;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaFileReleaserInterface;
use App\Application\Services\AuthServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Infrastructure\Media\Exceptions\ProfilePictureNotDeletedException;
use App\Infrastructure\Media\Jobs\DeleteProfilePictureJob;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\SystemErrors\InteractsWithSystemErrors;
use Tests\TestCase;

/**
 * A profile picture nobody uses any more goes for certain (core#1092): in a queued job tried again while
 * the store fails, whatever way the account let go of it.
 */
final class ProfilePictureReleaseTest extends TestCase
{
    use InteractsWithSystemErrors;
    use RefreshDatabase;

    private const string PICTURE = 'users/0193/0193aaaa.jpg';

    /** How many times the store was asked to delete */
    private int $tries = 0;

    /**
     * @param  Closure(UserModel): mixed  $letGo
     */
    #[DataProvider('ways')]
    public function test_every_way_of_letting_go_queues_the_deletion_after_the_commit(Closure $letGo): void
    {
        Queue::fake([DeleteProfilePictureJob::class]);
        $user = self::userWith(self::PICTURE);

        DB::transaction(static function () use ($letGo, $user): void {
            $letGo($user);
            Queue::assertNotPushed(DeleteProfilePictureJob::class);
        });

        Queue::assertPushedTimes(DeleteProfilePictureJob::class, 1);
        Queue::assertPushed(DeleteProfilePictureJob::class, static fn (DeleteProfilePictureJob $job): bool => $job->storedPath === self::PICTURE);
    }

    /**
     * @param  Closure(UserModel): mixed  $letGo
     */
    #[DataProvider('ways')]
    public function test_a_picture_outside_its_folders_is_released_as_a_shared_one(Closure $letGo): void
    {
        Queue::fake([DeleteProfilePictureJob::class]);
        $releaser = Mockery::spy(MediaFileReleaserInterface::class);
        $this->app->instance(MediaFileReleaserInterface::class, $releaser);
        $paths = ['events/2026/11/shared.jpg', 'users/../events/2026/11/shared.jpg'];

        foreach ($paths as $path) {
            $letGo(self::userWith($path));
            $releaser->shouldHaveReceived('release')->with($path)->once();
        }

        Queue::assertNotPushed(DeleteProfilePictureJob::class);
    }

    /**
     * @return iterable<string, array{Closure(UserModel): mixed}>
     */
    public static function ways(): iterable
    {
        yield 'anonymized' => [static fn (UserModel $user): mixed => app(UserServiceInterface::class)->anonymize((string) $user->id)];
        yield 'deleted for good' => [static fn (UserModel $user): mixed => $user->forceDelete()];
        yield 'taken away' => [static fn (UserModel $user): bool => $user->update(['avatar_public_id' => null])];
        yield 'replaced from the profile' => [static fn (UserModel $user): mixed => app(AuthServiceInterface::class)->updateProfile(
            (string) $user->id,
            new UpdateUserDTO($user->name, $user->display_name, $user->email, 'users/0193/new.jpg'),
        )];
        yield 'only the picture, from the profile' => [static fn (UserModel $user): mixed => app(AuthServiceInterface::class)->updateAvatar((string) $user->id, 'users/0193/new.jpg')];
    }

    public function test_replacing_it_from_the_panel_deletes_the_previous_one(): void
    {
        Storage::fake('images');
        Storage::disk('images')->put(self::PICTURE, 'image');
        Filament::setCurrentPanel('admin');
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = self::userWith(self::PICTURE);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            // A list with the new file alone, as the field leaves it once the picture it had is taken off
            ->fillForm(['avatar_public_id' => [UploadedFile::fake()->image('new.jpg')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $new = (string) $user->refresh()->avatar_public_id;
        $this->assertNotSame(self::PICTURE, $new);
        Storage::disk('images')->assertExists($new);
        Storage::disk('images')->assertMissing(self::PICTURE);
    }

    /**
     * @param  Closure(): mixed  $account
     */
    #[DataProvider('accountsUsingIt')]
    public function test_a_picture_an_account_uses_again_is_kept(Closure $account): void
    {
        Storage::fake('images');
        Storage::disk('images')->put(self::PICTURE, 'image');
        $account();

        // A retry hours later, or by hand after days
        DeleteProfilePictureJob::dispatchSync(self::PICTURE);

        Storage::disk('images')->assertExists(self::PICTURE);
    }

    /**
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function accountsUsingIt(): iterable
    {
        yield 'active' => [static fn (): UserModel => self::userWith(self::PICTURE)];
        yield 'deactivated' => [static fn (): ?bool => self::userWith(self::PICTURE)->delete()];
        yield 'a bot' => [static fn (): bool => self::userWith(self::PICTURE)->forceFill(['bot_key' => 'forum.master'])->saveQuietly()];
    }

    public function test_a_picture_given_back_to_an_anonymized_account_goes_all_the_same(): void
    {
        Storage::fake('images');
        Storage::disk('images')->put(self::PICTURE, 'image');
        self::userWith(self::PICTURE)->forceFill(['anonymized_at' => now(), 'deleted_at' => now()])->saveQuietly();

        DeleteProfilePictureJob::dispatchSync(self::PICTURE);

        Storage::disk('images')->assertMissing(self::PICTURE);
    }

    public function test_a_picture_whose_use_cannot_be_checked_is_not_deleted(): void
    {
        Storage::fake('images');
        Storage::disk('images')->put(self::PICTURE, 'image');
        $ids = Mockery::mock(MediaFileIdResolverInterface::class);
        $ids->shouldReceive('fromStoredPath')->andThrow(new RuntimeException('database down: '.self::PICTURE));
        $this->app->instance(MediaFileIdResolverInterface::class, $ids);

        try {
            DeleteProfilePictureJob::dispatchSync(self::PICTURE);
            $this->fail('It must be tried again.');
        } catch (ProfilePictureNotDeletedException $exception) {
            $this->assertStringNotContainsString(self::PICTURE, $exception->getMessage());
        }

        Storage::disk('images')->assertExists(self::PICTURE);
    }

    public function test_the_worker_tries_for_hours_and_then_the_administration_can_see_it(): void
    {
        config(['queue.default' => 'database']);
        $this->clearSystemErrors();
        $this->storeAnswers(false);
        $log = Log::spy();
        self::userWith(self::PICTURE)->update(['avatar_public_id' => null]);

        foreach ([0, 60, 600, 3600, 21600] as $try => $wait) {
            $this->assertDatabaseCount('failed_jobs', 0);
            $this->travel($wait)->seconds();
            $this->work();
            $this->assertSame($try + 1, $this->tries, 'Tried once more, whatever limit the worker has of its own.');
        }

        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringContainsString('DeleteProfilePictureJob', (string) $failed->payload);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%DeleteProfilePictureJob%')->count());
        $errors = array_values(array_filter($this->recordedSystemErrors(), static fn (array $row): bool => $row['exception_class'] === ProfilePictureNotDeletedException::class));
        $this->assertCount(1, $errors);
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'still published')
            && $context === ['path' => self::PICTURE])->once();
    }

    #[DataProvider('failingStores')]
    public function test_a_failure_stops_nothing_else_that_waits_for_the_commit(bool $builds): void
    {
        // With the sync queue the job fails in the request itself
        if ($builds) {
            $this->storeAnswers(false);
        } else {
            config(['filesystems.disks.images' => ['driver' => 'nobody-has-it']]);
            Storage::forgetDisk('images');
        }
        $log = Log::spy();

        $this->assertAnonymizingGoesOn();

        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'could not be deleted')
            && $context === ['path' => self::PICTURE])->once();
        // It ran: nobody should be sent to look at the queue
        $log->shouldNotHaveReceived('error', [Mockery::on(static fn (mixed $message): bool => is_string($message) && str_contains($message, 'could not be queued')), Mockery::any()]);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function failingStores(): iterable
    {
        yield 'it refuses' => [true];
        yield 'it cannot be built' => [false];
    }

    public function test_a_queue_that_refuses_the_job_is_told_and_stops_nothing_either(): void
    {
        $this->clearSystemErrors();
        Queue::extend('refusing', static fn (): ConnectorInterface => new class implements ConnectorInterface
        {
            /** @param  array<string, mixed>  $config */
            public function connect(array $config): never
            {
                throw new LogicException('queue down');
            }
        });
        config(['queue.connections.refusing' => ['driver' => 'refusing'], 'queue.default' => 'refusing']);
        $log = Log::spy();

        $this->assertAnonymizingGoesOn();

        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'could not be queued')
            && $context === ['path' => self::PICTURE, 'exception' => LogicException::class])->once();
        $this->assertContains(LogicException::class, array_column($this->recordedSystemErrors(), 'exception_class'));
    }

    private function assertAnonymizingGoesOn(): void
    {
        $user = self::userWith(self::PICTURE);
        $ran = false;

        DB::transaction(static function () use ($user, &$ran): void {
            app(UserServiceInterface::class)->anonymize((string) $user->id);
            DB::afterCommit(static function () use (&$ran): void {
                $ran = true;
            });
        });

        $this->assertTrue($ran);
        $this->assertNotNull($user->refresh()->anonymized_at);
    }

    private function work(): void
    {
        // The worker stops above its memory limit, which a long run of the suite may already use
        $this->artisanCommand('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096])->run();
    }

    private static function userWith(string $path): UserModel
    {
        return UserModel::factory()->create(['avatar_public_id' => $path]);
    }

    private function storeAnswers(bool $answer): void
    {
        $disk = Mockery::mock(Storage::fake('images'))->makePartial();
        $disk->shouldReceive('delete')->andReturnUsing(function () use ($answer): bool {
            $this->tries++;

            return $answer;
        });
        Storage::set('images', $disk);
    }
}
