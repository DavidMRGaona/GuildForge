<?php

declare(strict_types=1);

namespace App\Infrastructure\Images;

use App\Infrastructure\Images\Metadata\ExifOrientation;
use App\Infrastructure\Images\Metadata\ImageMetadataContainer;
use App\Infrastructure\Images\Metadata\JpegMetadata;
use App\Infrastructure\Images\Metadata\PngMetadata;
use App\Infrastructure\Images\Metadata\UnreadableImageException;
use App\Infrastructure\Images\Metadata\WebpMetadata;
use Intervention\Image\Direction;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use Intervention\Image\Interfaces\EncoderInterface;
use Intervention\Image\Interfaces\ImageInterface;

/**
 * Takes away what a photo tells about where and with what it was taken (core#962): EXIF (GPS
 * included), IPTC and XMP, from JPEG, PNG and WebP, keeping the ICC colour profile. The type is
 * read from the bytes; any other type (SVG, ICO, GIF…) keeps its bytes.
 *
 * The segments or chunks holding metadata are cut out of the file, so the picture is not encoded
 * again. Only a still image whose EXIF orientation says it is stored turned or mirrored is
 * decoded, set upright and encoded again (it would be drawn wrong once its EXIF is gone); an
 * animated one keeps its frames and loses the orientation.
 */
final readonly class ImageMetadataStripper
{
    /** Quality of a JPEG or WebP encoded again only to set it upright: close to what cameras write */
    public const int UPRIGHT_QUALITY = 92;

    /** @var list<ImageMetadataContainer> */
    private array $formats;

    private ImageManager $images;

    public function __construct(
        ?DriverInterface $driver = null,
        private AnimatedImageDetector $animation = new AnimatedImageDetector,
    ) {
        $this->formats = [new JpegMetadata, new PngMetadata, new WebpMetadata];
        // The orientation is applied here, the same way with every driver
        $this->images = new ImageManager(
            $driver ?? (extension_loaded('imagick') ? new ImagickDriver : new GdDriver),
            autoOrientation: false,
        );
    }

    /**
     * Whether the bytes are of a type whose metadata this class removes.
     */
    public function supports(string $contents): bool
    {
        return $this->formatOf($contents) instanceof ImageMetadataContainer;
    }

    /**
     * The image upright and without metadata; the very same string when there is nothing to do or
     * the type is not supported.
     *
     * @throws UnreadableImageException when the structure of the file cannot be followed
     * @throws \Throwable when a turned image cannot be decoded or encoded again
     */
    public function clean(string $contents): string
    {
        $format = $this->formatOf($contents);

        if (! $format instanceof ImageMetadataContainer) {
            return $contents;
        }

        $orientation = $this->orientationOf($format, $contents);

        if ($orientation === ExifOrientation::UPRIGHT || $this->animation->isAnimated($contents)) {
            return $format->strip($contents);
        }

        $image = $this->upright($this->images->decodeBinary($contents), $contents);

        return $this->cleanEncoded((string) $image->encode($this->encoderFor($format)), $contents);
    }

    /**
     * An image a driver encoded from $original, without the metadata the driver may have copied
     * and with the colour profile of the original when the driver dropped it (GD always does).
     *
     * @throws UnreadableImageException
     */
    public function cleanEncoded(string $encoded, string $original): string
    {
        $format = $this->formatOf($encoded);

        if (! $format instanceof ImageMetadataContainer) {
            return $encoded;
        }

        $cleaned = $format->strip($encoded);
        $profile = $this->formatOf($original)?->iccProfile($original);

        return $profile !== null ? $format->withIccProfile($cleaned, $profile) : $cleaned;
    }

    /**
     * A decoded image set upright as the EXIF orientation of $original says (the driver is told
     * not to do it on its own).
     *
     * @throws UnreadableImageException
     */
    public function upright(ImageInterface $image, string $original): ImageInterface
    {
        $format = $this->formatOf($original);

        if (! $format instanceof ImageMetadataContainer) {
            return $image;
        }

        // Intervention rotates clockwise; HORIZONTAL mirrors left and right
        return match ($this->orientationOf($format, $original)) {
            2 => $image->flip(Direction::HORIZONTAL),
            3 => $image->rotate(180),
            4 => $image->flip(Direction::VERTICAL),
            5 => $image->rotate(90)->flip(Direction::HORIZONTAL),
            6 => $image->rotate(90),
            7 => $image->rotate(270)->flip(Direction::HORIZONTAL),
            8 => $image->rotate(270),
            default => $image,
        };
    }

    private function orientationOf(ImageMetadataContainer $format, string $contents): int
    {
        $exif = $format->exif($contents);

        return $exif === null ? ExifOrientation::UPRIGHT : ExifOrientation::of($exif);
    }

    private function encoderFor(ImageMetadataContainer $format): EncoderInterface
    {
        return match (true) {
            $format instanceof PngMetadata => new PngEncoder,
            $format instanceof WebpMetadata => new WebpEncoder(self::UPRIGHT_QUALITY),
            default => new JpegEncoder(self::UPRIGHT_QUALITY),
        };
    }

    private function formatOf(string $contents): ?ImageMetadataContainer
    {
        foreach ($this->formats as $format) {
            if ($format->matches($contents)) {
                return $format;
            }
        }

        return null;
    }
}
