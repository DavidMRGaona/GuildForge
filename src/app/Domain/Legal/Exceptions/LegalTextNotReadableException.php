<?php

declare(strict_types=1);

namespace App\Domain\Legal\Exceptions;

use RuntimeException;

/**
 * A text that a save would publish uses a datum that cannot be read now (a period, a data of the analytics tool, the
 * cookies), so it cannot be kept as it would show (core#1286). Names the pages, never the text.
 */
final class LegalTextNotReadableException extends RuntimeException
{
    /**
     * @param  list<string>  $pages  slugs of the pages that cannot be saved
     */
    public function __construct(public readonly array $pages)
    {
        parent::__construct('A text of a legal page uses a datum that cannot be read now.');
    }
}
