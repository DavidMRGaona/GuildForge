<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Exceptions;

use App\Domain\PersonalData\Exports\DataExportRefusal;
use DateTimeImmutable;
use DomainException;

/**
 * A copy of the account's data was not accepted (core#1058); `$availableAt` when it was too soon.
 */
final class DataExportRefusedException extends DomainException
{
    private function __construct(
        public readonly DataExportRefusal $reason,
        public readonly ?DateTimeImmutable $availableAt = null,
    ) {
        parent::__construct('The data export was refused: '.$reason->value);
    }

    public static function because(DataExportRefusal $reason): self
    {
        return new self($reason);
    }

    public static function tooSoon(DateTimeImmutable $availableAt): self
    {
        return new self(DataExportRefusal::TooSoon, $availableAt);
    }
}
