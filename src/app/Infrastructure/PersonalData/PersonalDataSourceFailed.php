<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use RuntimeException;

/**
 * @internal Rolls back an erasure when one source fails (core#1055); never leaves the reader.
 */
final class PersonalDataSourceFailed extends RuntimeException
{
    public function __construct(public readonly string $key)
    {
        parent::__construct('A personal data source failed.');
    }
}
