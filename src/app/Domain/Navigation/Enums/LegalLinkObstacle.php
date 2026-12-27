<?php

declare(strict_types=1);

namespace App\Domain\Navigation\Enums;

/**
 * Why a menu link to a legal page is not drawn (core#1369)
 */
enum LegalLinkObstacle: string
{
    case Unpublished = 'unpublished';

    /** Whether it is published could not be checked */
    case Unknown = 'unknown';
}
