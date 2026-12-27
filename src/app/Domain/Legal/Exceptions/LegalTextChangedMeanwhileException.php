<?php

declare(strict_types=1);

namespace App\Domain\Legal\Exceptions;

use RuntimeException;

/**
 * A legal text was saved by someone else since this page was opened (core#1286). Thrown inside the save's
 * transaction so everything it did, even the rows it created to lock, is undone.
 */
final class LegalTextChangedMeanwhileException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A legal text changed since the page was opened.');
    }
}
