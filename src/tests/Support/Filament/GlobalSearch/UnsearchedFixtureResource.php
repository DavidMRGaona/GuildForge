<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use App\Filament\Resources\BaseResource;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;

/**
 * A resource that says nothing about the panel search: what the convention check must catch (core#978)
 */
final class UnsearchedFixtureResource extends BaseResource
{
    protected static ?string $model = TagModel::class;

    protected static ?string $slug = 'unsearched-things';

    protected static bool $shouldRegisterNavigation = false;
}
