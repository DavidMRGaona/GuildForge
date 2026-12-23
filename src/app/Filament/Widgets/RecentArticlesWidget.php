<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Application\Services\DashboardWidgetConfigServiceInterface;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\ArticleResource;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class RecentArticlesWidget extends TableWidget
{
    protected static ?int $sort = 11;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return ArticleResource::canViewAny();
    }

    public function getTableHeading(): string
    {
        return __('Artículos recientes');
    }

    public function table(Table $table): Table
    {
        $limit = app(DashboardWidgetConfigServiceInterface::class)
            ->getLimit(static::class, 5);

        return $table
            ->query(
                ArticleModel::query()
                    ->withAuthorEvenIfGone()
                    ->where('is_published', true)
                    ->orderedByPublication()
                    ->limit($limit)
            )
            ->columns([
                TextColumn::make('title')
                    ->label(__('Título'))
                    ->limit(50)
                    ->url(fn (ArticleModel $record): ?string => ArticleResource::canEdit($record)
                        ? ArticleResource::getUrl('edit', ['record' => $record])
                        : null)
                    ->wrap(),
                TextColumn::make('author.display_name')
                    ->getStateUsing(fn (ArticleModel $record): ?string => $record->author->display_name ?? $record->author?->name)
                    ->label(__('Autor'))
                    ->visibleFrom('sm'),
                TextColumn::make('published_at')
                    ->label(__('Publicado'))
                    ->dateTime('d/m/Y H:i'),
            ])
            // The whole row opens the record: «Ver detalles» shows what narrow screens hide (core#399)
            ->recordActions([
                RowDetailsAction::makeIconButton(),
            ])
            ->paginated(false);
    }
}
