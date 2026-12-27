<?php

declare(strict_types=1);

namespace Tests\Support\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use Filament\Actions\DeleteAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\Pagination\Paginator;

/**
 * A list of tags, five a page, with a page name of its own, as a widget sharing a page with others
 */
final class PaginatedTagsFixtureWidget extends TableWidget
{
    /** Null leaves the one Filament gives every table widget: simple */
    public ?string $mode = null;

    public bool $loadsLater = false;

    public bool $hasQuery = true;

    public function table(Table $table): Table
    {
        if ($this->mode !== null) {
            $table->paginationMode(PaginationMode::{$this->mode});
        }

        return $table
            ->when(
                $this->hasQuery,
                static fn (Table $table): Table => $table->query(TagModel::query()),
                static fn (Table $table): Table => $table->records(static fn (int $page): Paginator => TagModel::query()->orderBy('name')->simplePaginate(5, page: $page)),
            )
            ->queryStringIdentifier('tags')
            ->paginationPageOptions([5])
            ->defaultSort('name')
            ->deferLoading($this->loadsLater)
            ->columns([TextColumn::make('name')->label('Nombre')->searchable()])
            ->recordActions([DeleteAction::make()]);
    }
}
