<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use App\Filament\Resources\BaseResource;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Support\Collection;

/**
 * Stands in for module resources that share their plural label (core#1335). Each one says where
 * its entry sits in the menu and which record it finds; the results do not touch the database.
 */
abstract class SameNameFixtureResource extends BaseResource
{
    protected static ?string $model = TagModel::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $recordTitleAttribute = 'name';

    abstract protected static function foundTitle(): string;

    public static function getModelLabel(): string
    {
        return 'zona de prueba';
    }

    public static function getPluralModelLabel(): string
    {
        return 'zonas de prueba';
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    public static function getGlobalSearchResults(string $search): Collection
    {
        $title = static::foundTitle();

        return new Collection(str_contains($title, $search)
            ? [new GlobalSearchResult(title: $title, url: '/admin/fixture-zones')]
            : []);
    }
}
