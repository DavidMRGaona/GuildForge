<?php

declare(strict_types=1);

namespace App\Infrastructure\Images;

use Imagick;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use Intervention\Image\Interfaces\ImageInterface;
use Throwable;

/**
 * Decodes an image that is going to be made smaller anyway (core#1096). A JPEG is stored in blocks of 8 × 8
 * pixels its decoder can hand over already reduced, so a photo of 48 megapixels takes some 210 MB instead
 * of 640 (1150 if it is turned). Only Imagick offers it, and only for JPEG: the rest is decoded whole.
 */
final readonly class ReducedImageDecoder
{
    private ImageManager $images;

    public function __construct(private DriverInterface $driver)
    {
        // The orientation is applied by ImageMetadataStripper, the same way with every driver
        $this->images = new ImageManager($driver, autoOrientation: false);
    }

    public static function reducesJpegWith(DriverInterface $driver): bool
    {
        return $driver instanceof ImagickDriver;
    }

    /**
     * @param  int  $side  the longest side the image will be stored with: it is never decoded smaller than that
     *
     * @throws Throwable when the driver cannot read the image
     */
    public function decode(string $contents, int $side): ImageInterface
    {
        if ($side < 1 || ! self::reducesJpegWith($this->driver) || ! str_starts_with($contents, "\xFF\xD8\xFF")) {
            return $this->images->decodeBinary($contents);
        }

        // The size the decoder itself reads, from the headers only
        $header = new Imagick;
        $header->pingImageBlob($contents);
        [$width, $height] = [$header->getImageWidth(), $header->getImageHeight()];
        $longest = max($width, $height);

        // Asked for a larger size the decoder would enlarge the picture
        if ($longest <= $side) {
            return $this->images->decodeBinary($contents);
        }

        $imagick = new Imagick;
        // The decoder reduces to eighths and takes the nearest one: asked for the first that is not under the size
        $eighths = (int) ceil(8 * $side / $longest);
        $imagick->setOption('jpeg:size', (int) ceil($width * $eighths / 8).'x'.(int) ceil($height * $eighths / 8));
        $imagick->readImageBlob($contents);

        return $this->images->decode($imagick);
    }
}
