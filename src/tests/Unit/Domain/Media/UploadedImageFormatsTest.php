<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Media;

use App\Domain\Media\UploadedImageFormats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * core#968: an image field takes only the formats whose metadata the site removes (core#962), plus
 * GIF, SVG and ICO where they were taken before. HEIC, HEIF, AVIF, TIFF and BMP are taken nowhere.
 */
final class UploadedImageFormatsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function formatsNobodyTakes(): array
    {
        return [
            'HEIC' => ['image/heic'],
            'HEIF' => ['image/heif'],
            'AVIF' => ['image/avif'],
            'TIFF' => ['image/tiff'],
            'BMP' => ['image/bmp'],
            'Windows BMP' => ['image/x-ms-bmp'],
            'PDF' => ['application/pdf'],
            'Unknown' => ['application/octet-stream'],
        ];
    }

    #[DataProvider('formatsNobodyTakes')]
    public function test_no_list_takes_a_format_the_site_cannot_clean(string $mimeType): void
    {
        foreach ([UploadedImageFormats::PHOTOS, UploadedImageFormats::IMAGES, UploadedImageFormats::LOGOS, UploadedImageFormats::FAVICONS] as $list) {
            $this->assertFalse(UploadedImageFormats::accepts($list, $mimeType));
        }
    }

    public function test_photos_are_jpeg_png_and_webp(): void
    {
        foreach (['image/jpeg', 'image/png', 'image/webp'] as $type) {
            $this->assertTrue(UploadedImageFormats::accepts(UploadedImageFormats::PHOTOS, $type));
        }

        $this->assertFalse(UploadedImageFormats::accepts(UploadedImageFormats::PHOTOS, 'image/gif'));
    }

    public function test_any_image_field_also_takes_gif_and_logos_also_svg(): void
    {
        $this->assertTrue(UploadedImageFormats::accepts(UploadedImageFormats::IMAGES, 'image/gif'));
        $this->assertFalse(UploadedImageFormats::accepts(UploadedImageFormats::IMAGES, 'image/svg+xml'));
        $this->assertFalse(UploadedImageFormats::accepts(UploadedImageFormats::IMAGES, 'image/vnd.microsoft.icon'));

        $this->assertTrue(UploadedImageFormats::accepts(UploadedImageFormats::LOGOS, 'image/svg+xml'));
        $this->assertFalse(UploadedImageFormats::accepts(UploadedImageFormats::LOGOS, 'image/x-icon'));
    }

    public function test_favicons_keep_png_ico_and_svg_only(): void
    {
        foreach (['image/png', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/svg+xml'] as $type) {
            $this->assertTrue(UploadedImageFormats::accepts(UploadedImageFormats::FAVICONS, $type));
        }

        $this->assertFalse(UploadedImageFormats::accepts(UploadedImageFormats::FAVICONS, 'image/jpeg'));
    }

    public function test_a_type_is_compared_without_case(): void
    {
        $this->assertTrue(UploadedImageFormats::accepts(UploadedImageFormats::PHOTOS, 'IMAGE/JPEG'));
    }

    public function test_names_say_each_format_once_as_people_know_it(): void
    {
        $this->assertSame(['JPEG', 'PNG', 'WebP', 'GIF'], UploadedImageFormats::names(UploadedImageFormats::IMAGES));
        $this->assertSame(['PNG', 'ICO', 'SVG'], UploadedImageFormats::names(UploadedImageFormats::FAVICONS));
    }
}
