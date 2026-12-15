<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Media;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Media\DTOs\MediaAssetDTO;
use App\Application\Media\Services\MediaCatalogInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaOriginalsInterface;
use App\Domain\Media\ValueObjects\MediaFileId;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Sleep;
use Tests\Support\Images\ImageFixtures;
use Tests\Support\Images\MetadataImageFixtures;
use Tests\Support\Media\InMemoryMediaCatalog;
use Tests\Support\Media\InMemoryMediaOriginals;
use Tests\TestCase;

final class MediaStripMetadataCommandTest extends TestCase
{
    private InMemoryMediaCatalog $catalog;

    private InMemoryMediaOriginals $originals;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->catalog = new InMemoryMediaCatalog;
        $this->originals = new InMemoryMediaOriginals($this->catalog);
        $this->app->instance(MediaCatalogInterface::class, $this->catalog);
        $this->app->instance(MediaOriginalsInterface::class, $this->originals);
    }

    public function test_without_apply_it_only_reports_how_many_files_and_where(): void
    {
        $this->seedSite();

        $this->artisanCommand('media:strip-metadata')
            ->expectsOutputToContain('Report only')
            ->expectsTable(['Folder', 'Files with metadata'], [['avatars', '1'], ['events', '2']])
            ->expectsOutputToContain('Checked: 4')
            ->expectsOutputToContain('With metadata: 3')
            ->expectsOutputToContain('Cleaned: 0')
            ->expectsOutputToContain('Nothing to remove: 1')
            ->expectsOutputToContain('Failed: 0')
            ->doesntExpectOutputToContain('photo-with-gps')
            ->assertSuccessful();

        $this->assertSame([], $this->originals->writes);
    }

    public function test_with_apply_it_overwrites_only_the_files_with_metadata_at_the_same_path(): void
    {
        $this->seedSite();

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('Cleaned: 3')
            ->expectsOutputToContain('Nothing to remove: 1')
            ->expectsOutputToContain('Failed: 0')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ['events/2026/11/photo-with-gps', 'events/2026/11/turned-photo', 'avatars/2026/11/avatar'],
            $this->originals->writes,
        );
        $this->assertSame(MetadataImageFixtures::jpeg(metadata: false), $this->originals->files['events/2026/11/photo-with-gps']);
        $this->assertSame(MetadataImageFixtures::png(metadata: false), $this->originals->files['avatars/2026/11/avatar']);
        $this->assertStringNotContainsString(MetadataImageFixtures::CAMERA_MAKE, $this->originals->files['events/2026/11/turned-photo']);
    }

    public function test_types_without_metadata_to_remove_are_not_even_downloaded(): void
    {
        $this->asset('logos/brand', 'svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $this->asset('logos/icon', 'ico', "\x00\x00\x01\x00");
        $this->asset('gallery/animation', 'gif', ImageFixtures::gif(2));

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('Checked: 0')
            ->assertSuccessful();

        $this->assertSame([], $this->originals->reads);
    }

    public function test_it_resumes_without_checking_again_what_it_already_checked(): void
    {
        $this->seedSite();

        $this->artisanCommand('media:strip-metadata', ['--apply' => true, '--limit' => 2])
            ->expectsOutputToContain('Checked: 2')
            ->expectsOutputToContain('Left for a later run: 2')
            ->assertSuccessful();
        $this->assertSame(['avatars/2026/11/avatar', 'events/2026/11/photo-with-gps'], $this->originals->takeReads());

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('Checked: 2')
            ->expectsOutputToContain('Skipped, checked before: 2')
            ->assertSuccessful();
        $this->assertSame(['events/2026/11/plain', 'events/2026/11/turned-photo'], $this->originals->takeReads());
        $this->assertCount(3, $this->originals->writes);

        // Everything checked: a third run reads nothing
        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('Checked: 0')
            ->assertSuccessful();
        $this->assertSame([], $this->originals->reads);
    }

    public function test_recheck_reads_every_file_again(): void
    {
        $this->seedSite();
        Artisan::call('media:strip-metadata', ['--apply' => true]);
        $this->originals->takeReads();

        $this->artisanCommand('media:strip-metadata', ['--recheck' => true])
            ->expectsOutputToContain('Checked: 4')
            ->expectsOutputToContain('With metadata: 0')
            ->assertSuccessful();
    }

    public function test_a_file_that_changed_since_it_was_checked_is_checked_again(): void
    {
        $this->asset('events/2026/11/plain', 'jpg', MetadataImageFixtures::jpeg(metadata: false));
        Artisan::call('media:strip-metadata');

        // Replaced in place by somebody else: another size
        $this->asset('events/2026/11/plain', 'jpg', MetadataImageFixtures::jpeg());

        $this->artisanCommand('media:strip-metadata')
            ->expectsOutputToContain('Checked: 1')
            ->expectsOutputToContain('With metadata: 1')
            ->assertSuccessful();
    }

    public function test_a_report_does_not_mark_files_with_metadata_as_done(): void
    {
        $this->seedSite();
        Artisan::call('media:strip-metadata');
        $this->originals->takeReads();

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('Checked: 3')
            ->expectsOutputToContain('Skipped, checked before: 1')
            ->expectsOutputToContain('Cleaned: 3')
            ->assertSuccessful();
    }

    public function test_folder_limits_the_run_to_one_folder(): void
    {
        $this->seedSite();

        $this->artisanCommand('media:strip-metadata', ['--apply' => true, '--folder' => '/avatars/'])
            ->expectsOutputToContain('Checked: 1')
            ->expectsOutputToContain('Cleaned: 1')
            ->assertSuccessful();

        $this->assertSame(['avatars/2026/11/avatar'], $this->originals->writes);
    }

    public function test_a_failing_download_is_tried_again_after_a_pause(): void
    {
        $this->asset('events/2026/11/photo', 'jpg', MetadataImageFixtures::jpeg());
        $this->originals->failingReads['events/2026/11/photo'] = 2;

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('Cleaned: 1')
            ->expectsOutputToContain('Failed: 0')
            ->assertSuccessful();

        Sleep::assertSlept(static fn ($duration): bool => $duration->totalSeconds >= 2, 2);
    }

    public function test_a_file_that_keeps_failing_is_counted_and_tried_again_on_the_next_run(): void
    {
        $this->asset('events/2026/11/photo', 'jpg', MetadataImageFixtures::jpeg());
        $this->originals->failingWrites['events/2026/11/photo'] = 3;

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('Cleaned: 0')
            ->expectsOutputToContain('Failed: 1')
            ->assertFailed();
        $this->assertSame(MetadataImageFixtures::jpeg(), $this->originals->files['events/2026/11/photo']);

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('Cleaned: 1')
            ->assertSuccessful();
    }

    public function test_an_unreadable_image_is_counted_as_failed_and_left_alone(): void
    {
        $this->asset('events/2026/11/broken', 'jpg', substr(MetadataImageFixtures::jpeg(), 0, 60));

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('Failed: 1')
            ->assertFailed();

        $this->assertSame([], $this->originals->writes);
    }

    public function test_it_refuses_to_run_while_impersonating(): void
    {
        $this->seedSite();
        $impersonation = $this->createStub(ImpersonationContextInterface::class);
        $impersonation->method('isActive')->willReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $impersonation);

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('impersonation')
            ->assertFailed();

        $this->assertSame([], $this->originals->reads);
        $this->assertSame([], $this->originals->writes);
    }

    public function test_it_refuses_to_run_without_a_prefix(): void
    {
        $this->seedSite();
        config(['filesystems.disks.images.prefix' => '']);
        $this->app->forgetInstance(MediaFileIdResolverInterface::class);

        $this->artisanCommand('media:strip-metadata', ['--apply' => true])
            ->expectsOutputToContain('prefix')
            ->assertFailed();

        $this->assertSame([], $this->originals->reads);
    }

    public function test_it_fails_when_the_listing_cannot_be_read(): void
    {
        $this->catalog->unavailable = true;

        $this->artisanCommand('media:strip-metadata')
            ->expectsOutputToContain('could not be read')
            ->assertFailed();
    }

    public function test_a_limit_must_be_a_positive_number(): void
    {
        $this->artisanCommand('media:strip-metadata', ['--limit' => 'many'])
            ->expectsOutputToContain('--limit')
            ->assertFailed();
    }

    private function seedSite(): void
    {
        $this->asset('events/2026/11/photo-with-gps', 'jpg', MetadataImageFixtures::jpeg());
        $this->asset('events/2026/11/turned-photo', 'jpg', MetadataImageFixtures::jpeg(orientation: 6));
        $this->asset('events/2026/11/plain', 'jpg', MetadataImageFixtures::jpeg(metadata: false));
        $this->asset('avatars/2026/11/avatar', 'png', MetadataImageFixtures::png());
    }

    private function asset(string $id, string $format, string $contents): void
    {
        $this->catalog->assets[$id] = new MediaAssetDTO(
            id: new MediaFileId($id),
            resourceType: 'image',
            format: $format,
            bytes: strlen($contents),
            width: 60,
            height: 30,
            uploadedAt: new DateTimeImmutable('2026-11-01 10:00:00', new DateTimeZone('UTC')),
        );
        $this->originals->files[$id] = $contents;
    }
}
