<?php

declare(strict_types=1);

namespace App\Infrastructure\Images;

use App\Infrastructure\Images\Metadata\ExifOrientation;
use App\Infrastructure\Images\Metadata\ImageMetadataContainer;
use App\Infrastructure\Images\Metadata\JpegMetadata;
use App\Infrastructure\Images\Metadata\PngMetadata;
use App\Infrastructure\Images\Metadata\UnreadableImageException;
use App\Infrastructure\Images\Metadata\WebpMetadata;
use GdImage;
use Imagick;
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
use Throwable;

/**
 * Takes away what a photo tells about where and with what it was taken (core#962): EXIF (GPS
 * included), IPTC, XMP and comments, from JPEG, PNG and WebP, keeping the ICC colour profile. The
 * type is read from the bytes; any other type (SVG, ICO, GIF…) keeps its bytes.
 *
 * The segments or chunks holding metadata are cut out of the file, so the picture is not encoded
 * again. A still image is decoded and encoded again only when its EXIF orientation says it is
 * stored turned or mirrored (it would be drawn wrong once its EXIF is gone), or when its structure
 * cannot be followed but the driver can still read it: the driver's output is then cleaned the same
 * way, so a file the decoders accept never keeps its metadata. An animated image keeps its frames
 * and loses the orientation.
 */
final readonly class ImageMetadataStripper
{
    /** Quality of a JPEG or lossy WebP encoded again: close to what cameras write */
    public const int UPRIGHT_QUALITY = 92;

    /** @var list<ImageMetadataContainer> */
    private array $formats;

    private ImageManager $images;

    /**
     * @param  list<ImageMetadataContainer>|null  $formats  The structure readers (tests replace them)
     */
    public function __construct(
        ?DriverInterface $driver = null,
        private AnimatedImageDetector $animation = new AnimatedImageDetector,
        ?array $formats = null,
    ) {
        $this->formats = $formats ?? [new JpegMetadata, new PngMetadata, new WebpMetadata];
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
     * @throws Throwable when neither the structure nor the driver can read the image
     */
    public function clean(string $contents): string
    {
        $format = $this->formatOf($contents);

        if (! $format instanceof ImageMetadataContainer) {
            return $contents;
        }

        try {
            if ($this->animation->isAnimated($contents) || $this->orientationOf($format, $contents) === ExifOrientation::UPRIGHT) {
                return $format->strip($contents);
            }
        } catch (UnreadableImageException $e) {
            // Frames cannot be encoded again without losing them
            if ($this->animation->isAnimated($contents)) {
                throw $e;
            }
        }

        return $this->encodedAgain($format, $contents);
    }

    /**
     * An image a driver encoded from $original, without the metadata the driver may have copied
     * and with the colour profile of the original when the driver dropped it (GD always does) and
     * both are RGB.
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
        $profile = $this->rgbProfileOf($original);

        return $profile !== null && $format->isRgb($cleaned) ? $format->withIccProfile($cleaned, $profile) : $cleaned;
    }

    /**
     * A decoded image set upright as the EXIF orientation of $original says (the driver is told
     * not to do it on its own). When the structure of $original cannot be followed, the
     * orientation the driver read is used.
     */
    public function upright(ImageInterface $image, string $original): ImageInterface
    {
        // Intervention rotates clockwise; HORIZONTAL mirrors left and right
        return match ($this->orientationFor($image, $original)) {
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

    /**
     * The orientation clean() applies to $contents: 1 for animated, unsupported or unreadable
     * files. Orientations 5 to 8 swap width and height.
     */
    public function orientation(string $contents): int
    {
        $format = $this->formatOf($contents);

        if (! $format instanceof ImageMetadataContainer || $this->animation->isAnimated($contents)) {
            return ExifOrientation::UPRIGHT;
        }

        try {
            return $this->orientationOf($format, $contents);
        } catch (UnreadableImageException) {
            return ExifOrientation::UPRIGHT;
        }
    }

    /**
     * Whether clean() decodes the whole image, which takes memory in proportion to its pixels: a still
     * image stored turned or whose structure cannot be followed.
     */
    public function mustDecode(string $contents): bool
    {
        $format = $this->formatOf($contents);

        if (! $format instanceof ImageMetadataContainer || $this->animation->isAnimated($contents)) {
            return false;
        }

        try {
            return $this->orientationOf($format, $contents) !== ExifOrientation::UPRIGHT;
        } catch (UnreadableImageException) {
            return true;
        }
    }

    /**
     * A still image decoded, set upright, encoded in the same format and cleaned, whatever its structure:
     * nothing but what the driver read of the picture is left. Decodes the whole image.
     *
     * @throws Throwable when the type is not supported or the driver cannot read the image
     */
    public function encodeAgain(string $contents): string
    {
        $format = $this->formatOf($contents);

        if (! $format instanceof ImageMetadataContainer) {
            throw UnreadableImageException::because('uploaded', 'unsupported type');
        }

        return $this->encodedAgain($format, $contents);
    }

    private function encodedAgain(ImageMetadataContainer $format, string $contents): string
    {
        $image = $this->upright($this->images->decodeBinary($contents), $contents);

        return $this->cleanEncoded($this->encode($format, $image, $contents), $contents);
    }

    private function encode(ImageMetadataContainer $format, ImageInterface $image, string $original): string
    {
        if ($format instanceof WebpMetadata && $this->isLosslessWebp($format, $original)) {
            $native = $image->core()->native();

            if ($native instanceof GdImage) {
                ob_start();
                imagewebp($native, null, IMG_WEBP_LOSSLESS);

                return (string) ob_get_clean();
            }

            if ($native instanceof Imagick) {
                $copy = clone $native;
                $copy->setImageFormat('webp');
                $copy->setOption('webp:lossless', 'true');

                return $copy->getImageBlob();
            }
        }

        return (string) $image->encode($this->encoderFor($format));
    }

    private function isLosslessWebp(WebpMetadata $format, string $contents): bool
    {
        try {
            return $format->isLossless($contents);
        } catch (UnreadableImageException) {
            return false;
        }
    }

    private function orientationFor(ImageInterface $image, string $original): int
    {
        $format = $this->formatOf($original);

        if ($format instanceof ImageMetadataContainer) {
            try {
                return $this->orientationOf($format, $original);
            } catch (UnreadableImageException) {
                // What the driver read, below
            }
        }

        try {
            // The second one is what Imagick read, kept by the library when it is told not to turn the image: an
            // image decoded already reduced (ReducedImageDecoder) has no EXIF of its own
            $orientation = $image->exif('IFD0.Orientation') ?? $image->core()->meta()->get('originalImageOrientation');
        } catch (Throwable) {
            return ExifOrientation::UPRIGHT;
        }

        return is_int($orientation) && $orientation >= 1 && $orientation <= 8 ? $orientation : ExifOrientation::UPRIGHT;
    }

    /**
     * The ICC profile of $original when it describes an RGB space; null when it has none, it
     * cannot be read or it is of another space (CMYK, grey…).
     */
    private function rgbProfileOf(string $original): ?string
    {
        try {
            $profile = $this->formatOf($original)?->iccProfile($original);
        } catch (UnreadableImageException) {
            return null;
        }

        // The colour space of the data, at bytes 16 to 19 of the profile header
        return $profile !== null && substr($profile, 16, 4) === 'RGB ' ? $profile : null;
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
