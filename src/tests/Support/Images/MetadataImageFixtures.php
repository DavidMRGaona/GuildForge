<?php

declare(strict_types=1);

namespace Tests\Support\Images;

use GdImage;
use RuntimeException;

/**
 * Photos as a phone leaves them: EXIF with camera, GPS position and orientation, XMP, IPTC
 * and an ICC colour profile, in JPEG, PNG and WebP. Each piece carries a marker the tests
 * look for in the stored bytes.
 *
 * The picture is blue with a red square in its top-left corner, so a test can tell where
 * the top-left corner ended up after the image was turned upright.
 */
final class MetadataImageFixtures
{
    public const string CAMERA_MAKE = 'LeakyPhone';

    public const string XMP_MARKER = 'leaky-xmp-marker';

    public const string IPTC_MARKER = 'LeakyCity';

    public const string TEXT_MARKER = 'leaky-png-comment';

    public const int WIDTH = 60;

    public const int HEIGHT = 30;

    /** Side of the red square in the top-left corner */
    public const int MARK = 12;

    /**
     * A minimal ICC profile: a v2 display profile with a copyright tag holding a marker, so it
     * can be found in the output.
     */
    public static function iccProfile(string $colourSpace = 'RGB '): string
    {
        // One tag: a copyright text, whose words are the marker the tests look for
        $text = 'text'."\x00\x00\x00\x00".'kept-icc-profile'."\x00";
        $text = str_pad($text, (int) ceil(strlen($text) / 4) * 4, "\x00");
        $size = 128 + 4 + 12 + strlen($text);

        $header = pack('N', $size)                     // profile size
            .'none'                                    // preferred CMM
            ."\x02\x10\x00\x00"                        // version 2.1
            .'mntr'.$colourSpace.'XYZ '                      // class, colour space, connection space
            .pack('nnnnnn', 2026, 12, 15, 0, 0, 0)     // creation date
            .'acsp'                                    // signature
            .'APPL'                                    // platform
            .str_repeat("\x00", 4)                     // flags
            .str_repeat("\x00", 8)                     // manufacturer, model
            .str_repeat("\x00", 8)                     // attributes
            .str_repeat("\x00", 4)                     // rendering intent
            .pack('NNN', 0x0000F6D6, 0x00010000, 0x0000D32D) // D50 illuminant
            .str_repeat("\x00", 4)                     // creator
            .str_repeat("\x00", 16)                    // profile id
            .str_repeat("\x00", 28);                   // reserved

        return $header.pack('N', 1).'cprt'.pack('NN', 144, strlen($text)).$text;
    }

    /**
     * A little-endian TIFF block as EXIF stores it: camera make, orientation and a GPS position.
     */
    public static function exif(int $orientation = 1): string
    {
        $make = self::CAMERA_MAKE."\x00";                       // 11 bytes, padded to 12 below
        $ifd0 = 8;
        $makeOffset = $ifd0 + 2 + 3 * 12 + 4;                   // 50
        $gpsOffset = $makeOffset + 12;                          // 62
        $latitudeOffset = $gpsOffset + 2 + 2 * 12 + 4;          // 92

        $tiff = 'II'.pack('v', 42).pack('V', $ifd0)
            .pack('v', 3)
            .pack('vvVV', 0x010F, 2, strlen($make), $makeOffset)  // Make
            .pack('vvVvv', 0x0112, 3, 1, $orientation, 0)         // Orientation
            .pack('vvVV', 0x8825, 4, 1, $gpsOffset)               // GPS IFD
            .pack('V', 0)
            .str_pad($make, 12, "\x00")
            .pack('v', 2)
            .pack('vvV', 0x0001, 2, 2).'N'."\x00\x00\x00"        // GPSLatitudeRef = N
            .pack('vvVV', 0x0002, 5, 3, $latitudeOffset)         // GPSLatitude
            .pack('V', 0)
            .pack('VVVVVV', 40, 1, 25, 1, 1234, 100);

        return $tiff;
    }

    public static function xmp(): string
    {
        return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            .'<rdf:Description xmlns:exif="http://ns.adobe.com/exif/1.0/" exif:GPSLatitude="40,25.2N" exif:UserComment="'.self::XMP_MARKER.'"/>'
            .'</rdf:RDF></x:xmpmeta>';
    }

