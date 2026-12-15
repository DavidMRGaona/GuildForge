<?php

declare(strict_types=1);

namespace App\Infrastructure\Images\Metadata;

/**
 * Reads the orientation tag (0x0112) of the first image directory of an EXIF block. Anything
 * missing, malformed or out of range is orientation 1: the picture is drawn as stored.
 */
final class ExifOrientation
{
    public const int UPRIGHT = 1;

    private const int TAG = 0x0112;

    private const int TYPE_SHORT = 3;

    private const int TYPE_LONG = 4;

    public static function of(string $exif): int
    {
        if (str_starts_with($exif, "Exif\x00\x00")) {
            $exif = substr($exif, 6);
        }

        $length = strlen($exif);

        if ($length < 8) {
            return self::UPRIGHT;
        }

        $littleEndian = match (substr($exif, 0, 2)) {
            'II' => true,
            'MM' => false,
            default => null,
        };

        if ($littleEndian === null || self::uint16($exif, 2, $littleEndian) !== 42) {
            return self::UPRIGHT;
        }

        $directory = self::uint32($exif, 4, $littleEndian);

        if ($directory + 2 > $length) {
            return self::UPRIGHT;
        }

        $entries = self::uint16($exif, $directory, $littleEndian);

        for ($index = 0; $index < $entries; $index++) {
            $entry = $directory + 2 + 12 * $index;

            if ($entry + 12 > $length) {
                break;
            }

            if (self::uint16($exif, $entry, $littleEndian) !== self::TAG) {
                continue;
            }

            $value = match (self::uint16($exif, $entry + 2, $littleEndian)) {
                self::TYPE_SHORT => self::uint16($exif, $entry + 8, $littleEndian),
                self::TYPE_LONG => self::uint32($exif, $entry + 8, $littleEndian),
                default => self::UPRIGHT,
            };

            return $value >= 1 && $value <= 8 ? $value : self::UPRIGHT;
        }

        return self::UPRIGHT;
    }

    private static function uint16(string $bytes, int $offset, bool $littleEndian): int
    {
        $value = unpack($littleEndian ? 'v' : 'n', $bytes, $offset);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }

    private static function uint32(string $bytes, int $offset, bool $littleEndian): int
    {
        $value = unpack($littleEndian ? 'V' : 'N', $bytes, $offset);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }
}
