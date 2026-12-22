<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Images;

use App\Infrastructure\Images\ImageMetadataStripper;
use Closure;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Interfaces\DriverInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Images\ImageFixtures;
use Tests\Support\Images\MetadataImageFixtures;
use Throwable;

final class ImageMetadataStripperTest extends TestCase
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

    /**
     * @return array<string, array{Closure(bool, bool): string}>
     */
    public static function formats(): array
    {
        return [
            'JPEG' => [static fn (bool $icc, bool $metadata): string => MetadataImageFixtures::jpeg(icc: $icc, metadata: $metadata)],
            'PNG' => [static fn (bool $icc, bool $metadata): string => MetadataImageFixtures::png(icc: $icc, metadata: $metadata)],
            'WebP' => [static fn (bool $icc, bool $metadata): string => MetadataImageFixtures::webp(icc: $icc, metadata: $metadata)],
        ];
    }

    public function test_imagick_is_loaded_in_continuous_integration(): void
    {
        // Production encodes with Imagick: its tests must never be skipped there
        if (getenv('CI') === false) {
            $this->markTestSkipped('Only checked in continuous integration.');
        }

        $this->assertTrue(extension_loaded('imagick'), 'CI must load imagick, or the Imagick tests are skipped');
    }

    /**
     * @param  Closure(bool, bool): string  $image
     */
    #[DataProvider('formats')]
    public function test_exif_xmp_and_iptc_go_without_touching_the_picture_and_the_colour_profile_stays(Closure $image): void
    {
        $cleaned = $this->stripper()->clean($image(true, true));

        // Byte for byte the same file without the metadata: nothing was encoded again
        $this->assertSame($image(true, false), $cleaned);
        $this->assertNoMetadata($cleaned);
    }

    public function test_it_tells_which_images_it_has_to_decode(): void
    {
        $broken = substr(MetadataImageFixtures::jpeg(), 0, 20)."\xFF\xE5\xFF\xFFshort";

        $this->assertFalse($this->stripper()->mustDecode(MetadataImageFixtures::jpeg()));
        $this->assertTrue($this->stripper()->mustDecode(MetadataImageFixtures::jpeg(orientation: 6)));
        $this->assertTrue($this->stripper()->mustDecode(MetadataImageFixtures::png(orientation: 3)));
        $this->assertTrue($this->stripper()->mustDecode($broken));
        $this->assertFalse($this->stripper()->mustDecode('<svg xmlns="http://www.w3.org/2000/svg"/>'));
    }

    /**
     * @param  Closure(bool, bool): string  $image
     */
    #[DataProvider('formats')]
    public function test_an_image_without_metadata_keeps_its_bytes(Closure $image): void
    {
        $this->assertSame($image(true, false), $this->stripper()->clean($image(true, false)));
        $this->assertSame($image(false, false), $this->stripper()->clean($image(false, false)));
    }

    public function test_a_jpeg_loses_every_segment_but_jfif_icc_and_adobe(): void
    {
        $markers = array_column(MetadataImageFixtures::jpegSegments($this->stripper()->clean(MetadataImageFixtures::jpeg())), 'marker');

        $this->assertNotContains(0xE1, $markers, 'APP1 (EXIF, XMP)');
        $this->assertNotContains(0xED, $markers, 'APP13 (IPTC)');
        $this->assertContains(0xE2, $markers, 'APP2 (ICC)');
    }

    public function test_what_follows_the_end_of_a_jpeg_is_dropped(): void
    {
        // Phones append depth maps, gain maps and motion videos, with metadata of their own
        $trailer = "\xFF\xD8\xFF\xE1\x00\x10Exif\x00\x00".MetadataImageFixtures::CAMERA_MAKE."\xFF\xD9";

        $cleaned = $this->stripper()->clean(MetadataImageFixtures::jpeg(trailer: $trailer));

        $this->assertSame(MetadataImageFixtures::jpeg(metadata: false), $cleaned);
    }

    public function test_a_jpeg_with_only_a_trailer_loses_it(): void
    {
        $plain = MetadataImageFixtures::jpeg(metadata: false);

        $this->assertSame($plain, $this->stripper()->clean($plain.'trailing bytes'));
    }

    public function test_a_png_keeps_only_the_chunks_that_draw_it(): void
    {
        $types = MetadataImageFixtures::pngChunkTypes($this->stripper()->clean(MetadataImageFixtures::png()));

        $this->assertSame(['IHDR', 'iCCP'], array_slice($types, 0, 2));
        $this->assertSame([], array_intersect(['eXIf', 'tEXt', 'iTXt', 'zTXt', 'tIME'], $types));
    }

    public function test_a_webp_drops_its_exif_and_xmp_chunks_and_flags(): void
    {
        $cleaned = $this->stripper()->clean(MetadataImageFixtures::webp());

        $this->assertSame(['VP8X', 'ICCP', 'VP8 '], MetadataImageFixtures::webpChunks($cleaned));
        $this->assertSame(0x20, ord($cleaned[20]), 'only the ICC flag is left');
        $this->assertSame(pack('V', strlen($cleaned) - 8), substr($cleaned, 4, 4));
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_a_turned_jpeg_is_set_upright_before_its_exif_goes(Closure $driver): void
    {
        $this->assertUpright($this->stripper($driver)->clean(MetadataImageFixtures::jpeg(orientation: 6)));
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_a_turned_png_is_set_upright_before_its_exif_goes(Closure $driver): void
    {
        $cleaned = $this->stripper($driver)->clean(MetadataImageFixtures::png(orientation: 6));

        $this->assertUpright($cleaned);
        $this->assertSame(MetadataImageFixtures::iccProfile(), MetadataImageFixtures::pngIccProfile($cleaned));
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('drivers')]
    public function test_a_turned_webp_is_set_upright_before_its_exif_goes(Closure $driver): void
    {
        $this->assertUpright($this->stripper($driver)->clean(MetadataImageFixtures::webp(orientation: 6)));
    }

    /**
     * @return array<string, array{Closure(): DriverInterface, int, int, int, int, int}>
     */
    public static function orientations(): array
    {
        // Orientation, then where the red top-left square of the stored picture must end up
        // (x, y of a pixel inside it) and the size once upright
        $w = MetadataImageFixtures::WIDTH;
        $h = MetadataImageFixtures::HEIGHT;
        $in = intdiv(MetadataImageFixtures::MARK, 2);
        $cases = [
            'mirrored' => [2, $w - 1 - $in, $in, $w, $h],
            'upside down' => [3, $w - 1 - $in, $h - 1 - $in, $w, $h],
            'mirrored upside down' => [4, $in, $h - 1 - $in, $w, $h],
            'transposed' => [5, $in, $in, $h, $w],
            'turned right' => [6, $h - 1 - $in, $in, $h, $w],
            'transversed' => [7, $h - 1 - $in, $w - 1 - $in, $h, $w],
            'turned left' => [8, $in, $w - 1 - $in, $h, $w],
        ];
        $data = [];

        foreach (self::drivers() as $driver => [$factory]) {
            foreach ($cases as $case => $expected) {
                $data["{$case} with {$driver}"] = [$factory, ...$expected];
            }
        }

        return $data;
    }

    /**
     * @param  Closure(): DriverInterface  $driver
     */
    #[DataProvider('orientations')]
    public function test_every_orientation_is_applied(Closure $driver, int $orientation, int $x, int $y, int $width, int $height): void
    {
        $cleaned = $this->stripper($driver)->clean(MetadataImageFixtures::png(orientation: $orientation));

        $image = imagecreatefromstring($cleaned);
        $this->assertNotFalse($image);
        $this->assertSame([$width, $height], [imagesx($image), imagesy($image)]);
        $this->assertTrue($this->isRed($image, $x, $y), 'the red corner is where the orientation puts it');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function untouched(): array
    {
        return [
            'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"><metadata>'.MetadataImageFixtures::CAMERA_MAKE.'</metadata></svg>'],
            'ICO' => ["\x00\x00\x01\x00\x01\x00\x10\x10\x00\x00\x01\x00\x20\x00".MetadataImageFixtures::CAMERA_MAKE],
            'animated GIF' => [ImageFixtures::gif(2)],
            'static GIF' => [ImageFixtures::gif(1)],
            'anything else' => ['not an image at all'],
        ];
    }

    #[DataProvider('untouched')]
    public function test_other_types_keep_their_bytes(string $contents): void
    {
        $this->assertSame($contents, $this->stripper()->clean($contents));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function animated(): array
    {
        return [
            'APNG' => [ImageFixtures::png(2)],
            'animated WebP' => [ImageFixtures::webp(2)],
        ];
    }

    #[DataProvider('animated')]
    public function test_an_animated_image_without_metadata_keeps_its_bytes(string $contents): void
    {
        $this->assertSame($contents, $this->stripper()->clean($contents));
    }

    public function test_an_animated_webp_loses_its_metadata_and_keeps_every_frame(): void
    {
        $animated = ImageFixtures::webp(2);
        $exif = MetadataImageFixtures::exif(6);
        $chunk = 'EXIF'.pack('V', strlen($exif)).$exif;
        $withExif = substr($animated, 0, 12)
            .substr($animated, 12, 8).chr(ord($animated[20]) | 0x08).substr($animated, 21, strlen($animated) - 21)
            .$chunk;
        $withExif = 'RIFF'.pack('V', strlen($withExif) - 8).substr($withExif, 8);

        $cleaned = $this->stripper()->clean($withExif);

        $this->assertSame($animated, $cleaned, 'never encoded again: no frame is lost, the orientation is dropped');
    }

    public function test_a_broken_jpeg_is_refused(): void
    {
        // Cut inside the EXIF segment: its length points past the end of the file
        $broken = substr(MetadataImageFixtures::jpeg(), 0, 60);

        // The structure cannot be followed and the driver cannot decode it either
        $this->expectException(Throwable::class);

        $this->stripper()->clean($broken);
    }

    public function test_a_broken_png_is_refused(): void
    {
        $broken = substr(MetadataImageFixtures::png(), 0, 45);

        // The structure cannot be followed and the driver cannot decode it either
        $this->expectException(Throwable::class);

        $this->stripper()->clean($broken);
    }

    public function test_an_image_encoded_again_gets_back_the_profile_of_the_original(): void
    {
        // What GD writes: no profile and no metadata at all
        ob_start();
        imagejpeg(imagecreatetruecolor(4, 4));
        $encoded = (string) ob_get_clean();

        $cleaned = $this->stripper()->cleanEncoded($encoded, MetadataImageFixtures::jpeg());

        $this->assertStringContainsString(MetadataImageFixtures::iccProfile(), $cleaned);
        $this->assertNotFalse(imagecreatefromstring($cleaned));
    }

    public function test_a_webp_encoded_again_gets_back_the_profile_of_the_original(): void
    {
        ob_start();
        imagewebp(imagecreatetruecolor(4, 4));
        $encoded = (string) ob_get_clean();

        $cleaned = $this->stripper()->cleanEncoded($encoded, MetadataImageFixtures::webp());

        $this->assertSame(['VP8X', 'ICCP', 'VP8 '], MetadataImageFixtures::webpChunks($cleaned));
        $this->assertSame(0x20, ord($cleaned[20]));
        $this->assertSame([3, 3], [ord($cleaned[24]), ord($cleaned[27])], 'canvas of 4×4 stored as size minus one');
        $this->assertNotFalse(imagecreatefromstring($cleaned));
    }

    public function test_a_png_encoded_again_gets_back_the_profile_of_the_original(): void
    {
        ob_start();
        imagepng(imagecreatetruecolor(4, 4));
        $encoded = (string) ob_get_clean();

        $cleaned = $this->stripper()->cleanEncoded($encoded, MetadataImageFixtures::png());

        $this->assertSame(MetadataImageFixtures::iccProfile(), MetadataImageFixtures::pngIccProfile($cleaned));
        $this->assertNotFalse(imagecreatefromstring($cleaned));
    }

    /**
     * @param  (Closure(): DriverInterface)|null  $driver
     */
    private function stripper(?Closure $driver = null): ImageMetadataStripper
    {
        $driver ??= static fn (): DriverInterface => new GdDriver;
        $instance = $driver();

        if ($instance instanceof ImagickDriver && ! extension_loaded('imagick')) {
            $this->markTestSkipped('The imagick extension is not loaded.');
        }

        return new ImageMetadataStripper($instance);
    }

    private function assertNoMetadata(string $contents): void
    {
        $this->assertStringNotContainsString(MetadataImageFixtures::CAMERA_MAKE, $contents);
        $this->assertStringNotContainsString(MetadataImageFixtures::XMP_MARKER, $contents);
        $this->assertStringNotContainsString(MetadataImageFixtures::IPTC_MARKER, $contents);
        $this->assertStringNotContainsString(MetadataImageFixtures::TEXT_MARKER, $contents);
        $this->assertStringNotContainsString("Exif\x00\x00", $contents);
    }

    private function assertUpright(string $cleaned): void
    {
        $this->assertNoMetadata($cleaned);
        $this->assertStringContainsString('kept-icc-profile', $this->iccOf($cleaned));

        $image = imagecreatefromstring($cleaned);
        $this->assertNotFalse($image);
        // Stored 60×30 with orientation 6 (turned right): upright it is 30×60, red corner top right
        $this->assertSame([MetadataImageFixtures::HEIGHT, MetadataImageFixtures::WIDTH], [imagesx($image), imagesy($image)]);
        $in = intdiv(MetadataImageFixtures::MARK, 2);
        $this->assertTrue($this->isRed($image, MetadataImageFixtures::HEIGHT - 1 - $in, $in));
        $this->assertFalse($this->isRed($image, $in, $in));
    }

    private function iccOf(string $contents): string
    {
        return str_starts_with($contents, "\x89PNG") ? (string) MetadataImageFixtures::pngIccProfile($contents) : $contents;
    }

    private function isRed(\GdImage $image, int $x, int $y): bool
    {
        $rgb = imagecolorat($image, $x, $y);
        $red = ($rgb >> 16) & 0xFF;
        $blue = $rgb & 0xFF;

        return $red > 180 && $blue < 80;
    }
}
