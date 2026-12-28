<?php

declare(strict_types=1);

namespace App\Domain\Registration\Exceptions;

use RuntimeException;

/**
 * The site asks to accept its terms to create an account, and whoever creates this one did not (core#1308).
 */
final class TermsNotAcceptedException extends RuntimeException
{
    public static function make(): self
    {
        return new self('An account cannot be created without accepting the terms.');
    }
}