    /**
     * A JPEG with APP1 EXIF, APP1 XMP, APP13 IPTC and APP2 ICC, followed by $trailer after the
     * end of the image (where phones append depth maps and motion videos). GD's comment segment is
     * left out, so the file without metadata is exactly what a clean upload keeps.
     *
     * Without $app0 the JFIF segment is dropped and the metadata comes right after SOI, as phones
     * write it; $progressive writes several scans; $extra goes right before the scans.
     */
    public static function jpeg(
        int $orientation = 1,
        bool $icc = true,
        bool $metadata = true,
        string $trailer = '',
        int $quality = 95,
        bool $app0 = true,
        bool $progressive = false,
        string $extra = '',
    ): string {
        $canvas = self::canvas();
        imageinterlace($canvas, $progressive);
        ob_start();
        imagejpeg($canvas, null, $quality);
        $jpeg = self::withoutComments((string) ob_get_clean());

        $segments = '';

        if ($metadata) {
            $segments .= self::jpegSegment(0xE1, "Exif\x00\x00".self::exif($orientation))
                .self::jpegSegment(0xE1, "http://ns.adobe.com/xap/1.0/\x00".self::xmp())
                .self::jpegSegment(0xED, "Photoshop 3.0\x00".self::photoshopIptc());
        }

        if ($icc) {
            $segments .= self::jpegSegment(0xE2, "ICC_PROFILE\x00\x01\x01".self::iccProfile());
        }

        // After SOI and the JFIF APP0 segment GD writes first
        $app0End = 4 + self::uint('n', substr($jpeg, 4, 2));
        $head = $app0 ? substr($jpeg, 0, $app0End) : "\xFF\xD8";
        $body = substr($jpeg, $app0End);

        if ($extra !== '') {
            $scan = (int) strpos($body, "\xFF\xDA");
            $body = substr($body, 0, $scan).$extra.substr($body, $scan);
        }

        return $head.$segments.$body.$trailer;
    }

    /**
     * A small JPEG whose header says it measures $width x $height: what a check reads before decoding.
     */
    public static function jpegClaiming(int $width, int $height, int $orientation = 1): string
    {
        $jpeg = self::jpeg(orientation: $orientation);
        // Start of frame: marker (2), length (2), precision (1), then height and width
        $frame = strpos($jpeg, "\xFF\xC0");

        if ($frame === false) {
            throw new RuntimeException('The fixture has no baseline frame.');
        }

        return substr_replace($jpeg, pack('nn', $height, $width), $frame + 5, 4);
    }

    /**
     * A small PNG whose header says it measures $width x $height, with a right checksum.
     */
    public static function pngClaiming(int $width, int $height): string
    {
        $png = self::png(metadata: false);

        // Signature (8), then the header chunk (25): length, type, width, height, five more bytes and checksum
        return substr($png, 0, 8).self::pngChunk('IHDR', pack('NN', $width, $height).substr($png, 24, 5)).substr($png, 33);
    }

    public static function jpegSegment(int $marker, string $payload): string
    {
        return "\xFF".pack('C', $marker).pack('n', strlen($payload) + 2).$payload;
    }

    /**
     * A PNG with iCCP, eXIf, tEXt, iTXt (XMP) and tIME chunks.
     */
    public static function png(int $orientation = 1, bool $icc = true, bool $metadata = true): string
    {
        ob_start();
        imagepng(self::canvas());
        $png = (string) ob_get_clean();

        $chunks = '';

        if ($icc) {
            $chunks .= self::pngChunk('iCCP', "icc\x00\x00".gzcompress(self::iccProfile()));
        }

        if ($metadata) {
            $chunks .= self::pngChunk('eXIf', self::exif($orientation))
                .self::pngChunk('tEXt', "Comment\x00".self::TEXT_MARKER)
                .self::pngChunk('iTXt', "XML:com.adobe.xmp\x00\x00\x00\x00\x00".self::xmp())
                .self::pngChunk('tIME', pack('nCCCCC', 2026, 12, 15, 10, 0, 0));
        }

        // Right after the signature (8) and IHDR (25)
        return substr($png, 0, 33).$chunks.substr($png, 33);
    }

    /**
     * An extended WebP with ICCP, EXIF and XMP chunks around the lossy bitstream GD writes.
     */
    public static function webp(int $orientation = 1, bool $icc = true, bool $metadata = true, bool $lossless = false): string
    {
        ob_start();
        imagewebp(self::canvas(), null, $lossless ? IMG_WEBP_LOSSLESS : 90);
        $simple = (string) ob_get_clean();

        if (! str_starts_with($simple, 'RIFF') || substr($simple, 8, 4) !== 'WEBP') {
            throw new RuntimeException('GD did not produce a WebP image');
        }

        $flags = ($icc ? 0x20 : 0) | ($metadata ? 0x08 | 0x04 : 0);
        $chunks = self::riffChunk('VP8X', pack('C', $flags)."\x00\x00\x00".self::uint24(self::WIDTH - 1).self::uint24(self::HEIGHT - 1));

        if ($icc) {
            $chunks .= self::riffChunk('ICCP', self::iccProfile());
        }

        $chunks .= substr($simple, 12);

        if ($metadata) {
            $chunks .= self::riffChunk('EXIF', self::exif($orientation))
                .self::riffChunk('XMP ', self::xmp());
        }

        return 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;
    }

