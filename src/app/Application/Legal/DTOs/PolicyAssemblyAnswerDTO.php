<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * What asking for the assembled policy answers (core#1286): the policy, that it could not be put together, or that
 * somebody else is putting it together now.
 */
final readonly class PolicyAssemblyAnswerDTO
{
    private function __construct(
        public ?PolicyAssemblyDTO $assembly,
        public bool $busy,
    ) {}

    /**
     * @param  PolicyAssemblyDTO|null  $assembly  null when it could not be put together
     */
    public static function done(?PolicyAssemblyDTO $assembly): self
    {
        return new self($assembly, false);
    }

    public static function busy(): self
    {
        return new self(null, true);
    }
}
