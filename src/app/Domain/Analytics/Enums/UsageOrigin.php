<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Enums;

/**
 * Who set a usage event going (core#943), carried by every event as `origin`: a person on the site,
 * the team from the panel, or the system itself (a job or a command nobody started from a page).
 */
enum UsageOrigin: string
{
    case Person = 'person';
    case Staff = 'staff';
    case System = 'system';
}
