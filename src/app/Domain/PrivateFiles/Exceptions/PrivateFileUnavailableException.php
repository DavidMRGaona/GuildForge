<?php

declare(strict_types=1);

namespace App\Domain\PrivateFiles\Exceptions;

use RuntimeException;

/**
 * The store could not be reached or did not answer as expected. It never carries a previous exception: a
 * download failure names the signed address it was reading.
 */
final class PrivateFileUnavailableException extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('The private file store is unavailable: '.$reason);
    }
}
