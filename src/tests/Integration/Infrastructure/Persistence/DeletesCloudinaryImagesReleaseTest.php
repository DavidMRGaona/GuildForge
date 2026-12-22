<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Persistence;

use App\Application\Media\Services\MediaCatalogInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\Services\AuthServiceInterface;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaDeletionModel;
use App\Infrastructure\Media\Services\CloudinaryMediaFileIdResolver;
use App\Infrastructure\Persistence\Eloquent\Concerns\DeletesCloudinaryImages;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Media\FakeMediaSource;
use Tests\Support\Media\InMemoryMediaCatalog;
use Tests\TestCase;

/**
 * A record that lets go of an image releases it after the save: deleted only when nobody else uses it.
 */
final class DeletesCloudinaryImagesReleaseTest extends TestCase
{
    use LazilyRefreshDatabase;

    private InMemoryMediaCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(MediaFileIdResolverInterface::class, new CloudinaryMediaFileIdResolver('site'));
        $this->catalog = new InMemoryMediaCatalog;
        $this->app->instance(MediaCatalogInterface::class, $this->catalog);
    }

    public function test_changing_an_event_image_used_by_an_article_keeps_it(): void
    {
        $this->catalog->add('events/2026/11/shared');
        $event = EventModel::factory()->create(['image_public_id' => 'events/2026/11/shared.jpg']);
        ArticleModel::factory()->create(['featured_image_public_id' => 'events/2026/11/shared.jpg']);

        $event->update(['image_public_id' => null]);

        $this->assertArrayHasKey('events/2026/11/shared', $this->catalog->assets);
        $this->assertSame(0, MediaDeletionModel::query()->count());
    }

    public function test_changing_an_unused_event_image_releases_it_after_save(): void
    {
        $this->catalog->add('events/2026/11/old');
        $this->catalog->add('events/2026/11/new');
        $event = EventModel::factory()->create(['image_public_id' => 'events/2026/11/old.jpg']);

        $event->update(['image_public_id' => 'events/2026/11/new.jpg']);

        $this->assertArrayNotHasKey('events/2026/11/old', $this->catalog->assets);
        $this->assertArrayHasKey('events/2026/11/new', $this->catalog->assets);
        $this->assertSame('automatic', MediaDeletionModel::query()->sole()->kind->value);
    }

    public function test_deleting_an_event_releases_its_image(): void
    {
        $this->catalog->add('events/2026/11/a');
        $event = EventModel::factory()->create(['image_public_id' => 'events/2026/11/a.jpg']);

        $event->delete();

        $this->assertArrayNotHasKey('events/2026/11/a', $this->catalog->assets);
    }

    public function test_deleting_an_event_keeps_an_image_an_article_uses(): void
    {
        $this->catalog->add('events/2026/11/a');
        $event = EventModel::factory()->create(['image_public_id' => 'events/2026/11/a.jpg']);
        ArticleModel::factory()->create(['featured_image_public_id' => 'events/2026/11/a.jpg']);

        $event->delete();

        $this->assertArrayHasKey('events/2026/11/a', $this->catalog->assets);
    }

    public function test_a_failed_save_releases_nothing(): void
    {
        $this->catalog->add('events/2026/11/a');
        $event = EventModel::factory()->create(['image_public_id' => 'events/2026/11/a.jpg']);

        try {
            DB::transaction(static function () use ($event): void {
                $event->update(['image_public_id' => null]);

                throw new RuntimeException('save failed');
            });
        } catch (RuntimeException) {
            // Expected
        }

        $this->assertArrayHasKey('events/2026/11/a', $this->catalog->assets);
    }

    public function test_a_source_that_throws_keeps_the_image(): void
    {
        $this->catalog->add('events/2026/11/a');
        $event = EventModel::factory()->create(['image_public_id' => 'events/2026/11/a.jpg']);
        // A source that cannot say whether it uses the file (its database is down, say)
        $this->registerSource('test.media.release.failing', new class extends FakeMediaSource
        {
            public function usesFile(MediaFileId $file): bool
            {
                throw new RuntimeException('database down');
            }
        });

        $event->update(['image_public_id' => null]);

        $this->assertArrayHasKey('events/2026/11/a', $this->catalog->assets);
    }

    public function test_two_fields_with_the_same_file_release_once_without_error(): void
    {
        Schema::create('two_image_records', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('first_image')->nullable();
            $table->string('second_image')->nullable();
        });
        $this->catalog->add('events/2026/11/a');
        $record = TwoImageRecord::query()->create(['first_image' => 'events/2026/11/a.jpg', 'second_image' => 'events/2026/11/a.jpg']);

        $record->delete();

        $this->assertArrayNotHasKey('events/2026/11/a', $this->catalog->assets);
        $this->assertSame(['deleted', 'missing'], MediaDeletionModel::query()->orderBy('outcome')->pluck('outcome')->all());
    }

    public function test_an_avatar_path_outside_the_avatar_folders_is_only_released(): void
    {
        // A forged avatar pointing at an event image: replacing it must not delete the shared file at once
        Storage::fake('images');
        Storage::disk('images')->put('events/2026/11/shared.jpg', 'x');
        $this->catalog->add('events/2026/11/shared');
        EventModel::factory()->create(['image_public_id' => 'events/2026/11/shared.jpg']);
        $user = UserModel::factory()->create(['avatar_public_id' => 'events/2026/11/shared.jpg']);

        $user->update(['avatar_public_id' => null]);

        Storage::disk('images')->assertExists('events/2026/11/shared.jpg');
        $this->assertArrayHasKey('events/2026/11/shared', $this->catalog->assets);
    }

    public function test_a_deactivated_account_keeps_its_avatar_until_it_is_deleted_for_good(): void
    {
        Storage::fake('images');
        Storage::disk('images')->put('avatars/a.jpg', 'x');
        $user = UserModel::factory()->create(['avatar_public_id' => 'avatars/a.jpg']);

        $user->delete();
        Storage::disk('images')->assertExists('avatars/a.jpg');

        $user->restore();
        $this->assertSame('avatars/a.jpg', $user->refresh()->avatar_public_id);
        Storage::disk('images')->assertExists('avatars/a.jpg');

        $user->delete();
        $user->forceDelete();
        Storage::disk('images')->assertMissing('avatars/a.jpg');
    }

    /**
     * @param  Closure(UserModel): mixed  $change
     */
    #[DataProvider('changesLettingGoOfTheAvatar')]
    public function test_an_avatar_goes_only_once_the_change_is_committed(Closure $change): void
    {
        Storage::fake('images');
        Storage::disk('images')->put('avatars/a.jpg', 'x');
        $user = UserModel::factory()->create(['avatar_public_id' => 'avatars/a.jpg']);

        try {
            DB::transaction(static function () use ($change, $user): void {
                $change($user);

                throw new RuntimeException('undone');
            });
        } catch (RuntimeException) {
            // Expected
        }
        Storage::disk('images')->assertExists('avatars/a.jpg');

        DB::transaction(static function () use ($change, $user): void {
            $change(UserModel::query()->findOrFail($user->id));
            Storage::disk('images')->assertExists('avatars/a.jpg');
        });
        Storage::disk('images')->assertMissing('avatars/a.jpg');
    }

    /**
     * @return iterable<string, array{Closure(UserModel): mixed}>
     */
    public static function changesLettingGoOfTheAvatar(): iterable
    {
        yield 'deleted for good' => [static fn (UserModel $user): mixed => $user->forceDelete()];
        yield 'replaced' => [static fn (UserModel $user): bool => $user->update(['avatar_public_id' => 'avatars/b.jpg'])];
        yield 'replaced from the profile' => [static fn (UserModel $user): mixed => app(AuthServiceInterface::class)->updateAvatar((string) $user->id, 'avatars/b.jpg')];
    }

    public function test_a_soft_deleted_record_keeps_a_shared_image_until_it_is_deleted_for_good(): void
    {
        Schema::create('soft_deleted_image_records', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('image')->nullable();
            $table->softDeletes();
        });
        $this->catalog->add('events/2026/11/a');
        $record = SoftDeletedImageRecord::query()->create(['image' => 'events/2026/11/a.jpg']);

        $record->delete();
        $this->assertArrayHasKey('events/2026/11/a', $this->catalog->assets);

        $record->forceDelete();
        $this->assertArrayNotHasKey('events/2026/11/a', $this->catalog->assets);
    }

    public function test_an_avatar_is_deleted_without_waiting_for_the_library(): void
    {
        Storage::fake('images');
        Storage::disk('images')->put('avatars/a.jpg', 'x');
        $user = UserModel::factory()->create(['avatar_public_id' => 'avatars/a.jpg']);

        $user->update(['avatar_public_id' => null]);

        Storage::disk('images')->assertMissing('avatars/a.jpg');
        $this->assertSame(0, MediaDeletionModel::query()->count());
    }

    private function registerSource(string $alias, FakeMediaSource $source): void
    {
        $this->app->instance($alias, $source);
        /** @var class-string $alias */
        $this->app->make(MediaSourceRegistryInterface::class)->register($alias);
    }
}

/**
 * A record with two image fields, which may hold the same file.
 */
final class TwoImageRecord extends Model
{
    use DeletesCloudinaryImages;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'two_image_records';

    protected $guarded = [];

    /** @var list<string> */
    protected array $cloudinaryImageFields = ['first_image', 'second_image'];
}

/**
 * A record that can be restored after deleting it.
 */
final class SoftDeletedImageRecord extends Model
{
    use DeletesCloudinaryImages;
    use HasUuids;
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'soft_deleted_image_records';

    protected $guarded = [];

    /** @var list<string> */
    protected array $cloudinaryImageFields = ['image'];
}
