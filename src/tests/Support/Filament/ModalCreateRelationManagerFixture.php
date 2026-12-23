<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * A related table whose records are created in a modal (core#1237): one create button with
 * Filament's heading and another that writes its own.
 */
final class ModalCreateRelationManagerFixture extends RelationManager
{
    protected static string $relationship = 'tags';

    public function form(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('name')->label('Nombre')->required()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('Tipo de documento')
            ->columns([TextColumn::make('name')->label('Nombre')])
            ->headerActions([
                CreateAction::make(),
                CreateAction::make('createWithOwnHeading')->modalHeading('Alta en el Registro Mercantil'),
            ]);
    }
}
