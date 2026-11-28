<?php

declare(strict_types=1);

namespace App\Domain\Profiles\Exceptions;

use RuntimeException;

/**
 * Who may see a page of profiles could not be decided (core#871): a check about the viewer that some of
 * them need (email verification, association membership) failed. It carries no cause and no detail,
 * since a message may hold what a person can see; a list without those profiles is never given instead,
 * because it would be taken for a complete one.
 */
final class ProfileAccessUnavailableException extends RuntimeException
{
    public static function undecided(): self
    {
        return new self('Who may see the profiles could not be decided.');
    }
}
