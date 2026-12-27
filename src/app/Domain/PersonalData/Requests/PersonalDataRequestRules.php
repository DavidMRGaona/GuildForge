<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Requests;

/**
 * Fixed limits of what the administration does with somebody's personal data (core#1059).
 */
final class PersonalDataRequestRules
{
    /** The panel hands the ZIP over inside its own answer, held whole in memory with a third more */
    public const int MAX_COPY_BYTES = 20 * 1024 * 1024;

    /** Room left when the copy is made again with fewer files: the page changes a little too (core#1155) */
    public const int COPY_MARGIN_BYTES = 256 * 1024;
}
