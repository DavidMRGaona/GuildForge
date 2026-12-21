<?php

declare(strict_types=1);

namespace App\Application\Authorization\DTOs;

use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use InvalidArgumentException;

/**
 * How many association members there are now (core#1017): a count and where it comes from, or
 * nothing when no register is kept and no association member role is configured. A site that
 * does not say who its members are has no figure, never a 0.
 */
final readonly class AssociationMemberCountDTO
{
    private function __construct(
        public ?int $count,
        public ?AssociationMemberCountSource $source,
    ) {}

    public static function counted(int $count, AssociationMemberCountSource $source): self
    {
        if ($count < 0) {
            throw new InvalidArgumentException('An association member count cannot be negative.');
        }

        return new self($count, $source);
    }

    /** No provider and no usable association member role: nobody is a member, and that is not a count */
    public static function notConfigured(): self
    {
        return new self(null, null);
    }

    /**
     * @phpstan-assert-if-true int $this->count
     * @phpstan-assert-if-true AssociationMemberCountSource $this->source
     */
    public function isCounted(): bool
    {
        return $this->count !== null;
    }
}
