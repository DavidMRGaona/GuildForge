<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Whose text a version holds (core#1286).
 */
enum LegalTextKind: string
{
    /** The text the association wrote */
    case Own = 'own';

    /** The policy the code put together from the modules */
    case Assembled = 'assembled';
}
