<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Media;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Media\DTOs\MediaAssetDTO;
use App\Domain\Media\Exceptions\MediaCatalogUnavailableException;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Infrastructure\Media\Cloudinary\CloudinaryMediaOriginals;
use App\Infrastructure\Media\Services\CloudinaryMediaFileIdResolver;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\Images\MetadataImageFixtures;
use Tests\TestCase;

final class CloudinaryMediaOriginalsTest extends TestCase
{
    public function test_read_downloads_the_original_of_the_prefixed_public_id_without_transformations(): void
    {
        Http::fake(['res.cloudinary.com/*' => Http::response('original bytes')]);

        $this->assertSame('original bytes', $this->originals()->read($this->asset()));

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://res.cloudinary.com/test-cloud/image/upload/v1/guildforge/events/2026/11/photo'));
    }

    public function test_read_downloads_the_versioned_url_the_listing_gave(): void
    {
        $url = 'https://res.cloudinary.com/test-cloud/image/upload/v1765800000/guildforge/events/2026/11/photo.jpg';
        Http::fake([$url => Http::response('original bytes')]);

        $this->assertSame('original bytes', $this->originals()->read($this->asset($url)));

        Http::assertSent(static fn (Request $request): bool => $request->url() === $url);
    }

    public function test_a_missing_file_is_a_refusal_that_retrying_will_not_change(): void
    {
        Http::fake(['res.cloudinary.com/*' => Http::response('', 404)]);

        try {
            $this->originals()->read($this->asset());
            $this->fail('A missing file must be refused');
        } catch (MediaCatalogUnavailableException $e) {
            $this->assertTrue($e->isPermanent());
        }
    }

    public function test_a_server_error_or_a_rate_limit_may_pass(): void
    {
        foreach ([429, 503] as $status) {
            Http::fake(['res.cloudinary.com/*' => Http::response('', $status)]);

            try {
                $this->originals()->read($this->asset());
                $this->fail('A failed download must throw');
            } catch (MediaCatalogUnavailableException $e) {
                $this->assertFalse($e->isPermanent(), "status {$status}");
            }
        }
    }

    public function test_the_store_is_named_by_its_cloud(): void
    {
        $this->assertSame('test-cloud', $this->originals()->storeName());
    }

    public function test_an_empty_download_is_not_an_image(): void
    {
        Http::fake(['res.cloudinary.com/*' => Http::response('')]);

        $this->expectException(MediaCatalogUnavailableException::class);

        $this->originals()->read($this->asset());
    }

    public function test_overwrite_uploads_to_the_same_public_id_and_drops_cached_copies(): void
    {
        $contents = MetadataImageFixtures::jpeg(metadata: false);
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->once())->method('upload')->with(
            'data:image/jpeg;base64,'.base64_encode($contents),
            [
                'public_id' => 'guildforge/events/2026/11/photo',
                'resource_type' => 'image',
                'type' => 'upload',
                'overwrite' => true,
                'invalidate' => true,
                'asset_folder' => 'guildforge/events/2026/11',
            ],
        )->willReturn(new ApiResponse([
            'public_id' => 'guildforge/events/2026/11/photo',
            'format' => 'jpg',
            'bytes' => strlen($contents),
            'width' => 60,
            'height' => 30,
            'created_at' => '2026-12-15T12:00:00Z',
        ], []));

        $stored = $this->originals($upload)->overwrite($this->asset(), $contents);

        $this->assertInstanceOf(MediaAssetDTO::class, $stored);
        $this->assertSame('events/2026/11/photo', $stored->id->value);
        $this->assertSame(strlen($contents), $stored->bytes);
        $this->assertSame('2026-12-15T12:00:00+00:00', $stored->uploadedAt->format(DATE_ATOM));
    }

    public function test_an_answer_without_size_or_date_gives_no_description(): void
    {
        $upload = $this->createStub(UploadApi::class);
        $upload->method('upload')->willReturn(new ApiResponse(['public_id' => 'guildforge/events/2026/11/photo'], []));

        $this->assertNull($this->originals($upload)->overwrite($this->asset(), 'bytes'));
    }

    public function test_an_upload_error_is_reported_as_an_unavailable_store(): void
    {
        $upload = $this->createStub(UploadApi::class);
        $upload->method('upload')->willThrowException(new RuntimeException('rate limited'));

        $this->expectException(MediaCatalogUnavailableException::class);

        $this->originals($upload)->overwrite($this->asset(), 'bytes');
    }

    public function test_overwrite_is_refused_while_impersonating(): void
    {
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');

        $this->expectException(MediaCatalogUnavailableException::class);

        $this->originals($upload, impersonating: true)->overwrite($this->asset(), 'bytes');
    }

    public function test_nothing_is_read_or_written_without_a_prefix(): void
    {
        Http::fake();
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('upload');
        $originals = $this->originals($upload, prefix: '');

        foreach ([static fn () => $originals->read(self::asset()), static fn () => $originals->overwrite(self::asset(), 'bytes')] as $call) {
            try {
                $call();
                $this->fail('An unscoped call must be refused');
            } catch (MediaCatalogUnavailableException) {
                // expected
            }
        }

        Http::assertNothingSent();
    }

    public function test_a_client_that_cannot_be_built_makes_the_store_unavailable(): void
    {
        $originals = new CloudinaryMediaOriginals(
            static fn (): Cloudinary => throw new RuntimeException('missing settings'),
            new CloudinaryMediaFileIdResolver('guildforge'),
            $this->impersonation(false),
            $this->app->make(Factory::class),
        );

        $this->expectException(MediaCatalogUnavailableException::class);

        $originals->read($this->asset());
    }

    private function originals(?UploadApi $upload = null, bool $impersonating = false, string $prefix = 'guildforge'): CloudinaryMediaOriginals
    {
        // A real client builds the delivery URLs; only the upload API is replaced
        $cloudinary = new class('cloudinary://key:secret@test-cloud', $upload ?? $this->createStub(UploadApi::class)) extends Cloudinary
        {
            public function __construct(string $url, private readonly UploadApi $upload)
            {
                parent::__construct($url);
            }

            public function uploadApi(): UploadApi
            {
                return $this->upload;
            }
        };

        return new CloudinaryMediaOriginals(
            static fn (): Cloudinary => $cloudinary,
            new CloudinaryMediaFileIdResolver($prefix),
            $this->impersonation($impersonating),
            $this->app->make(Factory::class),
        );
    }

    private function impersonation(bool $active): ImpersonationContextInterface
    {
        $impersonation = $this->createStub(ImpersonationContextInterface::class);
        $impersonation->method('isActive')->willReturn($active);

        return $impersonation;
    }

    private static function asset(?string $deliveryUrl = null): MediaAssetDTO
    {
        return new MediaAssetDTO(
            id: new MediaFileId('events/2026/11/photo'),
            resourceType: 'image',
            format: 'jpg',
            bytes: 1000,
            width: 60,
            height: 30,
            uploadedAt: new DateTimeImmutable('2026-11-01 10:00:00', new DateTimeZone('UTC')),
            deliveryUrl: $deliveryUrl,
        );
    }
}
