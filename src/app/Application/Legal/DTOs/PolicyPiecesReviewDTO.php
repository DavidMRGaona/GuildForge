<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\PolicyPiecesReviewOutcome;

/**
 * What asking a module what it says in the privacy policy did to the copy kept of it (core#1288).
 */
final readonly class PolicyPiecesReviewDTO
{
    /**
     * @param  string|null  $reason  for a refusal, a closed reason
     */
    public function __construct(
        public PolicyPiecesReviewOutcome $outcome,
        public ?string $reason = null,
    ) {}
}
