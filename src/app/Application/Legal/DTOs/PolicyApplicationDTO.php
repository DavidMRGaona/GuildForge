<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\PolicyNotAppliedReason;

/**
 * What came of applying the assembled privacy policy (core#1286): applied, or why not. Either way it carries the policy
 * that was put together this time, when there is one: whoever asked shows it without putting it together again.
 */
final readonly class PolicyApplicationDTO
{
    private function __construct(
        public ?PolicyNotAppliedReason $reason,
        public ?PolicyAssemblyDTO $assembly,
    ) {}

    public static function applied(PolicyAssemblyDTO $assembly): self
    {
        return new self(null, $assembly);
    }

    public static function refused(PolicyNotAppliedReason $reason, ?PolicyAssemblyDTO $assembly = null): self
    {
        return new self($reason, $assembly);
    }
}
