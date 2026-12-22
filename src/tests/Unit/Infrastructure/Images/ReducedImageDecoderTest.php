<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Images;

use App\Infrastructure\Images\ReducedImageDecoder;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Interfaces\ImageInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Images\MetadataImageFixtures;

/**
 * Core#1096: a JPEG is decoded near the size it is stored with, never smaller, so a photo of 48 megapixels
 * takes the memory of a small one.
 */
final class ReducedImageDecoderTest extends TestCase
{
    public function test_a_jpeg_is_decoded_smaller_but_never_under_the_size_asked_for(): void
    {
        $image = (new ReducedImageDecoder(new ImagickDriver))->decode($this->jpeg(1600, 1200), 300);

        $this->assertLessThanOrEqual(800, $image->width());
        $this->assertGreaterThanOrEqual(300, $image->width());
        $this->assertEqualsWithDelta(1600 / 1200, $image->width() / $image->height(), 0.01);
    }

    /**
     * The decoder rounds to the nearest eighth, which may be under the size asked for.
     */
    public function test_no_size_is_ever_decoded_under_the_one_asked_for(): void
    {
        $decoder = new ReducedImageDecoder(new ImagickDriver);

        foreach (range(310, 2510, 100) as $width) {
            $this->assertGreaterThanOrEqual(300, $decoder->decode($this->jpeg($width, 200), 300)->width(), $width.' pixels wide');
        }
    }

    public function test_a_panorama_is_decoded_smaller_too(): void
    {
        $image = (new ReducedImageDecoder(new ImagickDriver))->decode($this->jpeg(4000, 250), 300);

        $this->assertSize(500, 32, $image);
    }

    public function test_a_jpeg_under_the_size_asked_for_is_decoded_whole(): void
    {
        $this->assertSize(160, 120, (new ReducedImageDecoder(new ImagickDriver))->decode($this->jpeg(160, 120), 300));
    }

    public function test_any_other_image_and_driver_decode_it_whole(): void
    {
        $this->assertSize(1600, 1200, (new ReducedImageDecoder(new GdDriver))->decode($this->jpeg(1600, 1200), 300));
        $this->assertSize(
            MetadataImageFixtures::WIDTH,
            MetadataImageFixtures::HEIGHT,
            (new ReducedImageDecoder(new ImagickDriver))->decode(MetadataImageFixtures::png(), 8),
        );
    }

    public function test_the_picture_is_not_turned_on_its_own(): void
    {
        $this->assertSize(
            MetadataImageFixtures::WIDTH,
            MetadataImageFixtures::HEIGHT,
            (new ReducedImageDecoder(new ImagickDriver))->decode(MetadataImageFixtures::jpeg(orientation: 6), 300),
        );
    }

    private function assertSize(int $width, int $height, ImageInterface $image): void
    {
        $this->assertSame([$width, $height], [$image->width(), $image->height()]);
    }

    private function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}
