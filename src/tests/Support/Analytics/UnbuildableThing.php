<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * A model that cannot be built, so how routes find it cannot be known.
 */
final class UnbuildableThing extends Model
{
    public function __construct()
    {
        throw new RuntimeException('cannot be built');
    }
}
