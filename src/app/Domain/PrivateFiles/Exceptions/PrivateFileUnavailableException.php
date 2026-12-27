<?php

declare(strict_types=1);

namespace App\Domain\PrivateFiles\Exceptions;

use RuntimeException;

/**
 * The store could not be reached or did not answer as expected. It never carries a previous exception: a
 * download failure names the signed address it was reading. `$missing` tells apart the file the store says
 * it does not have (core#1155), which trying again will not bring back.
 */
final class PrivateFileUnavailableException extends RuntimeException
{
    public private(set) bool $missing = false;

    /** The store answered, and it has no such file */
    public static function missing(): self
    {
        $exception = self::because('it does not have the file');
        $exception->missing = true;

        return $exception;
    }

    public static function because(string $reason): self
    {
        return new self('The private file store is unavailable: '.$reason);
    }
}
