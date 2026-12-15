<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Images;

use App\Infrastructure\Images\ImageMetadataStripper;
use App\Infrastructure\Images\Metadata\ImageMetadataContainer;
use App\Infrastructure\Images\Metadata\JpegMetadata;
use App\Infrastructure\Images\Metadata\PngMetadata;
use App\Infrastructure\Images\Metadata\UnreadableImageException;
use App\Infrastructure\Images\Metadata\WebpMetadata;
use Closure;
use GdImage;
use Imagick;
use ImagickPixel;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Interfaces\DriverInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\Support\Images\ImageFixtures;
use Tests\Support\Images\MetadataImageFixtures;
use Throwable;

/**
 * Core#962, review: files as cameras, phones and other programs really write them, and files
 * damaged on the way.
 */
final class ImageMetadataStripperRobustnessTest extends TestCase
{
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

    public function test_a_jpeg_without_jfif_whose_exif_comes_first_is_cleaned(): void
    {
        $this->assertSame(
            MetadataImageFixtures::jpeg(metadata: false, app0: false),
            $this->stripper()->clean(MetadataImageFixtures::jpeg(app0: false)),
        );
    }

    public function test_a_progressive_jpeg_keeps_every_scan(): void
    {
        $cleaned = $this->stripper()->clean(MetadataImageFixtures::jpeg(progressive: true));

        $this->assertSame(MetadataImageFixtures::jpeg(metadata: false, progressive: true), $cleaned);
        $this->assertGreaterThan(1, substr_count($cleaned, "\xFF\xDA"));
    }

    public function test_restart_markers_and_stuffed_bytes_inside_a_scan_are_kept(): void
    {
        $scan = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00"
            ."\x12\xFF\x00\x34\xFF\xD0\x56\xFF\xD1\x78\xFF\x00\xFF\xD7\x9A";
        $body = "\xFF\xDB\x00\x04\x00\x00".$scan."\xFF\xD9";
        $exif = MetadataImageFixtures::jpegSegment(0xE1, "Exif\x00\x00".MetadataImageFixtures::exif());

        $this->assertSame("\xFF\xD8".$body, $this->stripper()->clean("\xFF\xD8".$exif.$body.'trailing'));
    }

    public function test_fill_bytes_before_a_marker_are_followed(): void
    {
        $jpeg = MetadataImageFixtures::jpeg();
        $filled = preg_replace('/\xFF\xE1/', "\xFF\xFF\xFF\xE1", $jpeg, 1);
        $this->assertIsString($filled);

        $cleaned = $this->stripper()->clean($filled);

        $this->assertStringNotContainsString(MetadataImageFixtures::CAMERA_MAKE, $cleaned);
        $this->assertNotFalse(@imagecreatefromstring($cleaned));
    }

    public function test_an_exif_thumbnail_ending_the_image_marker_does_not_end_the_file(): void
    {
        $thumbnail = "\xFF\xD8\xFF\xDB\x00\x04\x00\x00".MetadataImageFixtures::CAMERA_MAKE."\xFF\xD9";
        $exif = MetadataImageFixtures::jpegSegment(0xE1, "Exif\x00\x00".MetadataImageFixtures::exif().$thumbnail);

        $this->assertSame(
            MetadataImageFixtures::jpeg(metadata: false),
            $this->stripper()->clean(MetadataImageFixtures::jpeg(metadata: false, extra: $exif)),
        );
    }

    public function test_a_gain_map_behind_the_image_goes_with_its_mpf_index(): void
    {
        $mpf = MetadataImageFixtures::jpegSegment(0xE2, "MPF\x00II*\x00\x08\x00\x00\x00");

        $this->assertSame(
            MetadataImageFixtures::jpeg(metadata: false),
            $this->stripper()->clean(MetadataImageFixtures::jpeg(metadata: false, trailer: MetadataImageFixtures::jpeg(), extra: $mpf)),
        );
    }

