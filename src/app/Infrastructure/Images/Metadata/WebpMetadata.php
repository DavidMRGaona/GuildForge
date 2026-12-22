<?php

declare(strict_types=1);

namespace App\Infrastructure\Images\Metadata;

/**
 * WebP as a RIFF container of chunks.
 *
 * Only the chunks that draw the picture stay: VP8X, ICCP, ANIM, ANMF, ALPH, VP8 and VP8L. EXIF,
 * XMP and unknown chunks go, their flags are cleared in VP8X and the RIFF size is written again.
 * Anything after the RIFF container goes too.
 */
final class WebpMetadata implements ImageMetadataContainer
{
    private const string FORMAT = 'WebP';

    private const array KEPT_CHUNKS = ['VP8X', 'ICCP', 'ANIM', 'ANMF', 'ALPH', 'VP8 ', 'VP8L'];

    private const int FLAG_ICC = 0x20;

    private const int FLAG_ALPHA = 0x10;

    private const int FLAG_EXIF = 0x08;

    private const int FLAG_XMP = 0x04;

    public function matches(string $contents): bool
    {
        return strlen($contents) >= 12 && str_starts_with($contents, 'RIFF') && substr($contents, 8, 4) === 'WEBP';
    }

    public function strip(string $contents): string
    {
        $chunks = [];
        $removed = false;

        $end = $this->walk($contents, static function (string $fourCc, int $start, int $end) use (&$chunks, &$removed, $contents): void {
            if (in_array($fourCc, self::KEPT_CHUNKS, true)) {
                $chunks[] = substr($contents, $start, $end - $start);
            } else {
                $removed = true;
            }
        });

        if (! $removed && $end === strlen($contents)) {
            return $contents;
        }

        if (isset($chunks[0]) && str_starts_with($chunks[0], 'VP8X') && strlen($chunks[0]) > 8) {
            $chunks[0][8] = chr(ord($chunks[0][8]) & ~(self::FLAG_EXIF | self::FLAG_XMP));
        }

        return $this->container($chunks);
    }

    public function exif(string $contents): ?string
    {
        $exif = $this->payloadOf($contents, 'EXIF');

        // Some writers keep the JPEG "Exif\0\0" header before the TIFF block
        return $exif !== null && str_starts_with($exif, "Exif\x00\x00") ? substr($exif, 6) : $exif;
    }

    public function iccProfile(string $contents): ?string
    {
        $profile = $this->payloadOf($contents, 'ICCP');

        return $profile === '' ? null : $profile;
    }

    public function isRgb(string $contents): bool
    {
        // WebP pictures are always RGB (with or without alpha)
        return $this->matches($contents);
    }

    /**
     * Whether the picture is coded without loss (a VP8L bitstream), so it is encoded again the same way.
     *
     * @throws UnreadableImageException
     */
    public function isLossless(string $contents): bool
    {
        return $this->payloadOf($contents, 'VP8L') !== null;
    }

    public function withIccProfile(string $contents, string $profile): string
    {
        if ($profile === '' || $this->iccProfile($contents) !== null) {
            return $contents;
        }

        $chunks = [];

        $this->walk($contents, static function (string $fourCc, int $start, int $end) use (&$chunks, $contents): void {
            $chunks[] = substr($contents, $start, $end - $start);
        });

        if ($chunks === []) {
            throw UnreadableImageException::because(self::FORMAT, 'no chunk to draw');
        }

        $icc = $this->chunk('ICCP', $profile);

        if (str_starts_with($chunks[0], 'VP8X')) {
            $chunks[0][8] = chr(ord($chunks[0][8]) | self::FLAG_ICC);
            array_splice($chunks, 1, 0, [$icc]);

            return $this->container($chunks);
        }

        // The simple format has no room for a profile: it becomes the extended one
        [$width, $height, $alpha] = $this->canvas($chunks[0]);
        $header = chr(self::FLAG_ICC | ($alpha ? self::FLAG_ALPHA : 0))."\x00\x00\x00"
            .$this->uint24($width - 1).$this->uint24($height - 1);

        return $this->container([$this->chunk('VP8X', $header), $icc, ...$chunks]);
    }

