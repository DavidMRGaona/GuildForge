<?php

declare(strict_types=1);

namespace App\Domain\SystemErrors\Enums;

/**
 * The notice a server error is waiting for: written by the recorder, sent by the sweep (core#955).
 */
enum SystemErrorNotice: string
{
    /** Seen for the first time */
    case New = 'new';

    /** Marked as resolved, then seen again */
    case Returned = 'returned';
}
