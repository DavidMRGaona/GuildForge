<?php

declare(strict_types=1);

namespace App\Domain\Media;

/**
 * Why a public image was not stored (core#1096).
 */
enum UploadedImageRefusal: string
{
    /** It holds no picture that can be read, or its metadata cannot be taken away for sure */
    case Unreadable = 'unreadable';

    /** Decoding it would take too much memory */
    case TooManyPixels = 'too_many_pixels';
}
