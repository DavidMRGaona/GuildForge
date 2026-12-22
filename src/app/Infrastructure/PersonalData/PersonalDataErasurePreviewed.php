<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use RuntimeException;

/**
 * Ends the transaction of a previewed erasure (core#1057) so that it rolls back once every source
 * answered. Never leaves the reader.
 *
 * @internal
 */
final class PersonalDataErasurePreviewed extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The erasure was only previewed; nothing is kept.');
    }
}
