<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use Illuminate\Database\Eloquent\Model;

/**
 * A model found in routes by a handle: not its primary key, but it names somebody all the same.
 */
final class HandledThing extends Model
{
    public function getRouteKeyName(): string
    {
        return 'handle';
    }
}