    public function test_bytes_between_segments_are_skipped_as_decoders_do(): void
    {
        // libjpeg reads it with a warning ("extraneous bytes before marker"): it must not
        // make the metadata stay
        $jpeg = MetadataImageFixtures::jpeg(extra: "\x00\x11garbage");

        $cleaned = $this->stripper()->clean($jpeg);

        $this->assertStringNotContainsString(MetadataImageFixtures::CAMERA_MAKE, $cleaned);
        $this->assertStringNotContainsString('garbage', $cleaned);
        $this->assertNotFalse(@imagecreatefromstring($cleaned));
    }

    public function test_comments_and_jfif_thumbnails_go(): void
    {
        $comment = MetadataImageFixtures::jpegSegment(0xFE, 'taken at home');
        $jfxx = MetadataImageFixtures::jpegSegment(0xE0, "JFXX\x00\x13".str_repeat("\x00", 20));
        $plain = MetadataImageFixtures::jpeg(metadata: false);

        $this->assertSame($plain, $this->stripper()->clean(MetadataImageFixtures::jpeg(extra: $comment.$jfxx)));

        // A JFIF segment carrying a 1×1 thumbnail keeps only its basic fields
        $app0 = MetadataImageFixtures::jpegSegment(0xE0, "JFIF\x00\x01\x01\x00\x00\x48\x00\x48\x01\x01\xFF\x00\x00");
        $withThumbnail = "\xFF\xD8".$app0.substr($plain, 20);
        $cleaned = $this->stripper()->clean($withThumbnail);

        $this->assertSame([0xE0, "JFIF\x00\x01\x01\x00\x00\x48\x00\x48\x00\x00"], array_values(MetadataImageFixtures::jpegSegments($cleaned)[0]));
    }

    #[RequiresPhpExtension('imagick')]
    public function test_an_adobe_cmyk_jpeg_keeps_its_adobe_segment_and_gets_no_rgb_profile(): void
    {
        $cmyk = $this->imagickJpeg(grey: false);
        $markers = array_column(MetadataImageFixtures::jpegSegments($cmyk), 'marker');
        $this->assertContains(0xEE, $markers, 'Imagick writes the Adobe segment for CMYK');
        $withExif = "\xFF\xD8".MetadataImageFixtures::jpegSegment(0xE1, "Exif\x00\x00".MetadataImageFixtures::exif()).substr($cmyk, 2);

        $cleaned = $this->stripper()->clean($withExif);

        $this->assertSame($cmyk, $cleaned);
        $this->assertStringNotContainsString(
            'kept-icc-profile',
            $this->stripper()->cleanEncoded($cmyk, MetadataImageFixtures::jpeg()),
            'an RGB profile never goes on a CMYK picture',
        );
    }

