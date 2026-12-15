<?php

declare(strict_types=1);

namespace App\Infrastructure\Images\Metadata;

/**
 * PNG as a sequence of chunks.
 *
 * Critical chunks (upper-case first letter) always stay. Of the ancillary ones, which decoders
 * may ignore by definition, only those that change how the picture is drawn stay: transparency,
 * gamma, chromaticities, colour profile and spaces, significant bits, background, physical size,
 * histogram, suggested palettes, HDR information and the APNG frames. The rest go: eXIf (EXIF with
 * GPS), tEXt, zTXt and iTXt (comments, XMP, raw IPTC and EXIF profiles), tIME and private chunks.
 * Anything after IEND goes too.
 */
final class PngMetadata implements ImageMetadataContainer
{
    private const string FORMAT = 'PNG';

    private const string SIGNATURE = "\x89PNG\r\n\x1A\n";

    /** Largest colour profile inflated: real ones are a few kilobytes, a few hundred at most */
    private const int MAX_PROFILE_BYTES = 4 << 20;

    private const array KEPT_ANCILLARY_CHUNKS = [
        'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'bKGD', 'pHYs', 'hIST', 'sPLT',
        'cICP', 'mDCv', 'cLLi', 'acTL', 'fcTL', 'fdAT',
    ];

    public function matches(string $contents): bool
    {
        return str_starts_with($contents, self::SIGNATURE);
    }

    public function strip(string $contents): string
    {
        $parts = [self::SIGNATURE];
        $removed = false;

        $end = $this->walk($contents, static function (string $type, int $start, int $end) use (&$parts, &$removed, $contents): void {
            if (self::isKept($type)) {
                $parts[] = substr($contents, $start, $end - $start);
            } else {
                $removed = true;
            }
        });

        if (! $removed && $end === strlen($contents)) {
            return $contents;
        }

        return implode('', $parts);
    }

    public function exif(string $contents): ?string
    {
        $exif = null;

        $this->walk($contents, static function (string $type, int $start, int $end) use (&$exif, $contents): void {
            if ($exif === null && $type === 'eXIf') {
                $exif = substr($contents, $start + 8, $end - $start - 12);
            }
        });

        return $exif;
    }

    public function iccProfile(string $contents): ?string
    {
        $profile = null;

        $this->walk($contents, static function (string $type, int $start, int $end) use (&$profile, $contents): void {
            if ($profile !== null || $type !== 'iCCP') {
                return;
            }

            // Profile name, a null byte, the compression method, then the zlib stream
            $data = substr($contents, $start + 8, $end - $start - 12);
            $nameEnd = strpos($data, "\x00");

            if ($nameEnd === false) {
                return;
            }

            $inflated = @gzuncompress(substr($data, $nameEnd + 2), self::MAX_PROFILE_BYTES);
            $profile = is_string($inflated) && $inflated !== '' ? $inflated : null;
        });

        return $profile;
    }

    public function isRgb(string $contents): bool
    {
        $colourType = null;

        $this->walk($contents, static function (string $type, int $start, int $end) use (&$colourType, $contents): void {
            if ($colourType === null && $type === 'IHDR' && $end - $start >= 25) {
                // Width (4), height (4), bit depth (1), then the colour type
                $colourType = ord($contents[$start + 17]);
            }
        });

        // Truecolour, palette (always RGB entries) and truecolour with alpha; 0 and 4 are grey
        return in_array($colourType, [2, 3, 6], true);
    }

    public function withIccProfile(string $contents, string $profile): string
    {
        if ($profile === '' || $this->iccProfile($contents) !== null) {
            return $contents;
        }

        $compressed = gzcompress($profile);

        if ($compressed === false) {
            throw UnreadableImageException::because(self::FORMAT, 'colour profile could not be compressed');
        }

        $parts = [self::SIGNATURE];

        $this->walk($contents, static function (string $type, int $start, int $end) use (&$parts, $contents, $compressed): void {
            // An embedded profile replaces the sRGB chunk: the two must not be together
            if ($type === 'sRGB') {
                return;
            }

            $parts[] = substr($contents, $start, $end - $start);

            if ($type === 'IHDR') {
                $parts[] = self::chunk('iCCP', "ICC profile\x00\x00".$compressed);
            }
        });

        return implode('', $parts);
    }

    private static function isKept(string $type): bool
    {
        // Bit 5 of the first letter clear: a critical chunk
        return (ord($type[0]) & 0x20) === 0 || in_array($type, self::KEPT_ANCILLARY_CHUNKS, true);
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    /**
     * Calls $chunk for every chunk up to IEND and returns where the image ends.
     *
     * @param  callable(string $type, int $start, int $end): void  $chunk
     *
     * @throws UnreadableImageException
     */
    private function walk(string $contents, callable $chunk): int
    {
        if (! $this->matches($contents)) {
            throw UnreadableImageException::because(self::FORMAT, 'missing signature');
        }

        $length = strlen($contents);
        $offset = strlen(self::SIGNATURE);

        while ($offset < $length) {
            if ($offset + 12 > $length) {
                throw UnreadableImageException::because(self::FORMAT, 'chunk header past the end');
            }

            $size = unpack('N', $contents, $offset);
            $size = is_array($size) && is_int($size[1] ?? null) ? $size[1] : -1;
            $end = $offset + 12 + $size;

            if ($size < 0 || $end > $length) {
                throw UnreadableImageException::because(self::FORMAT, 'chunk past the end');
            }

            $type = substr($contents, $offset + 4, 4);

            if (preg_match('/^[A-Za-z]{4}$/', $type) !== 1) {
                throw UnreadableImageException::because(self::FORMAT, 'invalid chunk type');
            }

            $chunk($type, $offset, $end);
            $offset = $end;

            if ($type === 'IEND') {
                return $offset;
            }
        }

        return $length;
    }
}
