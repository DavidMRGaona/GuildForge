<?php

declare(strict_types=1);

namespace App\Domain\PrivateFiles\Exceptions;

use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Domain\PrivateFiles\PrivateFileRules;
use RuntimeException;

/**
 * The private file store refused a call. It never carries the file's content or name.
 */
final class PrivateFileRefusedException extends RuntimeException
{
    /**
     * @param  list<PrivateFileKind>  $accepted  the kinds the module takes, for kind_not_accepted
     * @param  int|null  $maxBytes  the module's maximum, for too_large and too_large_once_upright
     */
    public function __construct(
        public readonly PrivateFileRefusal $reason,
        public readonly array $accepted = [],
        public readonly ?int $maxBytes = null,
    ) {
        parent::__construct('The private file store refused the call: '.$reason->value);
    }

    /**
     * What to tell the person who uploaded the file, in the current locale.
     */
    public function userMessage(): string
    {
        return match ($this->reason) {
            PrivateFileRefusal::TooLarge => __('validation.private_file_size', ['size' => self::megabytes($this->maxBytes ?? 0)]),
            PrivateFileRefusal::TooLargeOnceUpright => __('validation.private_file_size_upright', ['size' => self::megabytes($this->maxBytes ?? 0)]),
            PrivateFileRefusal::KindNotAccepted => __('validation.private_file_kind', ['kinds' => implode(', ', PrivateFileKind::labels($this->accepted))]),
            PrivateFileRefusal::Unreadable => __('validation.private_file_unreadable'),
            PrivateFileRefusal::UnreadableImage => __('validation.private_file_unreadable_image'),
            PrivateFileRefusal::TooManyPixels => __('validation.private_file_pixels', ['megapixels' => intdiv(PrivateFileRules::MAX_TURNED_PIXELS, 1_000_000)]),
            default => __('validation.private_file_unavailable'),
        };
    }

    public static function megabytes(int $bytes): string
    {
        $megabytes = round($bytes / (1024 * 1024), 1);

        return ($megabytes === floor($megabytes) ? (string) (int) $megabytes : (string) $megabytes).' MB';
    }
}
