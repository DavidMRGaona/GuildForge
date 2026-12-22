<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PrivateFiles;

use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Infrastructure\Images\AnimatedImageDetector;
use App\Infrastructure\Images\ImageMetadataStripper;
use App\Infrastructure\Images\Metadata\ImageMetadataContainer;
use App\Infrastructure\PrivateFiles\PrivateImageCleaner;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Images\ImageFixtures;
use Tests\Support\Images\MetadataImageFixtures;
use Tests\Support\PrivateFiles\PrivateFileFixtures;
use Tests\TestCase;

final class PrivateImageCleanerTest extends TestCase
{
    use PrivateFileFixtures;

    private const int MEGABYTE = 1024 * 1024;

    protected function tearDown(): void
    {
        $this->removePrivateFileFixtures();

        parent::tearDown();
    }

    public function test_an_upright_photo_loses_its_metadata_without_being_encoded_again(): void
    {
        $cleaner = new PrivateImageCleaner;

        $this->assertSame(MetadataImageFixtures::jpeg(metadata: false), $cleaner->clean($this->jpegFixture(), PrivateFileKind::Jpeg, self::MEGABYTE));
        $this->assertSame(MetadataImageFixtures::png(metadata: false), $cleaner->clean($this->pngFixture(), PrivateFileKind::Png, self::MEGABYTE));
        $this->assertSame(MetadataImageFixtures::webp(metadata: false), $cleaner->clean($this->webpFixture(), PrivateFileKind::Webp, self::MEGABYTE));
    }

    public function test_an_embedded_thumbnail_goes(): void
    {
        $photo = $this->fixture(MetadataImageFixtures::jpeg(trailer: 'motion-video', extra: MetadataImageFixtures::jpegSegment(0xE0, "JFXX\x00\x10embedded-thumbnail")));

        $cleaned = (new PrivateImageCleaner)->clean($photo, PrivateFileKind::Jpeg, self::MEGABYTE);

        $this->assertStringNotContainsString('embedded-thumbnail', $cleaned);
        $this->assertStringNotContainsString('motion-video', $cleaned);
    }

    /**
     * What a phone held upright writes: the picture lying down and an orientation that says so.
     */
    #[DataProvider('turned')]
    public function test_a_turned_photo_is_set_upright(int $orientation, int $markX, int $markY): void
    {
        $cleaned = (new PrivateImageCleaner)->clean($this->jpegFixture(orientation: $orientation), PrivateFileKind::Jpeg, self::MEGABYTE);

        $this->assertNoImageMetadata($cleaned);
        $image = imagecreatefromstring($cleaned);
        $this->assertNotFalse($image);
        $this->assertSame([MetadataImageFixtures::HEIGHT, MetadataImageFixtures::WIDTH], [imagesx($image), imagesy($image)]);
        // The red corner is where the person saw it
        $colour = imagecolorsforindex($image, (int) imagecolorat($image, $markX, $markY));
        $this->assertGreaterThan(200, $colour['red']);
        $this->assertLessThan(60, $colour['blue']);
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function turned(): array
    {
        return [
            'a quarter turn right' => [6, MetadataImageFixtures::HEIGHT - 5, 4],
            'a quarter turn left' => [8, 4, MetadataImageFixtures::WIDTH - 5],
        ];
    }

    #[DataProvider('damaged')]
    public function test_a_file_that_is_no_picture_is_refused(string $contents, PrivateFileKind $kind): void
    {
        $this->assertRefused(PrivateFileRefusal::UnreadableImage, $this->fixture($contents), $kind);
    }

    /**
     * @return array<string, array{string, PrivateFileKind}>
     */
    public static function damaged(): array
    {
        return [
            // Nothing to follow and nothing to remove: the metadata reader alone would hand it back as it is
            'a JPEG signature and text' => ["\xFF\xD8\xFF\x00".str_repeat('GPS 40.25N ', 20), PrivateFileKind::Jpeg],
            'a PNG cut in its header' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDR", PrivateFileKind::Png],
            'an empty WebP container' => ['RIFF'.pack('V', 4).'WEBP', PrivateFileKind::Webp],
            'a JPEG header without a picture' => [substr(MetadataImageFixtures::jpeg(), 0, (int) strpos(MetadataImageFixtures::jpeg(), "\xFF\xDA"))."\xFF\xD9", PrivateFileKind::Jpeg],
            'a JPEG cut short' => [substr(MetadataImageFixtures::jpeg(), 0, -40), PrivateFileKind::Jpeg],
            'a PNG header without a picture' => [substr(ImageFixtures::png(), 0, 33).MetadataImageFixtures::pngChunk('IEND', ''), PrivateFileKind::Png],
            'a PNG cut short' => [self::cut(MetadataImageFixtures::png()), PrivateFileKind::Png],
            'a PNG with a damaged picture' => [self::damagedPng(), PrivateFileKind::Png],
            'a WebP header without a picture' => ['RIFF'.pack('V', 22).'WEBP'.MetadataImageFixtures::riffChunk('VP8X', str_repeat("\x00", 10)), PrivateFileKind::Webp],
            'a WebP cut short' => [self::cut(MetadataImageFixtures::webp()), PrivateFileKind::Webp],
            'a picture of another kind' => [MetadataImageFixtures::png(), PrivateFileKind::Jpeg],
        ];
    }

    public function test_a_photo_without_an_end_says_what_to_do_and_leaves_a_warning_without_its_contents(): void
    {
        $log = Log::spy();
        $photo = substr(MetadataImageFixtures::jpeg(), 0, -2);

        $refusal = $this->assertRefused(PrivateFileRefusal::UnreadableImage, $this->fixture($photo), PrivateFileKind::Jpeg);

        $this->assertSame('No se ha podido leer esta imagen. Ábrela, guárdala de nuevo y vuelve a subirla.', $refusal->userMessage());
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === ['kind' => 'jpeg', 'bytes' => strlen($photo)],
        );
    }

