<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use Filament\Actions\DeleteAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * A list of tags, five a page, with a page name of its own, as a widget sharing a page with others
 */
final class PaginatedTagsFixtureWidget extends TableWidget
{
    public string $mode = 'Default';

    public bool $loadsLater = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(TagModel::query())
            ->queryStringIdentifier('tags')
            ->paginationMode(PaginationMode::{$this->mode})
            ->paginationPageOptions([5])
            ->defaultSort('name')
            ->deferLoading($this->loadsLater)
            ->columns([TextColumn::make('name')->label('Nombre')->searchable()])
            ->recordActions([DeleteAction::make()]);
    }
}