    /**
     * An animated PNG of three 1×1 frames carrying the same metadata as png().
     */
    public static function animatedPng(int $orientation = 6): string
    {
        $png = ImageFixtures::png(3);

        return substr($png, 0, 33)
            .self::pngChunk('eXIf', self::exif($orientation))
            .self::pngChunk('tEXt', "Comment\x00".self::TEXT_MARKER)
            .substr($png, 33);
    }

    /**
     * An animated WebP of three 1×1 frames with EXIF and XMP chunks after them.
     */
    public static function animatedWebp(int $orientation = 6): string
    {
        $webp = ImageFixtures::webp(3);
        // VP8X flags: animation, EXIF and XMP
        $webp[20] = "\x0E";
        $chunks = substr($webp, 12).self::riffChunk('EXIF', self::exif($orientation)).self::riffChunk('XMP ', self::xmp());

        return 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;
    }

    /**
     * Markers of the segments of a JPEG before and between its scans, in order.
     *
     * @return list<array{marker: int, payload: string}>
     */
    public static function jpegSegments(string $jpeg): array
    {
        $segments = [];
        $offset = 2;
        $length = strlen($jpeg);

        while ($offset + 4 <= $length && $jpeg[$offset] === "\xFF") {
            $marker = ord($jpeg[$offset + 1]);

            if ($marker === 0xD9) {
                break;
            }

            $size = self::uint('n', substr($jpeg, $offset + 2, 2));
            $segments[] = ['marker' => $marker, 'payload' => substr($jpeg, $offset + 4, $size - 2)];
            $offset += 2 + $size;

            if ($marker === 0xDA) {
                break;
            }
        }

        return $segments;
    }

    /**
     * Types of the chunks of a PNG, in order.
     *
     * @return list<string>
     */
    public static function pngChunkTypes(string $png): array
    {
        $types = [];
        $offset = 8;

        while ($offset + 8 <= strlen($png)) {
            $size = self::uint('N', substr($png, $offset, 4));
            $types[] = substr($png, $offset + 4, 4);
            $offset += 12 + $size;
        }

        return $types;
    }

    /**
     * The ICC profile of a PNG, decompressed from its iCCP chunk.
     */
    public static function pngIccProfile(string $png): ?string
    {
        $offset = 8;

        while ($offset + 8 <= strlen($png)) {
            $size = self::uint('N', substr($png, $offset, 4));

            if (substr($png, $offset + 4, 4) === 'iCCP') {
                $data = substr($png, $offset + 8, $size);
                $profile = gzuncompress(substr($data, (int) strpos($data, "\x00") + 2));

                return $profile === false ? null : $profile;
            }

            $offset += 12 + $size;
        }

        return null;
    }

    /**
     * FourCCs of the chunks of a WebP, in order.
     *
     * @return list<string>
     */
    public static function webpChunks(string $webp): array
    {
        $chunks = [];
        $offset = 12;

        while ($offset + 8 <= strlen($webp)) {
            $size = self::uint('V', substr($webp, $offset + 4, 4));
            $chunks[] = substr($webp, $offset, 4);
            $offset += 8 + $size + ($size % 2);
        }

        return $chunks;
    }

    private static function canvas(): GdImage
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 0, 0, 255));
        imagefilledrectangle($image, 0, 0, self::MARK - 1, self::MARK - 1, (int) imagecolorallocate($image, 255, 0, 0));

        return $image;
    }

    private static function photoshopIptc(): string
    {
        $iptc = "\x1C\x02\x5A".pack('n', strlen(self::IPTC_MARKER)).self::IPTC_MARKER;

        if (strlen($iptc) % 2 === 1) {
            $iptc .= "\x00";
        }

        // 8BIM resource 0x0404 (IPTC-NAA), empty Pascal name padded to an even length
        return '8BIM'.pack('n', 0x0404)."\x00\x00".pack('N', strlen($iptc)).$iptc;
    }

    public static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    public static function riffChunk(string $fourCc, string $payload): string
    {
        $size = strlen($payload);

        return $fourCc.pack('V', $size).$payload.($size % 2 === 1 ? "\x00" : '');
    }

    /**
     * GD writes a comment segment naming itself; a clean upload drops comments.
     */
    private static function withoutComments(string $jpeg): string
    {
        $offset = 2;

        while ($offset + 4 <= strlen($jpeg) && $jpeg[$offset] === "\xFF" && $jpeg[$offset + 1] !== "\xDA") {
            $size = self::uint('n', substr($jpeg, $offset + 2, 2));

            if ($jpeg[$offset + 1] === "\xFE") {
                $jpeg = substr($jpeg, 0, $offset).substr($jpeg, $offset + 2 + $size);

                continue;
            }

            $offset += 2 + $size;
        }

        return $jpeg;
    }

    private static function uint(string $format, string $bytes): int
    {
        $value = unpack($format, $bytes);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }

    private static function uint24(int $value): string
    {
        return substr(pack('V', $value), 0, 3);
    }
}
