<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use Illuminate\Database\Eloquent\Model;

/**
 * A model found in routes by its slug, never by its primary key.
 */
final class SluggedThing extends Model
{
    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
