<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Exceptions;

use DomainException;

/**
 * A person's data could not be erased from every source, so nothing was (core#1055): thrown by the
 * anonymizers, whose transaction it rolls back. It names the failing sources only, never the person.
 */
final class PersonalDataErasureFailedException extends DomainException
{
    /**
     * @param  list<string>  $failedSources  source keys, or classes when no key could be read
     */
    private function __construct(public readonly array $failedSources)
    {
        parent::__construct('The personal data could not be erased from every source; nothing was erased.');
    }

    /**
     * @param  list<string>  $failedSources
     */
    public static function forSources(array $failedSources): self
    {
        return new self($failedSources);
    }
}
