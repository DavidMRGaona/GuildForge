<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Pieces;

use RuntimeException;

/**
 * Why the pieces of a module were refused (core#1278): the class that is to blame and a closed reason,
 * never a text.
 *
 * @internal
 */
final class PiecesRefused extends RuntimeException
{
    public function __construct(public readonly string $class, public readonly string $reason, public readonly ?string $exception = null, public readonly ?string $detail = null)
    {
        parent::__construct('privacy policy pieces refused: '.$reason);
    }
}
