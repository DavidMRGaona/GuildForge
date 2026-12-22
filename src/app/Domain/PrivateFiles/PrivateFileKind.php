<?php

declare(strict_types=1);

namespace App\Domain\PrivateFiles;

/**
 * What a private file is, as read from its bytes when it was stored (core#1015), never from its name or
 * the type a browser claims. A module says which kinds it takes; the download answers with the kind's
 * type and opens a PDF or an image in the browser while spreadsheets are saved as attachments. The images
 * (core#1025) are the formats whose metadata the site can remove, and are always stored without it.
 */
enum PrivateFileKind: string
{
    case Pdf = 'pdf';
    case Xlsx = 'xlsx';
    case Ods = 'ods';
    case Csv = 'csv';
    case Jpeg = 'jpeg';
    case Png = 'png';
    case Webp = 'webp';

    public function mimeType(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            self::Ods => 'application/vnd.oasis.opendocument.spreadsheet',
            self::Csv => 'text/csv',
            self::Jpeg => 'image/jpeg',
            self::Png => 'image/png',
            self::Webp => 'image/webp',
        };
    }

    public function extension(): string
    {
        return $this === self::Jpeg ? 'jpg' : $this->value;
    }

    /** Opened in the browser rather than saved: only formats browsers draw without running anything */
    public function opensInBrowser(): bool
    {
        return $this === self::Pdf || $this->isImage();
    }

    /** Stored without its metadata and, unless it is animated, upright */
    public function isImage(): bool
    {
        return in_array($this, [self::Jpeg, self::Png, self::Webp], true);
    }

    /** The name people know the format by */
    public function label(): string
    {
        return $this === self::Webp ? 'WebP' : strtoupper($this->value);
    }

    /**
     * @param  list<self>  $kinds
     * @return list<string>
     */
    public static function labels(array $kinds): array
    {
        return array_values(array_unique(array_map(static fn (self $kind): string => $kind->label(), $kinds)));
    }
}
