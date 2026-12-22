<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Application\DTOs\UpdateUserDTO;
use App\Application\Media\Services\MediaFileReleaserInterface;
use App\Application\Services\AuthServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Infrastructure\Media\Jobs\DeleteProfilePictureJob;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * A profile picture nobody uses any more goes for certain (core#1092): in a queued job tried again while
 * the store fails, whatever way the account let go of it.
 */
final class ProfilePictureReleaseTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PICTURE = 'users/0193/0193aaaa.jpg';

    /**
     * @param  Closure(UserModel): mixed  $letGo
     */
    #[DataProvider('ways')]
    public function test_every_way_of_letting_go_queues_the_deletion_after_the_commit(Closure $letGo): void
    {
        Queue::fake([DeleteProfilePictureJob::class]);
        $user = $this->userWith(self::PICTURE);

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
            $letGo($this->userWith($path));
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
        $user = $this->userWith(self::PICTURE);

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

    public function test_a_store_that_fails_is_tried_again_and_then_told(): void
    {
        $this->storeAnswers(false);
        $job = new DeleteProfilePictureJob(self::PICTURE);

        try {
            $job->handle();
            $this->fail('An answer of false must not pass for a deletion.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString(self::PICTURE, $exception->getMessage());
        }
        $this->assertCount($job->tries - 1, $job->backoff());

        $log = Log::spy();
        $job->failed();
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'still published')
            && $context === ['path' => self::PICTURE])->once();
    }

    public function test_the_queue_keeps_it_for_later(): void
    {
        config(['queue.default' => 'database']);
        $this->storeAnswers(false);
        $this->userWith(self::PICTURE)->update(['avatar_public_id' => null]);

        // The worker stops above its memory limit, which a long run of the suite may already use
        $this->artisanCommand('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096])->run();

        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%DeleteProfilePictureJob%')->where('attempts', 1)->count(), 'The worker\'s own limit does not cut its tries.');
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_a_failure_stops_nothing_else_that_waits_for_the_commit(): void
    {
        // With the sync queue the job fails in the request itself
        $this->storeAnswers(false);
        $log = Log::spy();
        $user = $this->userWith(self::PICTURE);
        $ran = false;

        DB::transaction(static function () use ($user, &$ran): void {
            app(UserServiceInterface::class)->anonymize((string) $user->id);
            DB::afterCommit(static function () use (&$ran): void {
                $ran = true;
            });
        });

        $this->assertTrue($ran);
        $this->assertNotNull($user->refresh()->anonymized_at);
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'could not be queued')
            && $context === ['path' => self::PICTURE, 'exception' => RuntimeException::class])->once();
    }

    private function userWith(string $path): UserModel
    {
        return UserModel::factory()->create(['avatar_public_id' => $path]);
    }

    private function storeAnswers(bool $answer): void
    {
        $disk = Mockery::mock(Storage::fake('images'))->makePartial();
        $disk->shouldReceive('delete')->andReturn($answer);
        Storage::set('images', $disk);
    }
}
