<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\Exceptions;

use DomainException;
use Throwable;

/**
 * A copy of somebody's data could not be prepared (core#1058). It reaches logs, `failed_jobs` and the
 * panel's «Errores»: it names the failing sources by key and an unexpected exception by class and
 * place only, never with that exception as its previous one, whose message may carry the data.
 */
final class PersonalDataArchiveException extends DomainException
{
    /**
     * @param  list<string>  $failedSources
     */
    private function __construct(string $message, public readonly array $failedSources = [])
    {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $failedSources  keys, or classes and module names when no key could be read
     */
    public static function forSources(array $failedSources): self
    {
        return new self('Personal data sources failed: '.implode(', ', $failedSources), $failedSources);
    }

    public static function notWritten(string $step): self
    {
        return new self('The personal data archive could not be written: '.$step);
    }

    public static function unexpected(Throwable $exception): self
    {
        return new self(sprintf('The personal data archive failed with %s at %s:%d', $exception::class, basename($exception->getFile()), $exception->getLine()));
    }
}
