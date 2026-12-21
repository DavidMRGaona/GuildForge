<?php

declare(strict_types=1);

namespace Tests\Support\Modules\SingleProviders;

final class FixedExampleCountProvider implements ExampleCountProviderInterface
{
    public function count(): int
    {
        return 7;
    }
}