    public function test_a_photo_whose_cleaning_fails_is_refused_and_logged_without_its_contents(): void
    {
        $log = Log::spy();
        $format = $this->createStub(ImageMetadataContainer::class);
        $format->method('matches')->willReturn(true);
        $format->method('strip')->willThrowException(new RuntimeException('LeakyPhone at 40.25N'));

        $this->assertRefused(
            PrivateFileRefusal::UnreadableImage,
            $this->jpegFixture(),
            PrivateFileKind::Jpeg,
            new PrivateImageCleaner(new ImageMetadataStripper(formats: [$format])),
        );

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'LeakyPhone')
                && $context['exception'] === RuntimeException::class
                && $context['kind'] === 'jpeg',
        );
    }

    public function test_a_photo_too_large_to_be_turned_is_refused_before_it_is_decoded(): void
    {
        $refusal = $this->assertRefused(PrivateFileRefusal::TooManyPixels, $this->jpegClaimingFixture(6000, 5000, orientation: 6), PrivateFileKind::Jpeg);

        $this->assertSame(
            'Esta foto tiene demasiada resolución para ponerla derecha (el máximo es de 25 megapíxeles). Redúcela y vuelve a subirla.',
            $refusal->userMessage(),
        );
    }

    public function test_a_photo_whose_size_readers_disagree_about_is_refused(): void
    {
        $photo = MetadataImageFixtures::jpeg(orientation: 6);
        $frame = (int) strpos($photo, "\xFF\xC0");
        $scan = (int) strpos($photo, "\xFF\xDA");
        $small = substr_replace(substr($photo, $frame, 19), pack('nn', 8, 8), 5, 4);
        // PHP takes the marker without length for a segment, skips the real frame and reads the small one
        $decoy = str_repeat("\x00", 0xFFC0 - ($scan - $frame) - 4).$small;
        $photo = substr($photo, 0, $frame)."\xFF\x01".substr($photo, $frame, $scan - $frame)
            .MetadataImageFixtures::jpegSegment(0xFE, $decoy).substr($photo, $scan);
        $size = getimagesizefromstring($photo);
        $this->assertIsArray($size);
        $this->assertSame([8, 8], [$size[0], $size[1]]);

        $this->assertRefused(PrivateFileRefusal::UnreadableImage, $this->fixture($photo), PrivateFileKind::Jpeg);
    }

    public function test_a_photo_with_two_frame_headers_is_refused(): void
    {
        $photo = MetadataImageFixtures::jpeg();
        $frame = (int) strpos($photo, "\xFF\xC0");

        $this->assertRefused(PrivateFileRefusal::UnreadableImage, $this->fixture(substr_replace($photo, substr($photo, $frame, 19), $frame, 0)), PrivateFileKind::Jpeg);
    }

    public function test_an_upright_photo_has_no_limit_of_pixels(): void
    {
        // A whole picture of 26 megapixels, one byte each
        $image = imagecreate(5200, 5000);
        imagecolorallocate($image, 200, 200, 200);
        ob_start();
        imagepng($image, null, 1);
        $picture = (string) ob_get_clean();
        $this->assertGreaterThan(PrivateFileRules::MAX_TURNED_PIXELS, imagesx($image) * imagesy($image));

        $this->assertSame($picture, (new PrivateImageCleaner)->clean($this->fixture($picture), PrivateFileKind::Png, self::MEGABYTE));
    }

    /**
     * Something the cleaning does not take away and the store cannot tell apart from the picture.
     */
    #[DataProvider('unrecognised')]
    public function test_an_image_with_anything_that_is_not_the_picture_after_cleaning_is_refused(string $contents, PrivateFileKind $kind): void
    {
        $this->assertRefused(PrivateFileRefusal::UnreadableImage, $this->fixture($contents), $kind);
    }

    /**
     * @return array<string, array{string, PrivateFileKind}>
     */
    public static function unrecognised(): array
    {
        $jpeg = MetadataImageFixtures::jpeg(metadata: false);
        $open = substr($jpeg, 0, -2);
        $segment = static fn (int $marker): string => MetadataImageFixtures::jpeg(metadata: false, extra: MetadataImageFixtures::jpegSegment($marker, 'LeakyPhone'));
        $png = MetadataImageFixtures::png(metadata: false);
        $chunk = static fn (string $type, string $data): string => substr($png, 0, 33).MetadataImageFixtures::pngChunk($type, $data).substr($png, 33);
        $frame = str_repeat("\x00", 16).substr(ImageFixtures::webp(), 12).MetadataImageFixtures::riffChunk('XMP ', 'LeakyPhone');
        $animation = MetadataImageFixtures::riffChunk('VP8X', "\x02".str_repeat("\x00", 9))
            .MetadataImageFixtures::riffChunk('ANIM', str_repeat("\x00", 6))
            .MetadataImageFixtures::riffChunk('ANMF', $frame).MetadataImageFixtures::riffChunk('ANMF', $frame);

        return [
            'JPEG without an end and data after it' => [$open.'LeakyPhone', PrivateFileKind::Jpeg],
            'JPEG without an end and another photo after it' => [$open.MetadataImageFixtures::jpeg(), PrivateFileKind::Jpeg],
            'JPEG with a reserved marker' => [$segment(0x02), PrivateFileKind::Jpeg],
            'JPEG with an extension marker' => [$segment(0xF0), PrivateFileKind::Jpeg],
            'JPEG with data after a table' => [MetadataImageFixtures::jpeg(metadata: false, extra: MetadataImageFixtures::jpegSegment(0xDB, "\x00".str_repeat("\x01", 64).'LeakyPhone')), PrivateFileKind::Jpeg],
            'PNG with a named palette' => [$chunk('sPLT', "LeakyPhone\x00\x08".str_repeat("\x01", 6)), PrivateFileKind::Png],
            'PNG with an unknown critical chunk' => [$chunk('LEAK', 'LeakyPhone'), PrivateFileKind::Png],
            'PNG with frames of no animation' => [$chunk('fdAT', 'LeakyPhone'), PrivateFileKind::Png],
            'PNG with a chunk longer than it can be' => [$chunk('pHYs', str_repeat("\x00", 9).'LeakyPhone'), PrivateFileKind::Png],
            'WebP with metadata inside a frame' => ['RIFF'.pack('V', 4 + strlen($animation)).'WEBP'.$animation, PrivateFileKind::Webp],
        ];
    }

    #[DataProvider('floods')]
    public function test_a_file_made_of_countless_parts_is_refused_without_reading_them_all(string $part): void
    {
        $file = $this->fixture("\xFF\xD8".str_repeat($part, intdiv(9 * self::MEGABYTE, strlen($part))));
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->assertRefused(PrivateFileRefusal::UnreadableImage, $file, PrivateFileKind::Jpeg);

        $this->assertLessThan(48 * self::MEGABYTE, memory_get_peak_usage() - $before);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function floods(): array
    {
        return [
            'markers without length' => ["\xFF\x01"],
            'restart intervals' => ["\xFF\xDD\x00\x04\x00\x00"],
            'long Adobe segments' => [MetadataImageFixtures::jpegSegment(0xEE, "Adobe\x00\x64\x00\x00\x00\x00\x01LeakyPhone")],
            'comments' => ["\xFF\xFE\x00\x02"],
        ];
    }

    #[DataProvider('animations')]
    public function test_an_animated_image_keeps_its_frames_and_loses_its_metadata(string $animation, PrivateFileKind $kind): void
    {
        $cleaned = (new PrivateImageCleaner)->clean($this->fixture($animation), $kind, self::MEGABYTE);

        $this->assertNoImageMetadata($cleaned);
        $this->assertTrue((new AnimatedImageDetector)->isAnimated($cleaned));
    }

    /**
     * @return array<string, array{string, PrivateFileKind}>
     */
    public static function animations(): array
    {
        return [
            'PNG' => [MetadataImageFixtures::animatedPng(), PrivateFileKind::Png],
            'WebP' => [MetadataImageFixtures::animatedWebp(), PrivateFileKind::Webp],
        ];
    }

    #[DataProvider('variants')]
    public function test_ordinary_ways_of_writing_an_image_are_taken(string $contents, PrivateFileKind $kind): void
    {
        $cleaned = (new PrivateImageCleaner)->clean($this->fixture($contents), $kind, self::MEGABYTE);

        $this->assertNoImageMetadata($cleaned);
        $this->assertNotFalse(imagecreatefromstring($cleaned));
    }

    /**
     * @return array<string, array{string, PrivateFileKind}>
     */
    public static function variants(): array
    {
        return [
            'progressive JPEG' => [MetadataImageFixtures::jpeg(progressive: true), PrivateFileKind::Jpeg],
            'turned progressive JPEG' => [MetadataImageFixtures::jpeg(orientation: 8, progressive: true), PrivateFileKind::Jpeg],
            'JPEG as phones write it, with a video after it' => [MetadataImageFixtures::jpeg(trailer: 'LeakyPhone video', app0: false), PrivateFileKind::Jpeg],
            'JPEG with an Adobe segment' => [MetadataImageFixtures::jpeg(extra: MetadataImageFixtures::jpegSegment(0xEE, "Adobe\x00\x64\x00\x00\x00\x00\x01")), PrivateFileKind::Jpeg],
            'JPEG with the longer Adobe segment image editors write' => [MetadataImageFixtures::jpeg(extra: MetadataImageFixtures::jpegSegment(0xEE, "Adobe\x00\x64\x00\x00\x00\x00\x01LeakyPhone")), PrivateFileKind::Jpeg],
            'JPEG with fill bytes' => [MetadataImageFixtures::jpeg(extra: "\xFF\xFF"), PrivateFileKind::Jpeg],
            'simple WebP' => [ImageFixtures::webp(), PrivateFileKind::Webp],
            'lossless WebP' => [MetadataImageFixtures::webp(lossless: true), PrivateFileKind::Webp],
            'turned lossless WebP' => [MetadataImageFixtures::webp(orientation: 6, lossless: true), PrivateFileKind::Webp],
        ];
    }

    public function test_a_photo_that_outgrows_the_maximum_once_upright_says_so(): void
    {
        $photo = $this->jpegFixture(orientation: 6);

        try {
            (new PrivateImageCleaner)->clean($photo, PrivateFileKind::Jpeg, 100);
            $this->fail('A clean photo over the maximum must be refused');
        } catch (PrivateFileRefusedException $e) {
            $this->assertSame(PrivateFileRefusal::TooLargeOnceUpright, $e->reason);
            $this->assertSame(100, $e->maxBytes);
        }

        $this->assertSame(
            'Al poner derecha esta foto, el fichero pasa de 10 MB. Redúcela y vuelve a subirla.',
            (new PrivateFileRefusedException(PrivateFileRefusal::TooLargeOnceUpright, maxBytes: PrivateFileRules::MAX_BYTES))->userMessage(),
        );
    }

    private static function cut(string $contents): string
    {
        return substr($contents, 0, (int) (strlen($contents) * 0.6));
    }

    private static function damagedPng(): string
    {
        $png = MetadataImageFixtures::png();
        $data = (int) strpos($png, 'IDAT') + 8;
        $png[$data] = chr(ord($png[$data]) ^ 0xFF);

        return $png;
    }

    private function assertRefused(PrivateFileRefusal $reason, string $path, PrivateFileKind $kind, PrivateImageCleaner $cleaner = new PrivateImageCleaner): PrivateFileRefusedException
    {
        try {
            $cleaner->clean($path, $kind, self::MEGABYTE);
        } catch (PrivateFileRefusedException $e) {
            $this->assertSame($reason, $e->reason);

            return $e;
        }

        $this->fail('The image should have been refused.');
    }
}
