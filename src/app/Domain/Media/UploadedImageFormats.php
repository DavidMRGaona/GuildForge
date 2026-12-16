<?php

declare(strict_types=1);

namespace App\Domain\Media;

/**
 * The image formats the site takes from an upload (core#968). A photo keeps where it was taken unless
 * the site can take its metadata away, which it does for JPEG, PNG and WebP only (core#962): every
 * image field takes those, plus GIF (no EXIF), and SVG or ICO only where they were taken before
 * (logos, favicons). HEIC, HEIF, AVIF, TIFF and BMP are taken nowhere. Types are MIME types read
 * from the file's bytes, never from its name or what the browser claims.
 */
final class UploadedImageFormats
{
    /** Formats whose metadata the site removes */
    public const array PHOTOS = ['image/jpeg', 'image/png', 'image/webp'];

    /** Any image field */
    public const array IMAGES = [...self::PHOTOS, 'image/gif'];

    /** Logos (site, mail, footer): images and SVG */
    public const array LOGOS = [...self::IMAGES, 'image/svg+xml'];

    /** Favicons, as before */
    public const array FAVICONS = ['image/png', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/svg+xml'];

    /** Every format some field takes: a field's own list is kept within it */
    public const array ANYWHERE = [...self::LOGOS, 'image/x-icon', 'image/vnd.microsoft.icon'];

    /** The name people know each format by */
    private const array NAMES = [
        'image/jpeg' => 'JPEG',
        'image/png' => 'PNG',
        'image/webp' => 'WebP',
        'image/gif' => 'GIF',
        'image/svg+xml' => 'SVG',
        'image/x-icon' => 'ICO',
        'image/vnd.microsoft.icon' => 'ICO',
    ];

    /**
     * @param  list<string>  $accepted  one of the lists above
     */
    public static function accepts(array $accepted, string $mimeType): bool
    {
        return in_array(strtolower(trim($mimeType)), $accepted, true);
    }

    /**
     * Each format of the list once, by the name people know it ("JPEG", "WebP"…), in the list's order.
     *
     * @param  list<string>  $accepted
     * @return list<string>
     */
    public static function names(array $accepted): array
    {
        $names = [];

        foreach ($accepted as $type) {
            $names[] = self::NAMES[$type] ?? strtoupper(substr($type, (int) strrpos($type, '/') + 1));
        }

        return array_values(array_unique($names));
    }
}
