<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Media;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\Media\Enums\MediaDeliveryType;
use App\Domain\Media\Enums\MediaDestroyOutcome;
use App\Domain\Media\Exceptions\MediaCatalogUnavailableException;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Infrastructure\Media\Cloudinary\CloudinaryMediaCatalog;
use App\Infrastructure\Media\Services\CloudinaryMediaFileIdResolver;
use Cloudinary\Api\Admin\AdminApi;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CloudinaryMediaCatalogTest extends TestCase
{
    public function test_lists_every_page_of_public_images_then_private_files(): void
    {
        $admin = $this->createMock(AdminApi::class);
        $calls = [];
        $admin->expects($this->exactly(5))->method('assets')->willReturnCallback(
            function (array $options) use (&$calls): ApiResponse {
                $calls[] = $options;

                if ($options['type'] !== 'upload') {
                    return $this->page(0, 0, null);
                }

                return match ($options['next_cursor'] ?? null) {
                    null => $this->page(500, 0, 'c1'),
                    'c1' => $this->page(500, 500, 'c2'),
                    default => $this->page(200, 1000, null),
                };
            },
        );

        $assets = $this->catalog(admin: $admin)->all();

        $this->assertCount(1200, $assets);
        $this->assertSame(
            [['upload', 'image'], ['upload', 'image'], ['upload', 'image'], ['private', 'raw'], ['private', 'image']],
            array_map(static fn (array $call): array => [$call['type'], $call['resource_type']], $calls),
        );
        $this->assertSame('events/a0', $assets[0]->id->value);
        $this->assertSame('UTC', $assets[0]->uploadedAt->getTimezone()->getName());
        $this->assertSame(10, $assets[0]->bytes);
    }

    public function test_assets_carry_their_versioned_delivery_url(): void
    {
        $admin = $this->createStub(AdminApi::class);
        $admin->method('assets')->willReturnCallback(fn (array $options): ApiResponse => $options['type'] !== 'upload' ? $this->page(0, 0, null) : new ApiResponse(['resources' => [[
            'public_id' => 'guildforge/events/b',
            'created_at' => '2026-01-01T00:00:00Z',
            'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1767225600/guildforge/events/b.jpg',
        ]]], []));

        $this->assertSame(
            'https://res.cloudinary.com/demo/image/upload/v1767225600/guildforge/events/b.jpg',
            $this->catalog(admin: $admin)->all()[0]->deliveryUrl,
        );
    }

    public function test_prefix_filter_has_trailing_slash(): void
    {
        $admin = $this->createMock(AdminApi::class);
        $admin->expects($this->exactly(3))->method('assets')
            ->with($this->callback(static fn (array $o): bool => $o['prefix'] === 'guildforge/' && $o['max_results'] === 500))
            ->willReturn($this->page(1, 0, null));

        $this->catalog(admin: $admin)->all();
    }

    public function test_assets_of_another_prefix_are_dropped(): void
    {
        $admin = $this->createStub(AdminApi::class);
        $admin->method('assets')->willReturnCallback(fn (array $options): ApiResponse => $options['type'] !== 'upload' ? $this->page(0, 0, null) : new ApiResponse(['resources' => [
            ['public_id' => 'guildforge-smoke/events/a', 'created_at' => '2026-01-01T00:00:00Z'],
            ['public_id' => 'guildforge/events/b', 'created_at' => '2026-01-01T00:00:00Z'],
        ]], []));

        $assets = $this->catalog(admin: $admin)->all();

        $this->assertCount(1, $assets);
        $this->assertSame('events/b', $assets[0]->id->value);
    }

    public function test_failure_on_a_later_page_throws_and_returns_nothing(): void
    {
        $admin = $this->createStub(AdminApi::class);
        $admin->method('assets')->willReturnCallback(
            fn (array $options): ApiResponse => isset($options['next_cursor'])
                ? throw new RuntimeException('boom')
                : $this->page(5, 0, 'c1'),
        );

        $this->expectException(MediaCatalogUnavailableException::class);

        $this->catalog(admin: $admin)->all();
    }

    public function test_a_repeated_cursor_throws_instead_of_looping(): void
    {
        $admin = $this->createMock(AdminApi::class);
        // c1 → c2 → c1 again: the listing would never end
        $admin->expects($this->exactly(3))->method('assets')->willReturnCallback(
            fn (array $options): ApiResponse => match ($options['next_cursor'] ?? null) {
                null => $this->page(2, 0, 'c1'),
                'c1' => $this->page(2, 2, 'c2'),
                default => $this->page(2, 4, 'c1'),
            },
        );

        $this->expectException(MediaCatalogUnavailableException::class);

        $this->catalog(admin: $admin)->all();
    }

    public function test_destroy_ok_is_deleted(): void
    {
        $this->assertSame(MediaDestroyOutcome::Deleted, $this->destroyWith(new ApiResponse(['result' => 'ok'], [])));
    }

    public function test_destroy_not_found_is_missing(): void
    {
        $this->assertSame(MediaDestroyOutcome::Missing, $this->destroyWith(new ApiResponse(['result' => 'not found'], [])));
    }

    public function test_destroy_other_result_throws(): void
    {
        $this->expectException(MediaCatalogUnavailableException::class);

        $this->destroyWith(new ApiResponse(['result' => 'error'], []));
    }

    public function test_destroy_exception_throws_keeping_the_original(): void
    {
        $upload = $this->createStub(UploadApi::class);
        $upload->method('destroy')->willThrowException($original = new RuntimeException('down'));

        try {
            $this->catalog(upload: $upload)->destroy(new MediaFileId('events/a'), 'image');
            $this->fail('Expected exception');
        } catch (MediaCatalogUnavailableException $e) {
            $this->assertSame($original, $e->getPrevious());
        }
    }

    public function test_destroy_refuses_while_an_impersonation_lasts(): void
    {
        /** @var UploadApi&MockObject $upload */
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('destroy');

        $this->expectException(MediaCatalogUnavailableException::class);

        $this->catalog(upload: $upload, impersonating: true)->destroy(new MediaFileId('events/a'), 'image');
    }

    public function test_destroy_sends_resource_type_from_index(): void
    {
        /** @var UploadApi&MockObject $upload */
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->once())->method('destroy')
            ->with('guildforge/events/a', ['resource_type' => 'image', 'type' => 'upload', 'invalidate' => true])
            ->willReturn(new ApiResponse(['result' => 'ok'], []));

        $this->catalog(upload: $upload)->destroy(new MediaFileId('events/a'), 'image');
    }

    public function test_find_returns_the_asset_with_its_prefixed_public_id(): void
    {
        $admin = $this->createMock(AdminApi::class);
        $admin->expects($this->once())->method('asset')
            ->with('guildforge/events/a', ['resource_type' => 'image', 'type' => 'upload'])
            ->willReturn(new ApiResponse([
                'public_id' => 'guildforge/events/a', 'format' => 'jpg', 'bytes' => 99, 'width' => 10, 'height' => 20,
                'created_at' => '2026-03-01T10:00:00+02:00',
            ], []));

        $asset = $this->catalog(admin: $admin)->find(new MediaFileId('events/a'), 'image');

        $this->assertNotNull($asset);
        $this->assertSame('jpg', $asset->format);
        $this->assertSame(20, $asset->height);
        $this->assertSame('2026-03-01 08:00:00', $asset->uploadedAt->format('Y-m-d H:i:s'));
    }

    public function test_find_is_null_when_not_found_and_throws_on_other_failures(): void
    {
        $admin = $this->createStub(AdminApi::class);
        $admin->method('asset')->willThrowException(new NotFound('gone'));
        $this->assertNull($this->catalog(admin: $admin)->find(new MediaFileId('events/a'), 'image'));

        $broken = $this->createStub(AdminApi::class);
        $broken->method('asset')->willThrowException(new RuntimeException('down'));
        $this->expectException(MediaCatalogUnavailableException::class);
        $this->catalog(admin: $broken)->find(new MediaFileId('events/a'), 'image');
    }

    public function test_private_files_are_listed_without_any_address(): void
    {
        $admin = $this->createStub(AdminApi::class);
        $admin->method('assets')->willReturnCallback(static fn (array $options): ApiResponse => new ApiResponse([
            'resources' => $options['type'] === 'private' && $options['resource_type'] === 'raw' ? [[
                'public_id' => 'guildforge/transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e',
                'bytes' => 120,
                'created_at' => '2026-12-01T00:00:00Z',
                // Signed for ever by Cloudinary: never kept
                'secure_url' => 'https://res.cloudinary.com/demo/raw/private/s--abc--/v1/guildforge/transparency/documents/x',
            ]] : [],
        ], []));

        $assets = $this->catalog(admin: $admin)->all();

        $this->assertCount(1, $assets);
        $this->assertSame('transparency/documents/0f8fad5b-d9cb-469f-a165-70867728950e', $assets[0]->id->value);
        $this->assertSame('raw', $assets[0]->resourceType);
        $this->assertSame(MediaDeliveryType::Private, $assets[0]->deliveryType);
        $this->assertNull($assets[0]->deliveryUrl);
        $this->assertNull($assets[0]->format);
    }

    public function test_no_private_asset_keeps_its_address_whatever_its_resource_type(): void
    {
        $admin = $this->createStub(AdminApi::class);
        $admin->method('assets')->willReturnCallback(static fn (array $options): ApiResponse => new ApiResponse([
            'resources' => [[
                'public_id' => 'guildforge/'.$options['type'].'/'.$options['resource_type'],
                'created_at' => '2026-12-01T00:00:00Z',
                'url' => 'http://res.cloudinary.com/demo/'.$options['resource_type'].'/'.$options['type'].'/s--permanent--/v1/x',
                'secure_url' => 'https://res.cloudinary.com/demo/'.$options['resource_type'].'/'.$options['type'].'/s--permanent--/v1/x',
            ]],
        ], []));

        $assets = $this->catalog(admin: $admin)->all();

        $byId = [];

        foreach ($assets as $asset) {
            $byId[$asset->id->value] = $asset;
        }

        $this->assertSame(['upload/image', 'private/raw', 'private/image'], array_keys($byId));
        $this->assertNotNull($byId['upload/image']->deliveryUrl);
        $this->assertNull($byId['private/raw']->deliveryUrl);
        $this->assertNull($byId['private/image']->deliveryUrl);
        $this->assertStringNotContainsString('s--permanent--', serialize([$byId['private/raw'], $byId['private/image']]));
    }

    public function test_a_failing_private_listing_fails_the_whole_listing(): void
    {
        $admin = $this->createStub(AdminApi::class);
        $admin->method('assets')->willReturnCallback(
            fn (array $options): ApiResponse => $options['type'] === 'private' ? throw new RuntimeException('boom') : $this->page(3, 0, null),
        );

        $this->expectException(MediaCatalogUnavailableException::class);

        $this->catalog(admin: $admin)->all();
    }

    public function test_find_and_destroy_ask_for_a_private_file_as_such(): void
    {
        $admin = $this->createMock(AdminApi::class);
        $admin->expects($this->once())->method('asset')
            ->with('guildforge/transparency/documents/a', ['resource_type' => 'raw', 'type' => 'private'])
            ->willReturn(new ApiResponse([
                'public_id' => 'guildforge/transparency/documents/a', 'bytes' => 99, 'created_at' => '2026-03-01T10:00:00Z',
                'secure_url' => 'https://res.cloudinary.com/demo/raw/private/s--abc--/v1/guildforge/transparency/documents/a',
            ], []));
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->once())->method('destroy')
            ->with('guildforge/transparency/documents/a', ['resource_type' => 'raw', 'type' => 'private', 'invalidate' => true])
            ->willReturn(new ApiResponse(['result' => 'ok'], []));
        $catalog = $this->catalog($admin, $upload);
        $id = new MediaFileId('transparency/documents/a');

        $asset = $catalog->find($id, 'raw', MediaDeliveryType::Private);

        $this->assertSame(MediaDeliveryType::Private, $asset?->deliveryType);
        $this->assertNull($asset->deliveryUrl);
        $this->assertSame(MediaDestroyOutcome::Deleted, $catalog->destroy($id, 'raw', MediaDeliveryType::Private));
    }

    public function test_every_operation_refuses_an_empty_prefix_before_calling_the_api(): void
    {
        $admin = $this->createMock(AdminApi::class);
        $admin->expects($this->never())->method('assets');
        $admin->expects($this->never())->method('asset');
        $upload = $this->createMock(UploadApi::class);
        $upload->expects($this->never())->method('destroy');
        $catalog = $this->catalog($admin, $upload, '');
        $id = new MediaFileId('events/a');

        foreach ([
            $catalog->all(...),
            static fn () => $catalog->find($id, 'image'),
            static fn () => $catalog->destroy($id, 'image'),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected exception');
            } catch (MediaCatalogUnavailableException $e) {
                $this->assertStringContainsString('empty prefix', $e->getMessage());
            }
        }
    }

    private function destroyWith(ApiResponse $response): MediaDestroyOutcome
    {
        $upload = $this->createStub(UploadApi::class);
        $upload->method('destroy')->willReturn($response);

        return $this->catalog(upload: $upload)->destroy(new MediaFileId('events/a'), 'image');
    }

    private function page(int $count, int $offset, ?string $next): ApiResponse
    {
        $resources = [];

        for ($i = 0; $i < $count; $i++) {
            $resources[] = [
                'public_id' => 'guildforge/events/a'.($offset + $i),
                'format' => 'jpg',
                'bytes' => 10,
                'width' => 1,
                'height' => 1,
                'created_at' => '2026-01-01T00:00:00Z',
            ];
        }

        return new ApiResponse($next === null ? ['resources' => $resources] : ['resources' => $resources, 'next_cursor' => $next], []);
    }

    private function catalog(?AdminApi $admin = null, ?UploadApi $upload = null, string $prefix = 'guildforge', bool $impersonating = false): CloudinaryMediaCatalog
    {
        $impersonation = $this->createStub(ImpersonationContextInterface::class);
        $impersonation->method('isActive')->willReturn($impersonating);

        $cloudinary = $this->createStub(Cloudinary::class);
        $cloudinary->method('adminApi')->willReturn($admin ?? $this->createStub(AdminApi::class));
        $cloudinary->method('uploadApi')->willReturn($upload ?? $this->createStub(UploadApi::class));

        return new CloudinaryMediaCatalog($cloudinary, new CloudinaryMediaFileIdResolver($prefix), $impersonation);
    }
}
