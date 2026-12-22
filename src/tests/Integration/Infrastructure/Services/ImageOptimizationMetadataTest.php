<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Services;

use App\Application\DTOs\ImageOptimizationSettingsDTO;
use App\Domain\Media\Exceptions\UploadedImageRefusedException;
use App\Domain\Media\UploadedImageRefusal;
use App\Infrastructure\Services\ImageOptimizationService;
use Closure;
use GdImage;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Interfaces\DriverInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Images\ImageFixtures;
use Tests\Support\Images\MetadataImageFixtures;
use Tests\Support\Logging\RecordingLogger;
use Tests\TestCase;

/**
 * Core#962: every JPEG, PNG and WebP is stored without EXIF (GPS included), IPTC and XMP,
 * upright and with its colour profile, whatever the optimization settings.
 */
final class ImageOptimizationMetadataTest extends TestCase
{
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        config(['images.optimization.enabled' => true]);
        $this->logger = new RecordingLogger;
    }

    /**
     * @return array<string, array{Closure(): DriverInterface}>
     */
    public static function drivers(): array
    {
        return [
            'GD' => [static fn (): DriverInterface => new GdDriver],
            'Imagick' => [static fn (): DriverInterface => new ImagickDriver],
        ];
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function photos(): array
    {
        return [
            'JPEG' => [MetadataImageFixtures::jpeg(), MetadataImageFixtures::jpeg(metadata: false), 'image/jpeg'],
            'PNG' => [MetadataImageFixtures::png(), MetadataImageFixtures::png(metadata: false), 'image/png'],
            'WebP' => [MetadataImageFixtures::webp(), MetadataImageFixtures::webp(metadata: false), 'image/webp'],
        ];
    }

    #[DataProvider('photos')]
    public function test_metadata_goes_even_with_the_optimization_turned_off(string $photo, string $withoutMetadata, string $mimeType): void
    {
        config(['images.optimization.enabled' => false]);

        $this->assertSame($withoutMetadata, $this->service()->optimize($photo, $mimeType));
        $this->assertSame([], $this->logger->records);
    }

    #[DataProvider('photos')]
    public function test_metadata_goes_from_a_file_under_the_size_threshold(string $photo, string $withoutMetadata, string $mimeType): void
    {
        $this->assertLessThan(50 * 1024, strlen($photo));

        $this->assertSame($withoutMetadata, $this->service()->optimize($photo, $mimeType, new ImageOptimizationSettingsDTO(minSizeBytes: 50 * 1024)));
    }

    public function test_the_type_comes_from_the_bytes_not_from_the_name(): void
    {
        // The images disk passes the MIME type of the path
        $this->assertSame(
            MetadataImageFixtures::jpeg(metadata: false),
            $this->service()->optimize(MetadataImageFixtures::jpeg(), 'image/gif', new ImageOptimizationSettingsDTO(minSizeBytes: 50 * 1024)),
        );
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_an_optimized_photo_is_upright_without_metadata_and_keeps_its_profile(Closure $driver): void
    {
        $result = $this->service($driver)->optimize(
            MetadataImageFixtures::jpeg(orientation: 6),
            'image/jpeg',
            new ImageOptimizationSettingsDTO(maxWidth: 2048, maxHeight: 2048, minSizeBytes: 0),
        );

        $this->assertSame([], $this->logger->records);
        $this->assertNoMetadata($result);
        $this->assertStringContainsString(MetadataImageFixtures::iccProfile(), $result);
        $this->assertUpright($result);
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_a_small_turned_photo_is_upright_without_metadata(Closure $driver): void
    {
        $result = $this->service($driver)->optimize(MetadataImageFixtures::jpeg(orientation: 6), 'image/jpeg');

        $this->assertSame([], $this->logger->records);
        $this->assertNoMetadata($result);
        $this->assertStringContainsString(MetadataImageFixtures::iccProfile(), $result);
        $this->assertUpright($result);
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_a_photo_converted_to_webp_loses_its_metadata_and_keeps_its_profile(Closure $driver): void
    {
        $result = $this->service($driver)->optimize(
            MetadataImageFixtures::jpeg(),
            'image/jpeg',
            new ImageOptimizationSettingsDTO(format: 'webp', minSizeBytes: 0),
        );

        $this->assertStringStartsWith('RIFF', $result);
        $this->assertNoMetadata($result);
        $this->assertStringContainsString(MetadataImageFixtures::iccProfile(), $result);
        $this->assertSame([], array_intersect(['EXIF', 'XMP '], MetadataImageFixtures::webpChunks($result)));
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_an_optimized_png_loses_its_text_chunks(Closure $driver): void
    {
        $result = $this->service($driver)->optimize(MetadataImageFixtures::png(), 'image/png', new ImageOptimizationSettingsDTO(minSizeBytes: 0));

        $this->assertNoMetadata($result);
        $this->assertSame([], array_intersect(['eXIf', 'tEXt', 'iTXt', 'zTXt', 'tIME'], MetadataImageFixtures::pngChunkTypes($result)));
        $this->assertSame(MetadataImageFixtures::iccProfile(), MetadataImageFixtures::pngIccProfile($result));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function untouched(): array
    {
        return [
            'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"><metadata>'.MetadataImageFixtures::CAMERA_MAKE.'</metadata></svg>', 'image/svg+xml'],
            'ICO' => ["\x00\x00\x01\x00\x01\x00\x10\x10\x00\x00\x01\x00\x20\x00".MetadataImageFixtures::CAMERA_MAKE, 'image/x-icon'],
            'animated GIF' => [ImageFixtures::gif(2), 'image/gif'],
        ];
    }

    #[DataProvider('untouched')]
    public function test_svg_ico_and_animated_gif_keep_their_bytes(string $contents, string $mimeType): void
    {
        $this->assertSame($contents, $this->service()->optimize($contents, $mimeType, new ImageOptimizationSettingsDTO(minSizeBytes: 0)));
        $this->assertSame([], $this->logger->records);
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_a_jpeg_with_bytes_between_segments_loses_its_gps_position(Closure $driver): void
    {
        // libjpeg reads it with a warning: the upload must not keep its metadata
        $jpeg = MetadataImageFixtures::jpeg(orientation: 6, extra: "\x00\x11garbage");

        foreach ([new ImageOptimizationSettingsDTO(minSizeBytes: 0), new ImageOptimizationSettingsDTO(minSizeBytes: 50 * 1024)] as $settings) {
            $result = $this->service($driver)->optimize($jpeg, 'image/jpeg', $settings);

            $this->assertNoMetadata($result);
            $this->assertUpright($result);
        }
    }

    public function test_a_photo_whose_metadata_cannot_be_removed_is_refused_with_a_warning(): void
    {
        // The EXIF segment says it runs past the end of the file
        $broken = substr(MetadataImageFixtures::jpeg(), 0, 200);

        $this->assertRefused(UploadedImageRefusal::Unreadable, $broken);

        $this->assertCount(1, $this->logger->records);
        $this->assertSame('warning', $this->logger->records[0]['level']);
        $logged = json_encode($this->logger->records[0]);
        $this->assertIsString($logged);
        $this->assertStringNotContainsString(MetadataImageFixtures::CAMERA_MAKE, $logged);
    }

    public function test_a_file_whose_picture_cannot_be_decoded_is_refused(): void
    {
        // Every part is where it should be, but the picture inside is garbage
        $png = MetadataImageFixtures::png(metadata: false);
        $data = (int) strpos($png, 'IDAT') - 4;
        $garbled = substr($png, 0, $data).MetadataImageFixtures::pngChunk('IDAT', str_repeat("\x11", 60000)).MetadataImageFixtures::pngChunk('IEND', '');

        $this->assertRefused(UploadedImageRefusal::Unreadable, $garbled, 'image/png');
    }

    public function test_a_turned_photo_decoded_smaller_is_upright_although_its_structure_cannot_be_followed(): void
    {
        // A segment of an impossible length: decoders skip it, the metadata reader stops there
        $photo = MetadataImageFixtures::jpeg(orientation: 6, extra: "\xFF\xE5\x00\x01");

        // Imagick only: GD has no way to tell the orientation of such a file
        $result = $this->service(static fn (): DriverInterface => new ImagickDriver)->optimize($photo, 'image/jpeg', new ImageOptimizationSettingsDTO(maxWidth: 40, maxHeight: 40, minSizeBytes: 0));

        $size = getimagesizefromstring($result);
        $this->assertIsArray($size);
        $this->assertSame([20, 40], [$size[0], $size[1]]);
        $this->assertNoMetadata($result);
    }

    public function test_an_image_with_too_many_pixels_is_refused_before_it_is_decoded(): void
    {
        $this->assertRefused(UploadedImageRefusal::TooManyPixels, MetadataImageFixtures::jpegClaiming(10000, 6500));
    }

    public function test_the_limit_holds_for_a_format_decoded_only_because_of_its_name(): void
    {
        // A BMP header claiming 26 megapixels, in a file named .jpg
        $bmp = substr_replace(ImageFixtures::bmp(), pack('VV', 5200, 5000), 18, 8);

        $this->assertRefused(UploadedImageRefusal::TooManyPixels, $bmp);
    }

    public function test_when_only_the_optimization_fails_the_photo_is_stored_without_metadata(): void
    {
        $result = $this->service()->optimize(
            MetadataImageFixtures::jpeg(),
            'image/jpeg',
            // Nothing can be scaled to no size at all
            new ImageOptimizationSettingsDTO(maxWidth: 0, maxHeight: 0, minSizeBytes: 0),
        );

        $this->assertSame(MetadataImageFixtures::jpeg(metadata: false), $result);
        $this->assertSame('Image optimization failed, storing the image without optimizing it', $this->logger->records[0]['message'] ?? null);
    }

    private function assertRefused(UploadedImageRefusal $reason, string $contents, string $mimeType = 'image/jpeg'): void
    {
        try {
            $this->service()->optimize($contents, $mimeType, new ImageOptimizationSettingsDTO(minSizeBytes: 0));
        } catch (UploadedImageRefusedException $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }

        $this->fail('The image should have been refused.');
    }

    /**
     * @param  (Closure(): DriverInterface)|null  $driver
     */
    private function service(?Closure $driver = null): ImageOptimizationService
    {
        $instance = $driver instanceof Closure ? $driver() : new GdDriver;

        if ($instance instanceof ImagickDriver && ! extension_loaded('imagick')) {
            $this->markTestSkipped('The imagick extension is not loaded.');
        }

        return new ImageOptimizationService($this->logger, $instance);
    }

    private function assertNoMetadata(string $contents): void
    {
        $this->assertStringNotContainsString(MetadataImageFixtures::CAMERA_MAKE, $contents);
        $this->assertStringNotContainsString(MetadataImageFixtures::XMP_MARKER, $contents);
        $this->assertStringNotContainsString(MetadataImageFixtures::IPTC_MARKER, $contents);
        $this->assertStringNotContainsString(MetadataImageFixtures::TEXT_MARKER, $contents);
        $this->assertStringNotContainsString("Exif\x00\x00", $contents);
    }

    private function assertUpright(string $contents): void
    {
        $image = imagecreatefromstring($contents);
        $this->assertInstanceOf(GdImage::class, $image);
        $this->assertSame([MetadataImageFixtures::HEIGHT, MetadataImageFixtures::WIDTH], [imagesx($image), imagesy($image)]);

        $in = intdiv(MetadataImageFixtures::MARK, 2);
        $rgb = imagecolorat($image, MetadataImageFixtures::HEIGHT - 1 - $in, $in);
        $this->assertGreaterThan(180, ($rgb >> 16) & 0xFF, 'the red corner is top right');
        $this->assertLessThan(80, $rgb & 0xFF);
    }
}
