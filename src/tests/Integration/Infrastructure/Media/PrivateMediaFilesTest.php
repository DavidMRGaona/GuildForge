<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Media;

use App\Application\Media\Contracts\ReleasesMediaThroughCoreInterface;
use App\Application\Media\Contracts\ShowsMediaPreviews;
use App\Application\Media\Services\MediaCatalogInterface;
use App\Application\Media\Services\MediaDeletionServiceInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaIndexerInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Domain\Media\Enums\MediaDeliveryType;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Infrastructure\Media\Jobs\RefreshMediaUsagesJob;
use App\Infrastructure\Media\Jobs\ReleaseMediaFileJob;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaDeletionModel;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaFileModel;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaUsageModel;
use App\Infrastructure\Media\Services\CloudinaryMediaFileIdResolver;
use App\Infrastructure\Media\Services\MediaLibraryQueryInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Media\FakeMediaSource;
use Tests\Support\Media\InMemoryMediaCatalog;
use Tests\Support\Media\InMemoryMediaSource;
use Tests\Support\Media\MarksMediaSourcesSynced;
use Tests\TestCase;

/**
 * Files of the private store in the media library (core#1015): listed and kept like any other, asked for as
 * private ones (Cloudinary answers «not found» for a private file asked for as a public one, which would drop
 * it from the index while it still exists), never drawn, offered or named by address.
 */
