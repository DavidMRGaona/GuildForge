<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use App\Filament\Resources\BaseResource;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\Support\Filament\ModalCreateFixtureResource\Pages\ListModalCreateThings;

/**
 * Stands in for a module's resource without a create page, whose records are created in a modal
 * (core#1237).
 */
final class ModalCreateFixtureResource extends BaseResource
{
    protected static ?string $model = TagModel::class;

    protected static ?string $slug = 'modal-create-things';

    protected static ?string $modelLabel = 'Tipo de documento';

    protected static ?string $pluralModelLabel = 'Tipos de documento';

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('name')->label('Nombre')->required()]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')->label('Nombre')]);
    }

    public static function getPages(): array
    {
        return ['index' => ListModalCreateThings::route('/')];
    }
}
