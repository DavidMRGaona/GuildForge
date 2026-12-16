<?php

declare(strict_types=1);

namespace Tests\Support\Filament\GlobalSearch;

use App\Filament\Resources\BaseResource;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use Illuminate\Database\Eloquent\Model;

/**
 * Stands in for a module resource whose plural label is written in lower case so it reads well
 * inside a sentence (core#978). It has no pages, so its results lead to a fixed address.
 */
final class LowercaseLabelFixtureResource extends BaseResource
{
    public const string RESULT_URL = '/admin/fixture-things';

    protected static ?string $model = TagModel::class;

    protected static ?string $slug = 'lowercase-label-things';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return 'cosa de prueba';
    }

    public static function getPluralModelLabel(): string
    {
        return 'cosas de prueba';
    }

    public static function getGlobalSearchResultUrl(Model $record): string
    {
        return self::RESULT_URL;
    }
}
