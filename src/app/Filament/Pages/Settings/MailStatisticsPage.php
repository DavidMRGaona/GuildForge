<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Mail\Enums\EmailStatus;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Support\NarrowTable;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

final class MailStatisticsPage extends Page implements HasTable
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.pages.settings.mail-statistics';

    public static function getNavigationLabel(): string
    {
        return __('filament.mail_statistics.title');
    }

    public function getTitle(): string
    {
        return __('filament.mail_statistics.title');
    }

    public static function canAccess(): bool
    {
        return self::userCan('mail.view_stats');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(EmailLogModel::query()->orderByDesc('created_at'))
            ->columns([
                TextColumn::make('recipient')
                    ->label(__('filament.mail_statistics.table.recipient'))
                    ->searchable()
                    // Emptied when the person's data was erased (core#1140). Not a placeholder: under
                    // one Filament draws no description, and the row would lose its date below xl
                    ->state(static fn (EmailLogModel $record): string => ($record->recipient ?? '') === '' ? '—' : $record->recipient)
                    // What and when, where they have no column of their own: the settings menu sits
                    // beside the page from md and leaves 320 px at 1024 (core#1238)
                    ->description(static fn (EmailLogModel $record): HtmlString => NarrowTable::until('xl', [
                        ($record->subject ?? '') === '' ? '—' : $record->subject,
                        $record->created_at === null ? '—' : app(TimezoneServiceInterface::class)->format($record->created_at, 'd/m/Y H:i'),
                    ]))
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::EMAIL_IN_SETTINGS]),

                TextColumn::make('subject')
                    ->label(__('filament.mail_statistics.table.subject'))
                    ->searchable()
                    ->placeholder('—')
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME])
                    ->visibleFrom('xl'),

                TextColumn::make('status')
                    ->label(__('filament.mail_statistics.table.status'))
                    ->badge()
                    ->formatStateUsing(static fn (EmailStatus $state): string => $state->label())
                    ->color(fn (EmailStatus $state): string => match ($state) {
                        EmailStatus::Sent => 'success',
                        EmailStatus::Failed => 'danger',
                        EmailStatus::Bounced => 'warning',
                        EmailStatus::Complained => 'danger',
                    }),

                TextColumn::make('mailer')
                    ->label(__('filament.mail_statistics.table.mailer'))
                    ->visibleFrom('2xl'),

                TextColumn::make('error_message')
                    ->label(__('filament.mail_statistics.table.error'))
                    ->placeholder('—')
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME])
                    ->visibleFrom('2xl')
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label(__('filament.mail_statistics.table.date'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->wrap()
                    ->visibleFrom('xl'),
            ])
            ->recordActions([RowDetailsAction::makeIconButton()])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('filament.mail_statistics.table.status'))
                    ->options(
                        collect(EmailStatus::cases())
                            ->mapWithKeys(fn (EmailStatus $status): array => [
                                $status->value => $status->label(),
                            ])
                            ->all()
                    ),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * @return array<class-string>
     */
    protected function getHeaderWidgets(): array
    {
        return [];
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('core.panel.mail')]);
    }
}
