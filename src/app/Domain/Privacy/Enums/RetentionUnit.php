<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Enums;

/**
 * The unit a retention period is counted in. Years follow the calendar, so «2 años» is the same
 * date two years before, leap days included.
 */
enum RetentionUnit: string
{
    case Days = 'days';
    case Years = 'years';
}
