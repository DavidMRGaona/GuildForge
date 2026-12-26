<?php

declare(strict_types=1);

namespace Tests\Support\Association\Grants;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use Throwable;

/**
 * A provider of received grants for tests (core#1026): answers the grants it was given, or throws
 * the failure it was given, and counts how many times it was asked. Module tests use it, through
 * FakesReceivedGrants, to stand for the module that keeps the grants.
 */
class FakeReceivedGrantsProvider implements ReceivedGrantsProviderInterface
{
    public int $calls = 0;

    /**
     * @param  list<ReceivedGrantDTO>  $grants
     */
    public function __construct(
        public array $grants = [],
        public ?Throwable $failure = null,
    ) {}

    public function receivedGrants(): array
    {
        $this->calls++;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->grants;
    }
}
