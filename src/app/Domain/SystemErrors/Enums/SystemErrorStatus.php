<?php

declare(strict_types=1);

namespace App\Domain\SystemErrors\Enums;

/**
 * Where a server error stands (core#955). A resolved one that happens again opens again and is told
 * as returned; an ignored one keeps counting and never tells anybody.
 */
enum SystemErrorStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved';
    case Ignored = 'ignored';
}
