<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * The last thing a module said in the privacy policy that could be trusted, and the version of the module
 * that said it (core#1288).
 */
final readonly class KeptPolicyPiecesDTO
{
    public function __construct(
        public PolicyPiecesDTO $pieces,
        public string $version,
    ) {}
}