final class PrivateMediaFilesTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;
    use MarksMediaSourcesSynced;

    private const string FILE = 'documents/0f8fad5b-d9cb-469f-a165-70867728950e';

    private InMemoryMediaCatalog $catalog;

    private MediaSourceRegistryInterface $registry;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-21 12:00:00');
        $this->app->instance(MediaFileIdResolverInterface::class, new CloudinaryMediaFileIdResolver('site'));
        $this->catalog = new InMemoryMediaCatalog;
        $this->app->instance(MediaCatalogInterface::class, $this->catalog);
        $this->registry = $this->app->make(MediaSourceRegistryInterface::class);
        $this->registry->clear();
    }

    public function test_a_sync_indexes_a_private_file_as_such_and_keeps_it(): void
    {
        $this->source();
        $this->catalog->addPrivate(self::FILE, bytes: 4096);

        $this->app->make(MediaIndexerInterface::class)->sync();
        $this->app->make(MediaIndexerInterface::class)->sync();

        $file = MediaFileModel::query()->sole();
        $this->assertSame(self::FILE, $file->file_id);
        $this->assertSame('raw', $file->resource_type);
        $this->assertSame(MediaDeliveryType::Private, $file->delivery_type);
        $this->assertSame(4096, $file->bytes);
    }

    public function test_a_used_private_file_missing_from_the_index_is_looked_up_as_private(): void
    {
        $this->source()->use(self::FILE, 'doc-1', title: 'Acta de la asamblea');
        $this->catalog->addPrivate(self::FILE);

        $this->app->call([new RefreshMediaUsagesJob('documents', 'doc-1'), 'handle']);

        $this->assertSame(MediaDeliveryType::Private, MediaFileModel::query()->sole()->delivery_type);
        $this->assertSame(self::FILE, MediaUsageModel::query()->sole()->file_id);
    }

    public function test_a_raw_path_the_private_store_never_gives_is_not_looked_up(): void
    {
        // A raw file of another origin: the rate-limited Admin API is not asked on every refresh
        $this->source()->use('documents/report.pdf', 'doc-3');

        $this->app->call([new RefreshMediaUsagesJob('documents', 'doc-3'), 'handle']);

        $this->assertSame([], $this->catalog->lookups);
        $this->assertSame(0, MediaFileModel::query()->count());
    }

    public function test_a_private_file_that_loses_its_last_usage_stays_indexed_while_it_exists(): void
    {
        $this->source();
        $this->catalog->addPrivate(self::FILE);
        $this->privateFile();
        MediaUsageModel::query()->create([
            'file_id' => self::FILE, 'source_type' => 'documents', 'record_id' => 'doc-1', 'role' => 'Fichero', 'title' => 'Acta',
        ]);

        // The record no longer names the file
        $this->app->call([new RefreshMediaUsagesJob('documents', 'doc-1'), 'handle']);

        $this->assertSame(0, MediaUsageModel::query()->count());
        $this->assertTrue(MediaFileModel::query()->where('file_id', self::FILE)->exists());
        $this->assertArrayHasKey(self::FILE, $this->catalog->assets);
    }

    public function test_deleting_an_unused_private_file_from_the_library_deletes_it_as_private(): void
    {
        config(['media.delete_enabled' => true]);
        $this->source();
        $this->catalog->addPrivate(self::FILE);
        $this->privateFile(uploadedAt: Carbon::now()->subMonth());

        $result = $this->app->make(MediaDeletionServiceInterface::class)
            ->delete([new MediaFileId(self::FILE)], $this->editorWithPermissions(['media.view_any', 'media.delete']));

        $this->assertSame(1, $result->deleted);
        $this->assertArrayNotHasKey(self::FILE, $this->catalog->assets);
        $row = MediaDeletionModel::query()->sole();
        $this->assertSame(MediaDeliveryType::Private, $row->delivery_type);
        $this->assertSame('deleted', $row->outcome);
        // The library never named it by its id
        $this->assertTrue($row->is_hidden);
    }

    public function test_a_private_file_released_before_it_was_indexed_is_deleted_as_private(): void
    {
        $this->source();
        $this->catalog->addPrivate(self::FILE);

        $this->app->call([new ReleaseMediaFileJob(self::FILE, 'raw', null, MediaDeliveryType::Private->value), 'handle']);

        $this->assertArrayNotHasKey(self::FILE, $this->catalog->assets);
        $row = MediaDeletionModel::query()->sole();
        $this->assertSame('deleted', $row->outcome);
        $this->assertSame(MediaDeliveryType::Private, $row->delivery_type);
        $this->assertTrue($row->is_hidden);
    }

    public function test_a_released_private_file_still_used_is_kept(): void
    {
        $this->source(usesFile: true);
        $this->catalog->addPrivate(self::FILE);

        $this->app->call([new ReleaseMediaFileJob(self::FILE, 'raw', null, MediaDeliveryType::Private->value), 'handle']);

        $this->assertArrayHasKey(self::FILE, $this->catalog->assets);
        $this->assertSame(0, MediaDeletionModel::query()->count());
    }

    public function test_a_private_file_is_concealed_and_never_offered_even_where_its_source_shows_previews(): void
    {
        // Shows its previews and lets the core release its files: its public images are offered for reuse
        $previewed = new class('documents', ['documents/']) extends FakeMediaSource implements ReleasesMediaThroughCoreInterface, ShowsMediaPreviews {};
        $this->registerAs('test.media.private.documents', $previewed);
        $this->markMediaSourcesSynced();
        $file = $this->privateFile(resourceType: 'image', format: 'jpg');
        $library = $this->app->make(MediaLibraryQueryInterface::class);

        $this->assertTrue($library->conceals($file));
        $this->assertSame(0, $library->applyReusable($library->query())->count());

        // A public image of the same source is shown and offered
        $public = $file->replicate()->forceFill(['file_id' => 'documents/photo', 'delivery_type' => MediaDeliveryType::Upload]);
        $public->save();
        $this->assertFalse($library->conceals($public));
        $this->assertSame(['documents/photo'], $library->applyReusable($library->query())->pluck('file_id')->all());
    }

    private function source(bool $usesFile = false): InMemoryMediaSource
    {
        $source = new InMemoryMediaSource('documents', ['documents/']);

        if ($usesFile) {
            // Another record still names the file
            $this->registerAs('test.media.private.other', new class('other', ['other/']) extends FakeMediaSource
            {
                public function usesFile(MediaFileId $file): bool
                {
                    return true;
                }
            });
        }
        $this->registerAs('test.media.private.documents', $source);

        return $source;
    }

    private function registerAs(string $alias, object $source): void
    {
        $this->app->instance($alias, $source);
        /** @var class-string $alias */
        $this->registry->register($alias);
    }

    private function privateFile(?Carbon $uploadedAt = null, string $resourceType = 'raw', ?string $format = null): MediaFileModel
    {
        return MediaFileModel::query()->create([
            'file_id' => self::FILE,
            'resource_type' => $resourceType,
            'delivery_type' => MediaDeliveryType::Private,
            'folder' => 'documents/',
            'format' => $format,
            'bytes' => 1000,
            'uploaded_at' => $uploadedAt ?? Carbon::now()->subDay(),
            'last_seen_at' => Carbon::now()->subDay(),
        ]);
    }
}
