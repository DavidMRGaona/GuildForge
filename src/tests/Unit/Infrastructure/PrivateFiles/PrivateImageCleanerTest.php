<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PrivateFiles;

use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Infrastructure\Images\ImageMetadataStripper;
use App\Infrastructure\Images\Metadata\ImageMetadataContainer;
use App\Infrastructure\PrivateFiles\PrivateImageCleaner;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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
        $this->assertRefused(PrivateFileRefusal::Unreadable, $this->fixture($contents), $kind);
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
            'a picture of another kind' => [MetadataImageFixtures::png(), PrivateFileKind::Jpeg],
        ];
    }

    public function test_a_photo_whose_cleaning_fails_is_refused_and_logged_without_its_contents(): void
    {
        $log = Log::spy();
        $format = $this->createStub(ImageMetadataContainer::class);
        $format->method('matches')->willReturn(true);
        $format->method('strip')->willThrowException(new RuntimeException('LeakyPhone at 40.25N'));

        $this->assertRefused(
            PrivateFileRefusal::Unreadable,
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

    public function test_a_photo_whose_structure_cannot_be_followed_has_the_same_limit(): void
    {
        // A segment running past the end: only the driver could still read it, by decoding it
        $photo = (string) file_get_contents($this->jpegClaimingFixture(6000, 5000));
        $scan = (int) strpos($photo, "\xFF\xDA");
        $broken = substr($photo, 0, $scan)."\xFF\xE5\xFF\xFFshort";

        $this->assertRefused(PrivateFileRefusal::TooManyPixels, $this->fixture($broken), PrivateFileKind::Jpeg);
    }

    public function test_an_upright_photo_has_no_limit_of_pixels(): void
    {
        $cleaned = (new PrivateImageCleaner)->clean($this->jpegClaimingFixture(8000, 6000), PrivateFileKind::Jpeg, self::MEGABYTE);

        $this->assertNoImageMetadata($cleaned);
    }

    public function test_the_maximum_applies_to_the_clean_photo_too(): void
    {
        $photo = $this->jpegFixture(orientation: 6);

        try {
            (new PrivateImageCleaner)->clean($photo, PrivateFileKind::Jpeg, 100);
            $this->fail('A clean photo over the maximum must be refused');
        } catch (PrivateFileRefusedException $e) {
            $this->assertSame(PrivateFileRefusal::TooLarge, $e->reason);
            $this->assertSame(100, $e->maxBytes);
        }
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
