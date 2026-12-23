<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Images;

use App\Domain\Media\Exceptions\UploadedImageRefusedException;
use App\Domain\Media\UploadedImageRefusal;
use App\Infrastructure\Images\AnimatedImageDetector;
use App\Infrastructure\Images\UploadedImageCleaner;
use Closure;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Images\ImageFixtures;
use Tests\Support\Images\MetadataImageFixtures;
use Tests\TestCase;

/**
 * Core#1096: a public image is stored with its picture and colour profile only, or not at all.
 */
final class UploadedImageCleanerTest extends TestCase
{
    private const string LEAK = 'GPS 40.4168,-3.7038';

    protected function setUp(): void
    {
        parent::setUp();

        config(['images.optimization.enabled' => true]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function photos(): array
    {
        return [
            'JPEG' => [MetadataImageFixtures::jpeg(), MetadataImageFixtures::jpeg(metadata: false)],
            'PNG' => [MetadataImageFixtures::png(), MetadataImageFixtures::png(metadata: false)],
            'WebP' => [MetadataImageFixtures::webp(), MetadataImageFixtures::webp(metadata: false)],
        ];
    }

    #[DataProvider('photos')]
    public function test_an_ordinary_photo_loses_its_metadata_without_being_encoded_again(string $photo, string $clean): void
    {
        $this->assertSame($clean, $this->cleaner()->clean($photo));
        $this->assertSame($clean, $this->cleaner()->clean($clean));
    }

    /**
     * Images browsers draw although something in them is not understood.
     *
     * @return array<string, array{string}>
     */
    public static function odd(): array
    {
        $jpeg = MetadataImageFixtures::jpeg(metadata: false);
        $png = MetadataImageFixtures::png(metadata: false);

        return [
            'JPEG with text between segments' => [substr($jpeg, 0, 20).self::LEAK.substr($jpeg, 20)],
            'JPEG without an end and text after it' => [substr($jpeg, 0, -2).self::LEAK],
            'PNG with a named palette' => [substr($png, 0, 33).MetadataImageFixtures::pngChunk('sPLT', self::LEAK."\x00\x08".str_repeat("\x01", 6)).substr($png, 33)],
            'PNG with a chunk longer than it can be' => [substr($png, 0, 33).MetadataImageFixtures::pngChunk('hIST', str_repeat("\x00", 512).self::LEAK).substr($png, 33)],
        ];
    }

    #[DataProvider('odd')]
    public function test_an_image_with_something_not_understood_is_encoded_again_without_it(string $image): void
    {
        $this->cleaner()->check($image);
        $clean = $this->cleaner()->clean($image);

        $this->assertStringNotContainsString(self::LEAK, $clean);
        $size = getimagesizefromstring($clean);
        $this->assertIsArray($size);
        $this->assertSame([MetadataImageFixtures::WIDTH, MetadataImageFixtures::HEIGHT], [$size[0], $size[1]]);
        $this->assertSame($clean, $this->cleaner()->clean($clean), 'what it gives is clean');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadable(): array
    {
        $jpeg = MetadataImageFixtures::jpeg();
        $frame = str_repeat("\x00", 16).substr(ImageFixtures::webp(), 12).MetadataImageFixtures::riffChunk('XMP ', self::LEAK);
        $animation = MetadataImageFixtures::riffChunk('VP8X', "\x02".str_repeat("\x00", 9))
            .MetadataImageFixtures::riffChunk('ANIM', str_repeat("\x00", 6))
            .MetadataImageFixtures::riffChunk('ANMF', $frame).MetadataImageFixtures::riffChunk('ANMF', $frame);

        return [
            'an empty JPEG' => ["\xFF\xD8\xFF\xD9"],
            // Decoders skip the text, and nothing that looks for the usual three bytes takes it for a JPEG
            'a JPEG with text right after its first marker' => ["\xFF\xD8".self::LEAK.substr($jpeg, 2)],
            'a JPEG signature and text' => ["\xFF\xD8\xFF\xE0".str_repeat(self::LEAK, 20)],
            'a JPEG header without a picture' => [substr($jpeg, 0, (int) strpos($jpeg, "\xFF\xDA"))."\xFF\xD9"],
            'a JPEG cut in its metadata' => [substr($jpeg, 0, 200)],
            'a JPEG with a marker no decoder reads' => [MetadataImageFixtures::jpeg(metadata: false, extra: MetadataImageFixtures::jpegSegment(0xF0, self::LEAK))],
            'a PNG header without a picture' => [substr(MetadataImageFixtures::png(), 0, 33)],
            'an empty WebP container' => ['RIFF'.pack('V', 4).'WEBP'],
            'a GIF header without a picture' => [substr(ImageFixtures::gif(1), 0, 19)],
            // Its frames would be lost if it were encoded again
            'an animation with metadata inside a frame' => ['RIFF'.pack('V', 4 + strlen($animation)).'WEBP'.$animation],
        ];
    }

    #[DataProvider('unreadable')]
    public function test_a_file_without_a_picture_or_that_cannot_be_cleaned_is_refused(string $contents): void
    {
        $this->assertRefused(UploadedImageRefusal::Unreadable, fn () => $this->cleaner()->check($contents));
    }

    public function test_the_refusal_of_a_file_that_cannot_be_read_says_what_to_do(): void
    {
        $refusal = $this->assertRefused(UploadedImageRefusal::Unreadable, fn () => $this->cleaner()->clean("\xFF\xD8\xFF\xD9"));

        $this->assertSame('No se ha podido leer esta imagen. Ábrela, guárdala de nuevo y vuelve a subirla.', $refusal->userMessage());
        $this->assertNull($refusal->getPrevious(), 'an exception of the decoder may quote the file');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function largePhotosTaken(): array
    {
        return [
            'JPEG of 48 megapixels' => [MetadataImageFixtures::jpegClaiming(8000, 6000)],
            'turned JPEG of 48 megapixels' => [MetadataImageFixtures::jpegClaiming(8000, 6000, orientation: 6)],
            'JPEG of a 50 megapixel phone' => [MetadataImageFixtures::jpegClaiming(8192, 6144)],
            'JPEG of a 64 megapixel phone' => [MetadataImageFixtures::jpegClaiming(9248, 6936)],
            'PNG of 24 megapixels' => [MetadataImageFixtures::pngClaiming(6000, 4000)],
        ];
    }

    #[DataProvider('largePhotosTaken')]
    public function test_the_photos_phones_take_are_within_the_limits(string $photo): void
    {
        $this->expectNotToPerformAssertions();

        $this->cleaner()->check($photo);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function tooLarge(): array
    {
        return [
            'JPEG' => [MetadataImageFixtures::jpegClaiming(10000, 6500), 'Esta imagen tiene demasiada resolución (el máximo es de 64 megapíxeles). Redúcela y vuelve a subirla.'],
            'PNG' => [MetadataImageFixtures::pngClaiming(5200, 5000), 'Esta imagen tiene demasiada resolución (el máximo es de 25 megapíxeles). Redúcela y vuelve a subirla.'],
        ];
    }

    #[DataProvider('tooLarge')]
    public function test_an_image_with_too_many_pixels_is_refused_with_its_limit(string $image, string $message): void
    {
        $refusal = $this->assertRefused(UploadedImageRefusal::TooManyPixels, fn () => $this->cleaner()->check($image));

        $this->assertSame($message, $refusal->userMessage());
    }

    public function test_the_size_the_decoder_reads_counts_when_it_is_larger(): void
    {
        // PHP takes the marker without length for a segment, skips the real frame and reads the small one
        $photo = MetadataImageFixtures::jpegClaiming(10000, 6500);
        $frame = (int) strpos($photo, "\xFF\xC0");
        $scan = (int) strpos($photo, "\xFF\xDA");
        $small = substr_replace(substr($photo, $frame, 19), pack('nn', 8, 8), 5, 4);
        $decoy = str_repeat("\x00", 0xFFC0 - ($scan - $frame) - 4).$small;
        $photo = substr($photo, 0, $frame)."\xFF\x01".substr($photo, $frame, $scan - $frame)
            .MetadataImageFixtures::jpegSegment(0xFE, $decoy).substr($photo, $scan);
        $size = getimagesizefromstring($photo);
        $this->assertIsArray($size);
        $this->assertSame([8, 8], [$size[0], $size[1]]);

        $this->assertRefused(UploadedImageRefusal::TooManyPixels, fn () => $this->cleaner()->check($photo));
    }

    /**
     * Small files the decoder would unpack into something far larger than they say.
     *
     * @return array<string, array{string}>
     */
    public static function decoys(): array
    {
        $frame = static fn (int $width, int $height): string => "\x2C".pack('vvvv', 0, 0, $width, $height)."\x00\x02\x02\x44\x01\x00";
        $screen = 'GIF89a'.pack('vv', 1, 1)."\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF";
        $png = MetadataImageFixtures::png(metadata: false);
        $withChunk = static fn (string $type, string $data): string => substr($png, 0, 33).MetadataImageFixtures::pngChunk($type, $data).substr($png, 33);

        return [
            'a GIF whose first frame is larger than its last' => [$screen.$frame(6000, 5000)."\x01".$frame(1, 1)."\x3B"],
            // Not taken for an animation because of the byte between frames, so every frame would be decoded
            'a GIF whose frames are too much together' => [$screen.$frame(5000, 4000)."\x01".$frame(5000, 4000)."\x3B"],
            'a PNG drawn on a huge canvas' => [$withChunk('caNv', pack('NNNN', 6000, 5000, 0, 0))],
            'a PNG with a huge virtual page' => [$withChunk('vpAg', pack('NN', 6000, 5000)."\x00")],
        ];
    }

    #[DataProvider('decoys')]
    public function test_everything_the_decoder_would_unpack_counts(string $image): void
    {
        $this->assertRefused(UploadedImageRefusal::TooManyPixels, fn () => $this->cleaner()->check($image));
    }

    public function test_the_frames_of_an_animation_do_not_add_up(): void
    {
        $this->expectNotToPerformAssertions();
        $frame = "\x2C".pack('vvvv', 0, 0, 5000, 4000)."\x00\x02\x02\x44\x01\x00";

        // An animation is stored as it is, never decoded
        $this->cleaner()->check('GIF89a'.pack('vv', 5000, 4000)."\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF".$frame.$frame."\x3B");
    }

    public function test_a_large_jpeg_needs_a_driver_that_decodes_it_smaller(): void
    {
        $gd = new UploadedImageCleaner(new GdDriver);

        $this->assertRefused(UploadedImageRefusal::TooManyPixels, static fn () => $gd->check(MetadataImageFixtures::jpegClaiming(8000, 6000)));
    }

    public function test_without_optimization_only_a_large_turned_photo_is_refused(): void
    {
        // An upright one is never decoded then, and a turned one would be decoded whole
        config(['images.optimization.enabled' => false]);

        $this->cleaner()->check(MetadataImageFixtures::jpegClaiming(8000, 6000));
        $this->assertRefused(UploadedImageRefusal::TooManyPixels, fn () => $this->cleaner()->check(MetadataImageFixtures::jpegClaiming(8000, 6000, orientation: 6)));
    }

    public function test_cleaning_never_decodes_a_large_photo_whole(): void
    {
        $this->assertRefused(UploadedImageRefusal::TooManyPixels, fn () => $this->cleaner()->clean(MetadataImageFixtures::jpegClaiming(8000, 6000, orientation: 6)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function animations(): array
    {
        return ['PNG' => [MetadataImageFixtures::animatedPng()], 'WebP' => [MetadataImageFixtures::animatedWebp()]];
    }

    #[DataProvider('animations')]
    public function test_an_animation_keeps_its_frames_and_loses_its_metadata(string $animation): void
    {
        $this->cleaner()->check($animation);
        $clean = $this->cleaner()->clean($animation);

        $this->assertStringNotContainsString(MetadataImageFixtures::CAMERA_MAKE, $clean);
        $this->assertTrue((new AnimatedImageDetector)->isAnimated($clean));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherFiles(): array
    {
        return [
            'SVG' => [ImageFixtures::svg()],
            'ICO' => [ImageFixtures::ico()],
            'GIF' => [ImageFixtures::gif(2)],
            'text' => ['Not an image'],
        ];
    }

    #[DataProvider('otherFiles')]
    public function test_files_it_does_not_clean_keep_their_bytes(string $contents): void
    {
        $this->cleaner()->check($contents);

        $this->assertSame($contents, $this->cleaner()->clean($contents));
    }

    private function cleaner(): UploadedImageCleaner
    {
        return new UploadedImageCleaner;
    }

    private function assertRefused(UploadedImageRefusal $reason, Closure $call): UploadedImageRefusedException
    {
        try {
            $call();
        } catch (UploadedImageRefusedException $e) {
            $this->assertSame($reason, $e->reason);

            return $e;
        }

        $this->fail('The image should have been refused.');
    }
}
