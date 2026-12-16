<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Persistence\Eloquent\Models\SystemErrorModel;
use App\Infrastructure\SystemErrors\SystemErrorContext;
use App\Infrastructure\SystemErrors\SystemErrorDatabase;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Throwable;

/**
 * «Errores» (core#955): server errors grouped by fingerprint, with their module, how many times and
 * when. Never the error's text: the log has it. Changing an error's status is kept apart from the
 * request's transaction, so it is not offered while impersonating (and the service refuses it).
 */
final class SystemErrorsPage extends Page implements HasTable
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?int $navigationSort = 50;

    protected static ?string $slug = 'errores';

    /** Written out so the panel theme, which scans this folder, compiles it */
    private const string BREAK_ANYWHERE = '[overflow-wrap:anywhere]';

    protected string $view = 'filament.pages.system-errors';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::System->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return __('filament.system_errors.title');
    }

    public static function getNavigationBadge(): ?string
    {
        // Drawn on every panel page: the errors' own connection is closed again at once, and a count
        // that fails (a table missing while deploying, a timeout) leaves the badge out, never the menu
        $database = app(SystemErrorDatabase::class);
        try {
            $open = SystemErrorModel::query()->where('status', SystemErrorStatus::Open->value)->count();
        } catch (Throwable) {
            return null;
        } finally {
            $database->release();
        }

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public function getTitle(): string
    {
        return __('filament.system_errors.title');
    }

    public function getSubheading(): string
    {
        return __('filament.system_errors.subheading');
    }

    public static function canAccess(): bool
    {
        return self::userCan(SystemErrorsInterface::PERMISSION);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(SystemErrorModel::query())
            ->defaultSort('last_seen_at', 'desc')
            ->columns([
                TextColumn::make('exception_class')
                    ->label(__('filament.system_errors.fields.error'))
                    ->description(static fn (SystemErrorModel $record): string => $record->origin_file === null
                        ? $record->file.':'.$record->line
                        : __('filament.system_errors.fields.thrown_in', [
                            'file' => $record->file.':'.$record->line,
                            'origin' => $record->origin_file.':'.$record->origin_line,
                        ]))
                    ->searchable(['exception_class', 'file'])
                    ->wrap()
                    // Class names and paths have no spaces: without it they set the table's width
                    ->extraAttributes(['class' => self::BREAK_ANYWHERE]),
                TextColumn::make('status')
                    ->label(__('filament.system_errors.fields.status'))
                    ->formatStateUsing(static fn (SystemErrorStatus $state): string => __('filament.system_errors.statuses.'.$state->value))
                    ->badge()
                    ->color(static fn (SystemErrorStatus $state): string => match ($state) {
                        SystemErrorStatus::Open => 'danger',
                        SystemErrorStatus::Resolved => 'success',
                        SystemErrorStatus::Ignored => 'gray',
                    }),
                TextColumn::make('module')
                    ->label(__('filament.system_errors.fields.module'))
                    ->badge()
                    ->color('gray')
                    ->visibleFrom('sm'),
                TextColumn::make('occurrences')
                    ->label(__('filament.system_errors.fields.occurrences'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('last_seen_at')
                    ->label(__('filament.system_errors.fields.last_seen_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->visibleFrom('sm'),
                TextColumn::make('first_seen_at')
                    ->label(__('filament.system_errors.fields.first_seen_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->visibleFrom('xl'),
                TextColumn::make('context')
                    ->label(__('filament.system_errors.fields.context'))
                    ->formatStateUsing(static fn (SystemErrorModel $record, string $state): string => self::contextLabel($record->context_type, $state))
                    ->placeholder('—')
                    ->wrap()
                    ->extraAttributes(['class' => self::BREAK_ANYWHERE])
                    ->visibleFrom('2xl'),
                TextColumn::make('status_changed_at')
                    ->label(__('filament.system_errors.fields.status_changed_at'))
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->visibleFrom('2xl'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('filament.system_errors.fields.status'))
                    ->options($this->statusOptions())
                    ->default(SystemErrorStatus::Open->value),
                SelectFilter::make('module')
                    ->label(__('filament.system_errors.fields.module'))
                    ->options(static fn (): array => self::moduleOptions()),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    $this->resolveErrorAction(),
                    $this->ignoreErrorAction(),
                    $this->reopenErrorAction(),
                ]),
            ])
            ->emptyStateHeading(__('filament.system_errors.empty.heading'))
            ->emptyStateDescription(__('filament.system_errors.empty.description'))
            ->emptyStateIcon('heroicon-o-check-circle');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('core.panel.system-errors')]);
    }

    private function resolveErrorAction(): Action
    {
        return Action::make('resolveError')
            ->label(__('filament.system_errors.actions.resolve'))
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->authorize(static fn (): bool => self::userCan(SystemErrorsInterface::PERMISSION))
            ->visible(static fn (SystemErrorModel $record): bool => $record->status !== SystemErrorStatus::Resolved && self::mayChange())
            ->action(static function (SystemErrorModel $record): void {
                self::tell(app(SystemErrorsInterface::class)->markResolved($record->id), 'filament.system_errors.actions.resolved');
            });
    }

    private function ignoreErrorAction(): Action
    {
        return Action::make('ignoreError')
            ->label(__('filament.system_errors.actions.ignore'))
            ->icon('heroicon-o-bell-slash')
            ->authorize(static fn (): bool => self::userCan(SystemErrorsInterface::PERMISSION))
            ->visible(static fn (SystemErrorModel $record): bool => $record->status !== SystemErrorStatus::Ignored && self::mayChange())
            ->requiresConfirmation()
            ->modalHeading(__('filament.system_errors.actions.ignore_heading'))
            ->modalDescription(__('filament.system_errors.actions.ignore_description'))
            ->modalSubmitActionLabel(__('filament.system_errors.actions.ignore'))
            ->action(static function (SystemErrorModel $record): void {
                self::tell(app(SystemErrorsInterface::class)->ignore($record->id), 'filament.system_errors.actions.ignored');
            });
    }

    private function reopenErrorAction(): Action
    {
        return Action::make('reopenError')
            ->label(__('filament.system_errors.actions.reopen'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->authorize(static fn (): bool => self::userCan(SystemErrorsInterface::PERMISSION))
            ->visible(static fn (SystemErrorModel $record): bool => $record->status !== SystemErrorStatus::Open && self::mayChange())
            ->action(static function (SystemErrorModel $record): void {
                self::tell(app(SystemErrorsInterface::class)->reopen($record->id), 'filament.system_errors.actions.reopened');
            });
    }

    private static function mayChange(): bool
    {
        return ! app(ImpersonationContextInterface::class)->isActive();
    }

    private static function tell(bool $done, string $key): void
    {
        $done
            ? Notification::make()->success()->title(__($key))->send()
            : Notification::make()->warning()->title(__('filament.system_errors.actions.gone'))->send();
    }

    private static function contextLabel(?string $type, string $name): string
    {
        return in_array($type, [SystemErrorContext::ROUTE, SystemErrorContext::JOB, SystemErrorContext::COMMAND], true)
            ? __('filament.system_errors.contexts.'.$type, ['name' => $name])
            : $name;
    }

    /**
     * @return array<string, string>
     */
    private function statusOptions(): array
    {
        $options = [];
        foreach (SystemErrorStatus::cases() as $status) {
            $options[$status->value] = __('filament.system_errors.statuses.'.$status->value);
        }

        return $options;
    }

    /**
     * Modules with errors kept, whatever their status
     *
     * @return array<string, string>
     */
    private static function moduleOptions(): array
    {
        return SystemErrorModel::query()
            ->distinct()
            ->orderBy('module')
            ->pluck('module')
            ->mapWithKeys(static fn (mixed $module): array => [(string) $module => (string) $module])
            ->all();
    }
}
