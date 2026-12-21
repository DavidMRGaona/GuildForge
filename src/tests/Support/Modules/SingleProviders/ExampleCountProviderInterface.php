<?php

declare(strict_types=1);

namespace Tests\Support\Modules\SingleProviders;

/**
 * A second single-provider contract, for tests only: shows the registry and the resolver serve any
 * contract, not just the fee schedule.
 */
interface ExampleCountProviderInterface
{
    public function count(): int;
}
