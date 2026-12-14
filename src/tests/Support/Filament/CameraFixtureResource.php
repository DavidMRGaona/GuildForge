<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use App\Filament\Resources\BaseResource;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\Support\Filament\CameraFixtureResource\Pages\CreateCameraThing;
use Tests\Support\Filament\CameraFixtureResource\Pages\EditCameraThing;
use Tests\Support\Filament\CameraFixtureResource\Pages\ListCameraThings;

/**
 * Stands in for a module's resource with a barcode scanner on its create and edit pages
 * (core#929): those two pages declare the camera, the list does not.
 */
final class CameraFixtureResource extends BaseResource
{
    protected static ?string $model = TagModel::class;

    protected static ?string $slug = 'camera-things';

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nombre')->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Nombre'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCameraThings::route('/'),
            'create' => CreateCameraThing::route('/create'),
            'edit' => EditCameraThing::route('/{record}/edit'),
        ];
    }
}
