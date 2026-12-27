<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * What a piece of text did between two versions (core#1286).
 */
enum LegalDiffKind: string
{
    case Same = 'same';
    case Added = 'added';
    case Removed = 'removed';
}
