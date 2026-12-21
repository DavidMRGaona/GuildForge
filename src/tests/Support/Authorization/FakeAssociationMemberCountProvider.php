<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use Throwable;

/**
 * A members register for tests (core#1017): answers the count it was given, or throws the failure
 * it was given, and counts how often it was asked. Module tests use it to stand for the module that
 * keeps the register; bind the instance in the container and register its class.
 */
class FakeAssociationMemberCountProvider implements AssociationMemberCountProviderInterface
{
    public int $calls = 0;

    public function __construct(
        public int $count = 0,
        public ?Throwable $failure = null,
    ) {}

    public function currentCount(): int
    {
        $this->calls++;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        // @phpstan-ignore return.type (a negative count stands for a provider breaking the contract)
        return $this->count;
    }
}