    #[RequiresPhpExtension('imagick')]
    public function test_a_grey_image_gets_no_rgb_profile(): void
    {
        $grey = $this->imagickJpeg(grey: true);

        $this->assertStringNotContainsString('kept-icc-profile', $this->stripper()->cleanEncoded($grey, MetadataImageFixtures::jpeg()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function foreignProfiles(): array
    {
        return ['CMYK' => ['CMYK'], 'grey' => ['GRAY']];
    }

    #[DataProvider('foreignProfiles')]
    public function test_a_profile_of_another_colour_space_is_not_copied_onto_an_rgb_picture(string $colourSpace): void
    {
        $original = "\xFF\xD8".MetadataImageFixtures::jpegSegment(0xE2, "ICC_PROFILE\x00\x01\x01".MetadataImageFixtures::iccProfile(str_pad($colourSpace, 4)))
            .substr(MetadataImageFixtures::jpeg(icc: false, metadata: false), 2);

        $this->assertSame(
            MetadataImageFixtures::jpeg(icc: false, metadata: false),
            $this->stripper()->cleanEncoded(MetadataImageFixtures::jpeg(icc: false, metadata: false), $original),
        );
    }

    public function test_a_webp_cut_short_never_comes_out_with_its_metadata(): void
    {
        $webp = MetadataImageFixtures::webp();

        foreach ([20, 60, intdiv(strlen($webp), 2), strlen($webp) - 3] as $length) {
            $this->assertNeverLeaks(substr($webp, 0, $length));
        }
    }

    public function test_a_webp_chunk_of_odd_size_and_its_padding_go_together(): void
    {
        $plain = MetadataImageFixtures::webp(metadata: false);
        $chunks = substr($plain, 12).MetadataImageFixtures::riffChunk('XMP ', MetadataImageFixtures::XMP_MARKER.'x');
        // MetadataImageFixtures::XMP_MARKER has an even length: one more byte makes the chunk odd
        $chunks[8] = chr(ord($chunks[8]) | 0x04);
        $withXmp = 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;

        $this->assertSame($plain, $this->stripper()->clean($withXmp));
    }

    public function test_an_apng_loses_its_metadata_and_keeps_its_frames(): void
    {
        $apng = ImageFixtures::png(2);
        $metadata = MetadataImageFixtures::pngChunk('eXIf', MetadataImageFixtures::exif(6))
            .MetadataImageFixtures::pngChunk('tEXt', "Comment\x00".MetadataImageFixtures::TEXT_MARKER);

        $this->assertSame($apng, $this->stripper()->clean(substr($apng, 0, 33).$metadata.substr($apng, 33)));
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_a_turned_lossless_webp_stays_lossless(Closure $driver): void
    {
        $cleaned = $this->stripper($driver)->clean(MetadataImageFixtures::webp(orientation: 6, lossless: true));

        $this->assertContains('VP8L', MetadataImageFixtures::webpChunks($cleaned));
        $this->assertStringNotContainsString(MetadataImageFixtures::CAMERA_MAKE, $cleaned);
        $image = imagecreatefromstring($cleaned);
        $this->assertInstanceOf(GdImage::class, $image);
        $this->assertSame([MetadataImageFixtures::HEIGHT, MetadataImageFixtures::WIDTH], [imagesx($image), imagesy($image)]);
        // Lossless: the red corner is exactly red
        $this->assertSame(0xFF0000, imagecolorat($image, MetadataImageFixtures::HEIGHT - 2, 1) & 0xFFFFFF);
    }

    public function test_a_compressed_profile_too_large_to_be_real_is_ignored(): void
    {
        $bomb = gzcompress(str_repeat("\x00", 5 << 20));
        $this->assertIsString($bomb);
        $png = MetadataImageFixtures::png(icc: false, metadata: false);
        $withBomb = substr($png, 0, 33).MetadataImageFixtures::pngChunk('iCCP', "icc\x00\x00".$bomb).substr($png, 33);

        $this->assertNull((new PngMetadata)->iccProfile($withBomb));
        $this->assertSame($png, $this->stripper()->cleanEncoded($png, $withBomb));
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_when_the_structure_cannot_be_followed_the_driver_cleans_the_image(Closure $driver): void
    {
        $original = MetadataImageFixtures::jpeg(orientation: 6);
        $stripper = $this->stripper($driver, [new CannotFollowOneFile(new JpegMetadata, $original), new PngMetadata, new WebpMetadata]);

        $cleaned = $stripper->clean($original);

        $this->assertStringNotContainsString(MetadataImageFixtures::CAMERA_MAKE, $cleaned);
        $this->assertStringNotContainsString(MetadataImageFixtures::XMP_MARKER, $cleaned);
        $image = imagecreatefromstring($cleaned);
        $this->assertInstanceOf(GdImage::class, $image);
        // The orientation came from the driver
        $this->assertSame([MetadataImageFixtures::HEIGHT, MetadataImageFixtures::WIDTH], [imagesx($image), imagesy($image)]);
    }

    public function test_an_image_neither_the_structure_nor_the_driver_can_read_is_refused(): void
    {
        $this->expectException(Throwable::class);

        $this->stripper()->clean(substr(MetadataImageFixtures::jpeg(), 0, 60));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function samples(): array
    {
        return [
            'JPEG' => [MetadataImageFixtures::jpeg()],
            'progressive JPEG' => [MetadataImageFixtures::jpeg(progressive: true)],
            'PNG' => [MetadataImageFixtures::png()],
            'WebP' => [MetadataImageFixtures::webp()],
            'lossless WebP' => [MetadataImageFixtures::webp(lossless: true)],
            'APNG' => [ImageFixtures::png(2)],
            'animated WebP' => [ImageFixtures::webp(2)],
        ];
    }

    /**
     * Damaged files: every call ends, by an answer or by an exception, and an answer that
     * differs from the input never carries the camera of the photo.
     */
    #[DataProvider('samples')]
    public function test_damaged_files_never_hang_and_never_leak(string $sample): void
    {
        mt_srand(962);
        $started = microtime(true);

        for ($round = 0; $round < 150; $round++) {
            $damaged = $sample;

            if ($round % 3 === 0) {
                $damaged = substr($damaged, 0, mt_rand(0, strlen($damaged)));
            } else {
                for ($flip = 0; $flip < 1 + $round % 4; $flip++) {
                    $position = mt_rand(0, strlen($damaged) - 1);
                    $damaged[$position] = chr(mt_rand(0, 255));
                }
            }

            $this->assertNeverLeaks($damaged);
        }

        $this->assertLessThan(20, microtime(true) - $started);
    }

    private function assertNeverLeaks(string $contents): void
    {
        try {
            $cleaned = @$this->stripper()->clean($contents);
        } catch (Throwable) {
            $this->addToAssertionCount(1);

            return;
        }

        if ($cleaned !== $contents) {
            $this->assertStringNotContainsString(MetadataImageFixtures::XMP_MARKER, $cleaned);
        } else {
            $this->addToAssertionCount(1);
        }
    }

    private function imagickJpeg(bool $grey): string
    {
        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('The imagick extension is not loaded.');
        }

        $image = new Imagick;
        $image->newImage(20, 10, new ImagickPixel('red'));
        $image->transformImageColorspace($grey ? Imagick::COLORSPACE_GRAY : Imagick::COLORSPACE_CMYK);
        $image->setImageFormat('jpeg');

        return $image->getImageBlob();
    }

    /**
     * @param  (Closure(): DriverInterface)|null  $driver
     * @param  list<ImageMetadataContainer>|null  $formats
     */
    private function stripper(?Closure $driver = null, ?array $formats = null): ImageMetadataStripper
    {
        $instance = $driver instanceof Closure ? $driver() : new GdDriver;

        if ($instance instanceof ImagickDriver && ! extension_loaded('imagick')) {
            $this->markTestSkipped('The imagick extension is not loaded.');
        }

        return new ImageMetadataStripper($instance, formats: $formats);
    }
}

/**
 * A structure reader that gives up on one file, as the real ones do on a file whose structure
 * they cannot follow; whatever a driver writes from it stays readable.
 */
final readonly class CannotFollowOneFile implements ImageMetadataContainer
{
    public function __construct(private ImageMetadataContainer $inner, private string $unreadable) {}

    public function matches(string $contents): bool
    {
        return $this->inner->matches($contents);
    }

    public function strip(string $contents): string
    {
        return $this->inner->strip($this->readable($contents));
    }

    public function exif(string $contents): ?string
    {
        return $this->inner->exif($this->readable($contents));
    }

    public function iccProfile(string $contents): ?string
    {
        return $this->inner->iccProfile($this->readable($contents));
    }

    public function withIccProfile(string $contents, string $profile): string
    {
        return $this->inner->withIccProfile($this->readable($contents), $profile);
    }

    public function isRgb(string $contents): bool
    {
        return $this->inner->isRgb($this->readable($contents));
    }

    private function readable(string $contents): string
    {
        if ($contents === $this->unreadable) {
            throw UnreadableImageException::because('test', 'structure not followed');
        }

        return $contents;
    }
}
