<?php

declare(strict_types=1);

namespace App\Infrastructure\PrivateFiles;

use App\Domain\PrivateFiles\PrivateFileKind;
use App\Infrastructure\Images\Metadata\UnreadableImageException;
use App\Infrastructure\Images\Metadata\WebpMetadata;

/**
 * Reads an image the way the private file store needs (core#1025): every part must be one it knows, of the
 * length it must have, and there must be a whole picture. Decoders are lenient, each in its own way, so
 * bytes one of them skips may hold a position, or a second size the others would take. Here anything
 * doubtful is refused instead. Metadata is told apart from the picture by a list of what the picture needs.
 *
 * Nothing is decoded: what is inside the compressed picture is not looked at.
 *
 * Public uploads do not go through it: ImageMetadataStripper keeps its own tolerance there.
 */
final readonly class PrivateImageStructure
{
    /** More parts than any real image has: a file made of tiny ones would cost memory for each */
    private const int MAX_PARTS = 50_000;

    private const int JPEG_ADOBE_LENGTH = 14;

    private const int JPEG_JFIF_LENGTH = 16;

    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";

    /** The chunks a PNG picture needs and the longest each may be; null when it has no limit */
    private const array PNG_CHUNKS = [
        'IHDR' => 13, 'PLTE' => 768, 'IDAT' => null, 'IEND' => 0,
        'tRNS' => 256, 'gAMA' => 4, 'cHRM' => 32, 'sRGB' => 1, 'iCCP' => null, 'sBIT' => 4, 'bKGD' => 6, 'pHYs' => 9,
        'hIST' => 512, 'cICP' => 4, 'mDCv' => 24, 'cLLi' => 8, 'acTL' => 8, 'fcTL' => 26, 'fdAT' => null,
    ];

    private const array PNG_REPEATED_CHUNKS = ['IDAT', 'fcTL', 'fdAT'];

    /** Each chunk of a WebP picture as one letter, to check their order at once */
    private const array WEBP_CHUNKS = ['VP8X' => 'X', 'ICCP' => 'I', 'ANIM' => 'A', 'ANMF' => 'F', 'ALPH' => 'a', 'VP8 ' => 'v', 'VP8L' => 'l'];

    /** Those a frame of an animation may hold: never another frame */
    private const array WEBP_FRAME_CHUNKS = ['ALPH' => 'a', 'VP8 ' => 'v', 'VP8L' => 'l'];

    public function __construct(
        private WebpMetadata $webp = new WebpMetadata,
    ) {}

    /**
     * Width and height of an uploaded image, which may still carry metadata; null when it is not a whole
     * image of that kind or something in it is not understood.
     *
     * @return array{int, int}|null
     */
    public function sizeOf(string $contents, PrivateFileKind $kind): ?array
    {
        return $this->read($contents, $kind, onlyPicture: false);
    }

    /**
     * Width and height of an image that holds its picture (and colour profile) and nothing else; null
     * otherwise.
     *
     * @return array{int, int}|null
     */
    public function sizeOfPicture(string $contents, PrivateFileKind $kind): ?array
    {
        return $this->read($contents, $kind, onlyPicture: true);
    }

    /**
     * A JPEG whose Adobe segments keep only what tells how its colours were transformed: some programs write
     * them longer, with bytes no decoder reads. Any other image is handed back as it is.
     */
    public function withShortAdobeSegments(string $contents, PrivateFileKind $kind): string
    {
        if ($kind !== PrivateFileKind::Jpeg) {
            return $contents;
        }

        $parts = [];
        $copied = 0;
        $offset = 2;

        // Up to the first scan, where the coded picture starts
        while (substr($contents, $offset, 1) === "\xFF" && ! in_array($marker = substr($contents, $offset + 1, 1), ["\xDA", "\xD9", ''], true)) {
            $segment = $this->number('n', $contents, $offset + 2);

            if ($segment === null || $segment < 2) {
                break;
            }

            if ($marker === "\xEE" && $segment > self::JPEG_ADOBE_LENGTH && substr($contents, $offset + 4, 5) === 'Adobe') {
                $parts[] = substr($contents, $copied, $offset + 2 - $copied);
                $parts[] = pack('n', self::JPEG_ADOBE_LENGTH).substr($contents, $offset + 4, self::JPEG_ADOBE_LENGTH - 2);
                $copied = $offset + 2 + $segment;
            }

            $offset += 2 + $segment;
        }

        return implode('', $parts).substr($contents, $copied);
    }

    /**
     * @return array{int, int}|null
     */
    private function read(string $contents, PrivateFileKind $kind, bool $onlyPicture): ?array
    {
        $size = match ($kind) {
            PrivateFileKind::Jpeg => $this->jpeg($contents, $onlyPicture),
            PrivateFileKind::Png => $this->png($contents, $onlyPicture),
            PrivateFileKind::Webp => $this->webp($contents, $onlyPicture),
            default => null,
        };

        if ($size === null || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        $declared = @getimagesizefromstring($contents);

        return $declared !== false && $declared['mime'] === $kind->mimeType() && [$declared[0], $declared[1]] === $size ? $size : null;
    }

    /**
     * Segments one right after another from the start of the image to its end, with a single frame header
     * and at least one scan. Only the frames browsers draw: baseline, extended and progressive.
     *
     * @return array{int, int}|null
     */
    private function jpeg(string $contents, bool $onlyPicture): ?array
    {
        if (! str_starts_with($contents, "\xFF\xD8")) {
            return null;
        }

        $length = strlen($contents);
        $offset = 2;
        $size = null;
        $scans = 0;

        for ($part = 0; $part < self::MAX_PARTS; $part++) {
            // A marker may come after fill bytes, never after anything else
            $fill = strspn($contents, "\xFF", $offset);
            $offset += $fill;

            if ($fill === 0 || $offset >= $length || ($onlyPicture && $fill > 1)) {
                return null;
            }

            $marker = ord($contents[$offset]);
            $offset++;

            if ($marker === 0xD9) {
                return $scans > 0 && (! $onlyPicture || $offset === $length) ? $size : null;
            }

            $segment = $this->number('n', $contents, $offset);

            if ($segment === null || $segment < 2 || $offset + $segment > $length) {
                return null;
            }

            $payload = substr($contents, $offset + 2, $segment - 2);
            $offset += $segment;

            if ($marker >= 0xC0 && $marker <= 0xC2) {
                // Precision (1), height (2), width (2), components (1) and three bytes for each
                if ($size !== null || strlen($payload) < 6 || strlen($payload) !== 6 + 3 * ord($payload[5])) {
                    return null;
                }

                $size = [(int) $this->number('n', $payload, 3), (int) $this->number('n', $payload, 1)];
            } elseif ($marker === 0xDA) {
                // Components (1), two bytes for each and three of parameters, then the coded data
                if ($size === null || $payload === '' || strlen($payload) !== 4 + 2 * ord($payload[0])) {
                    return null;
                }

                $next = $this->endOfScan($contents, $offset);

                if ($next === null || $next === $offset) {
                    return null;
                }

                $offset = $next;
                $scans++;
            } elseif (! $this->isKnownJpegSegment($marker, $payload, $onlyPicture)) {
                return null;
            }
        }

        return null;
    }

    private function isKnownJpegSegment(int $marker, string $payload, bool $onlyPicture): bool
    {
        return match (true) {
            $marker === 0xDB => $this->isQuantizationTables($payload),
            $marker === 0xC4 => $this->isHuffmanTables($payload),
            $marker === 0xDD => strlen($payload) === 2,
            ! $onlyPicture => $marker === 0xFE || ($marker >= 0xE0 && $marker <= 0xEF),
            $marker === 0xE0 => str_starts_with($payload, "JFIF\x00") && strlen($payload) + 2 === self::JPEG_JFIF_LENGTH,
            $marker === 0xE2 => str_starts_with($payload, "ICC_PROFILE\x00"),
            $marker === 0xEE => str_starts_with($payload, 'Adobe') && strlen($payload) + 2 === self::JPEG_ADOBE_LENGTH,
            default => false,
        };
    }

    private function isQuantizationTables(string $payload): bool
    {
        $offset = 0;

        while ($offset < strlen($payload)) {
            // The upper half of the first byte: 64 values of one or two bytes
            $offset += ord($payload[$offset]) >> 4 === 0 ? 65 : 129;
        }

        return $payload !== '' && $offset === strlen($payload);
    }

    private function isHuffmanTables(string $payload): bool
    {
        $offset = 0;

        while ($offset < strlen($payload)) {
            // Table (1), how many codes of each length (16), then one byte for each code
            $offset += 17 + (int) array_sum((array) unpack('C*', substr($payload, $offset + 1, 16)));
        }

        return $payload !== '' && $offset === strlen($payload);
    }

    /**
     * Where the marker after the coded data starts: the first one that is neither stuffing nor a restart.
     */
    private function endOfScan(string $contents, int $offset): ?int
    {
        return preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $contents, $match, PREG_OFFSET_CAPTURE, $offset) === 1 ? $match[0][1] : null;
    }

    /**
     * @return array{int, int}|null
     */
    private function png(string $contents, bool $onlyPicture): ?array
    {
        if (! str_starts_with($contents, self::PNG_SIGNATURE)) {
            return null;
        }

        $length = strlen($contents);
        $offset = strlen(self::PNG_SIGNATURE);
        $size = null;
        /** @var array<string, true> $seen */
        $seen = [];

        for ($part = 0; $part < self::MAX_PARTS; $part++) {
            $bytes = $this->number('N', $contents, $offset);
            $type = substr($contents, $offset + 4, 4);

            // Length (4), type (4), data and checksum (4)
            if ($bytes === null || $offset + 12 + $bytes > $length || preg_match('/\A[A-Za-z]{4}\z/', $type) !== 1) {
                return null;
            }

            $known = array_key_exists($type, self::PNG_CHUNKS);
            $critical = ctype_upper($type[0]);

            if (! $known && ($critical || $onlyPicture)) {
                return null;
            }

            if ($known && ($bytes > (self::PNG_CHUNKS[$type] ?? $bytes) || (isset($seen[$type]) && ! in_array($type, self::PNG_REPEATED_CHUNKS, true)))) {
                return null;
            }

            if (in_array($type, ['fcTL', 'fdAT'], true) && ! isset($seen['acTL'])) {
                return null;
            }

            if ($critical && crc32(substr($contents, $offset + 4, 4 + $bytes)) !== $this->number('N', $contents, $offset + 8 + $bytes)) {
                return null;
            }

            if ($part === 0) {
                if ($type !== 'IHDR' || $bytes !== 13) {
                    return null;
                }

                $size = [(int) $this->number('N', $contents, $offset + 8), (int) $this->number('N', $contents, $offset + 12)];
            }

            $seen[$known ? $type : ''] = true;
            $offset += 12 + $bytes;

            if ($type === 'IEND') {
                return isset($seen['IDAT']) && (! $onlyPicture || $offset === $length) ? $size : null;
            }
        }

        return null;
    }

    /**
     * @return array{int, int}|null
     */
    private function webp(string $contents, bool $onlyPicture): ?array
    {
        $declared = $this->number('V', $contents, 4);

        if ($declared === null || ! str_starts_with($contents, 'RIFF') || substr($contents, 8, 4) !== 'WEBP') {
            return null;
        }

        $end = 8 + $declared;

        if ($end > strlen($contents) || ($onlyPicture && $end !== strlen($contents))) {
            return null;
        }

        $chunks = $this->webpChunks($contents, 12, $end, self::WEBP_CHUNKS, $onlyPicture);

        if ($chunks === null || preg_match('/\A(?:[vl]|XI?(?:a?v|l|AF+))\z/', $chunks['order']) !== 1) {
            return null;
        }

        $canvas = null;

        if (isset($chunks['first']['X'])) {
            [$start, $bytes] = $chunks['first']['X'];

            if ($bytes !== 10) {
                return null;
            }

            $canvas = [
                1 + (int) $this->number('V', substr($contents, $start + 4, 3)."\x00", 0),
                1 + (int) $this->number('V', substr($contents, $start + 7, 3)."\x00", 0),
            ];
        }

        if (isset($chunks['first']['A'])) {
            return $chunks['first']['A'][1] === 6 ? $canvas : null;
        }

        [$start, $bytes] = $chunks['first']['v'] ?? $chunks['first']['l'];

        try {
            [$width, $height] = $this->webp->canvas(substr($contents, $start - 8, 8 + min($bytes, 16)));
        } catch (UnreadableImageException) {
            return null;
        }

        return $canvas === null || $canvas === [$width, $height] ? [$width, $height] : null;
    }

    /**
     * The chunks between two offsets: their letters in order, and where the data of the first of each starts
     * and how long it is. Null when one runs past the end or is not known (an unknown one, metadata among
     * them, is left out of an uploaded file, never of a clean one nor of a frame).
     *
     * @param  array<string, string>  $known  the chunks that may be there, with their letters
     * @return array{order: string, first: array<string, array{int, int}>}|null
     */
    private function webpChunks(string $contents, int $offset, int $end, array $known, bool $onlyKnown): ?array
    {
        $order = '';
        $first = [];

        for ($part = 0; $offset < $end; $part++) {
            $bytes = $this->number('V', $contents, $offset + 4);

            if ($part >= self::MAX_PARTS || $bytes === null || $offset + 8 + $bytes > $end) {
                return null;
            }

            $letter = $known[substr($contents, $offset, 4)] ?? null;

            if ($letter === null && $onlyKnown) {
                return null;
            }

            if ($letter === 'F' && ! $this->isWebpFrame($contents, $offset + 8, $bytes)) {
                return null;
            }

            if ($letter !== null) {
                $order .= $letter;
                $first[$letter] ??= [$offset + 8, $bytes];
            }

            // Data of an odd length is followed by a padding byte, which the last chunk may lack
            $offset += 8 + $bytes + $bytes % 2;
        }

        return ['order' => $order, 'first' => $first];
    }

    /**
     * A frame of an animation: sixteen bytes of position and timing, then one picture and nothing else.
     */
    private function isWebpFrame(string $contents, int $start, int $bytes): bool
    {
        if ($bytes < 16) {
            return false;
        }

        $chunks = $this->webpChunks($contents, $start + 16, $start + $bytes, self::WEBP_FRAME_CHUNKS, onlyKnown: true);

        return $chunks !== null && preg_match('/\A(?:a?v|l)\z/', $chunks['order']) === 1;
    }

    /**
     * An unsigned number at an offset, or null when it is past the end.
     *
     * @param  'n'|'N'|'V'  $format
     */
    private function number(string $format, string $bytes, int $offset): ?int
    {
        if ($offset + ($format === 'n' ? 2 : 4) > strlen($bytes)) {
            return null;
        }

        $value = unpack($format, $bytes, $offset);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : null;
    }
}
