<?php

declare(strict_types=1);

namespace App\Domain\Legal\Exceptions;

use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Text\LegalDatumRedaction;
use RuntimeException;

/**
 * A datum is not covered (core#1286). It never carries the datum, nor a previous exception that might.
 */
final class LegalRedactionRefusedException extends RuntimeException
{
    private function __construct(public readonly LegalRedactionRefusal $reason)
    {
        parent::__construct('A datum of a legal text was not covered: '.$reason->value.'.');
    }

    public static function because(LegalRedactionRefusal $reason): self
    {
        return new self($reason);
    }

    /**
     * What the panel tells the person.
     */
    public function userMessage(): string
    {
        return __('filament.pages.legal.history.redaction.refusals.'.$this->reason->value, [
            'min' => LegalDatumRedaction::MIN_LENGTH,
            'max' => LegalDatumRedaction::MAX_LENGTH,
        ]);
    }
}
