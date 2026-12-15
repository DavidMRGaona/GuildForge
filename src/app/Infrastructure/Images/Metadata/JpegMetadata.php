<?php

declare(strict_types=1);

namespace App\Infrastructure\Images\Metadata;

/**
 * JPEG as a sequence of marker segments.
 *
 * Of the application segments (APP0–APP15) only these stay: APP0 (JFIF), APP2 holding the ICC
 * profile and APP14 (Adobe, which tells how the colours were transformed). The rest go: APP1
 * (EXIF with GPS, XMP), APP13 (IPTC) and vendor segments (MPF, FlashPix, JUMBF…). Comments and
 * every segment that codes the picture stay as they are, and so does the coded data of each
 * scan. Whatever follows the end of the image goes too: phones append depth maps, gain maps and
 * motion videos there, with metadata of their own.
 */
final class JpegMetadata implements ImageMetadataContainer
{
    private const string FORMAT = 'JPEG';

    private const string ICC_SIGNATURE = "ICC_PROFILE\x00";

    /** Payload of one APP2 segment: 65535 minus the length field, the signature and the chunk numbers */
    private const int ICC_CHUNK_SIZE = 65519;

    private const int SOS = 0xDA;

    private const int EOI = 0xD9;

    private const int APP0 = 0xE0;

    private const int APP1 = 0xE1;

    private const int APP2 = 0xE2;

    private const int APP14 = 0xEE;

    private const int APP15 = 0xEF;

    public function matches(string $contents): bool
    {
        return str_starts_with($contents, "\xFF\xD8\xFF");
    }

    public function strip(string $contents): string
    {
        $parts = ["\xFF\xD8"];
        $removed = false;

        $end = $this->walk($contents, function (int $marker, int $start, int $end, string $payloadStart) use (&$parts, &$removed, $contents): void {
            if ($this->isMetadata($marker, $payloadStart)) {
                $removed = true;

                return;
            }

            $parts[] = substr($contents, $start, $end - $start);
        });

        if (! $removed && $end === strlen($contents)) {
            return $contents;
        }

        return implode('', $parts);
    }

    public function exif(string $contents): ?string
    {
        $exif = null;

        $this->walk($contents, static function (int $marker, int $start, int $end, string $payloadStart) use (&$exif, $contents): void {
            if ($exif === null && $marker === self::APP1 && str_starts_with($payloadStart, "Exif\x00\x00")) {
                $exif = substr($contents, $start + 10, $end - $start - 10);
            }
        });

        return $exif;
    }

    public function iccProfile(string $contents): ?string
    {
        /** @var array<int, string> $chunks */
        $chunks = [];

        $this->walk($contents, static function (int $marker, int $start, int $end, string $payloadStart) use (&$chunks, $contents): void {
            if ($marker === self::APP2 && str_starts_with($payloadStart, self::ICC_SIGNATURE) && $end - $start > 18) {
                // Marker (2), length (2), signature (12), chunk number (1), chunk count (1)
                $chunks[ord($contents[$start + 16])] = substr($contents, $start + 18, $end - $start - 18);
            }
        });

        if ($chunks === []) {
            return null;
        }

        ksort($chunks);

        return implode('', $chunks);
    }

    public function withIccProfile(string $contents, string $profile): string
    {
        if ($profile === '' || $this->iccProfile($contents) !== null) {
            return $contents;
        }

        $chunks = str_split($profile, self::ICC_CHUNK_SIZE);
        $count = count($chunks);

        if ($count > 255) {
            throw UnreadableImageException::because(self::FORMAT, 'colour profile too large');
        }

        $segments = '';

        foreach ($chunks as $index => $chunk) {
            $payload = self::ICC_SIGNATURE.pack('CC', $index + 1, $count).$chunk;
            $segments .= "\xFF".pack('C', self::APP2).pack('n', strlen($payload) + 2).$payload;
        }

        // After the JFIF segment when there is one: it must come first
        $offset = 2;

        if (strlen($contents) >= 6 && ord($contents[2]) === 0xFF && ord($contents[3]) === self::APP0) {
            $offset = 4 + $this->uint16($contents, 4);
        }

        return substr($contents, 0, $offset).$segments.substr($contents, $offset);
    }

    private function isMetadata(int $marker, string $payloadStart): bool
    {
        if ($marker < self::APP0 || $marker > self::APP15) {
            return false;
        }

        return match ($marker) {
            self::APP0 => false,
            self::APP2 => ! str_starts_with($payloadStart, self::ICC_SIGNATURE),
            self::APP14 => ! str_starts_with($payloadStart, 'Adobe'),
            default => true,
        };
    }

    /**
     * Calls $segment for every marker segment, the coded data of each scan included in the scan's
     * segment, and returns where the image ends (after its EOI marker, or the end of the file
     * when it has none).
     *
     * @param  callable(int $marker, int $start, int $end, string $payloadStart): void  $segment
     *
     * @throws UnreadableImageException
     */
    private function walk(string $contents, callable $segment): int
    {
        if (! $this->matches($contents)) {
            throw UnreadableImageException::because(self::FORMAT, 'missing start of image');
        }

        $length = strlen($contents);
        $offset = 2;

        while ($offset < $length) {
            if ($contents[$offset] !== "\xFF") {
                throw UnreadableImageException::because(self::FORMAT, 'expected a marker');
            }

            // Fill bytes before a marker
            while ($offset + 1 < $length && $contents[$offset + 1] === "\xFF") {
                $offset++;
            }

            if ($offset + 1 >= $length) {
                return $length;
            }

            $marker = ord($contents[$offset + 1]);

            if ($marker === self::EOI) {
                $segment($marker, $offset, $offset + 2, '');

                return $offset + 2;
            }

            // Markers without a length: TEM and the restart markers
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $segment($marker, $offset, $offset + 2, '');
                $offset += 2;

                continue;
            }

            if ($offset + 4 > $length) {
                throw UnreadableImageException::because(self::FORMAT, 'segment header past the end');
            }

            $size = $this->uint16($contents, $offset + 2);
            $end = $offset + 2 + $size;

            if ($size < 2 || $end > $length) {
                throw UnreadableImageException::because(self::FORMAT, 'segment past the end');
            }

            if ($marker === self::SOS) {
                // The coded data runs to the next marker that is neither stuffing nor a restart
                $end = $this->endOfScan($contents, $end);
            }

            $segment($marker, $offset, $end, substr($contents, $offset + 4, 32));
            $offset = $end;
        }

        return $length;
    }

    private function endOfScan(string $contents, int $offset): int
    {
        $length = strlen($contents);

        while (($offset = strpos($contents, "\xFF", $offset)) !== false && $offset + 1 < $length) {
            $next = ord($contents[$offset + 1]);

            if ($next === 0x00 || $next === 0xFF || ($next >= 0xD0 && $next <= 0xD7)) {
                $offset += $next === 0xFF ? 1 : 2;

                continue;
            }

            return $offset;
        }

        return $length;
    }

    private function uint16(string $bytes, int $offset): int
    {
        $value = unpack('n', $bytes, $offset);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }
}
