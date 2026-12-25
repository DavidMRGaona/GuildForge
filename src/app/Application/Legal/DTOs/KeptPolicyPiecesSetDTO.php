<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * The copies asked for (core#1288). A module in neither list has no copy. One in `$unreadable` has one that
 * cannot be read or used, or nobody can tell: never the same as having none.
 */
final readonly class KeptPolicyPiecesSetDTO
{
    /**
     * @param  array<string, KeptPolicyPiecesDTO>  $texts  by module
     * @param  list<string>  $unreadable  modules, sorted
     */
    public function __construct(
        public array $texts,
        public array $unreadable = [],
    ) {}
}
