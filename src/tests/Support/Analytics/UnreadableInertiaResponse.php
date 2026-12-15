<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An Inertia answer whose page cannot be read back once built.
 */
final class UnreadableInertiaResponse extends JsonResponse
{
    public function getData($assoc = false, $depth = 512): mixed
    {
        throw new RuntimeException('unreadable');
    }
}
