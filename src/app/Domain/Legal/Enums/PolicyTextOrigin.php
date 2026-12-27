<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Where the text of a module in the assembled privacy policy comes from (core#1286).
 */
enum PolicyTextOrigin: string
{
    /** The module says it itself */
    case Own = 'own';

    /** The copy kept of what it said (core#1288) */
    case Kept = 'kept';

    /** The core's reserve for it (core#1285) */
    case Reserve = 'reserve';
}