    /**
     * Size of the picture of a simple WebP, from its VP8 or VP8L bitstream.
     *
     * @return array{int, int, bool}
     *
     * @throws UnreadableImageException
     */
    public function canvas(string $chunk): array
    {
        $fourCc = substr($chunk, 0, 4);
        $payload = substr($chunk, 8);

        if ($fourCc === 'VP8 ' && strlen($payload) >= 10 && substr($payload, 3, 3) === "\x9D\x01\x2A") {
            $size = unpack('v2', $payload, 6);

            if (is_array($size) && is_int($size[1] ?? null) && is_int($size[2] ?? null)) {
                return [$size[1] & 0x3FFF, $size[2] & 0x3FFF, false];
            }
        }

        if ($fourCc === 'VP8L' && strlen($payload) >= 5 && $payload[0] === "\x2F") {
            $bits = unpack('V', $payload, 1);

            if (is_array($bits) && is_int($bits[1] ?? null)) {
                return [($bits[1] & 0x3FFF) + 1, (($bits[1] >> 14) & 0x3FFF) + 1, (($bits[1] >> 28) & 1) === 1];
            }
        }

        throw UnreadableImageException::because(self::FORMAT, 'unknown bitstream');
    }

    private function payloadOf(string $contents, string $wanted): ?string
    {
        $payload = null;

        $this->walk($contents, static function (string $fourCc, int $start, int $end) use (&$payload, $contents, $wanted): void {
            if ($payload === null && $fourCc === $wanted) {
                $size = unpack('V', $contents, $start + 4);
                $payload = substr($contents, $start + 8, is_array($size) && is_int($size[1] ?? null) ? $size[1] : 0);
            }
        });

        return $payload;
    }

    /**
     * @param  list<string>  $chunks
     */
    private function container(array $chunks): string
    {
        $body = 'WEBP'.implode('', $chunks);

        return 'RIFF'.pack('V', strlen($body)).$body;
    }

    private function chunk(string $fourCc, string $payload): string
    {
        $size = strlen($payload);

        return $fourCc.pack('V', $size).$payload.($size % 2 === 1 ? "\x00" : '');
    }

    private function uint24(int $value): string
    {
        return substr(pack('V', $value), 0, 3);
    }

    /**
     * Calls $chunk for every chunk of the container (padding included) and returns where the
     * container ends.
     *
     * @param  callable(string $fourCc, int $start, int $end): void  $chunk
     *
     * @throws UnreadableImageException
     */
    private function walk(string $contents, callable $chunk): int
    {
        if (! $this->matches($contents)) {
            throw UnreadableImageException::because(self::FORMAT, 'missing RIFF header');
        }

        $declared = unpack('V', $contents, 4);
        $declared = is_array($declared) && is_int($declared[1] ?? null) ? $declared[1] : 0;
        $length = min(strlen($contents), 8 + $declared);
        $offset = 12;

        while ($offset < $length) {
            if ($offset + 8 > $length) {
                throw UnreadableImageException::because(self::FORMAT, 'chunk header past the end');
            }

            $size = unpack('V', $contents, $offset + 4);
            $size = is_array($size) && is_int($size[1] ?? null) ? $size[1] : -1;
            $end = $offset + 8 + $size + ($size % 2);

            if ($size < 0 || $end > $length + ($size % 2)) {
                throw UnreadableImageException::because(self::FORMAT, 'chunk past the end');
            }

            // A missing final padding byte is tolerated
            $end = min($end, $length);
            $chunk(substr($contents, $offset, 4), $offset, $end);
            $offset = $end;
        }

        return $length;
    }
}
