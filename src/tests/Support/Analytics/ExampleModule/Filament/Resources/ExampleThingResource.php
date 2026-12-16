<?php

declare(strict_types=1);

namespace Tests\Support\Analytics\ExampleModule\Filament\Resources;

use App\Filament\Resources\BaseResource;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use Filament\Actions\DeleteAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\Support\Analytics\ExampleModule\Filament\Resources\ExampleThingResource\Pages\ListExampleThings;

/**
 * A module's resource for the panel's automatic usage events (core#943).
 */
final class ExampleThingResource extends BaseResource
{
    protected static ?string $model = TagModel::class;

    protected static ?string $slug = 'example-things';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('name')])
            ->recordActions([DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListExampleThings::route('/')];
    }
}
