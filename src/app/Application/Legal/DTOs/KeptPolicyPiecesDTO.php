<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * The last thing a module said in the privacy policy that could be trusted, and the version of the module
 * that said it (core#1288).
 */
final readonly class KeptPolicyPiecesDTO
{
    /**
     * @param  string  $version  the one that said it
     * @param  string|null  $ranVersion  the last one that could run on this site, whatever it said (core#1319), null when nobody knows
     */
    public function __construct(
        public PolicyPiecesDTO $pieces,
        public string $version,
        public ?string $ranVersion = null,
    ) {}
}
