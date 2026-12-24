<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Exceptions;

use App\Domain\PersonalData\Requests\PersonalDataRequestRefusal;
use DomainException;

/**
 * The administration could not do something with somebody's personal data, and nothing changed
 * (core#1059). Never the person: it may reach a log.
 */
final class PersonalDataRequestRefusedException extends DomainException
{
    /**
     * @param  list<string>  $failedSources
     */
    private function __construct(
        public readonly PersonalDataRequestRefusal $reason,
        public readonly array $failedSources,
    ) {
        parent::__construct('A personal data request was refused: '.$reason->value);
    }

    /**
     * @param  list<string>  $failedSources  source keys, or classes and module names when no key could be read
     */
    public static function because(PersonalDataRequestRefusal $reason, array $failedSources = []): self
    {
        return new self($reason, array_values(array_unique($failedSources)));
    }
}
