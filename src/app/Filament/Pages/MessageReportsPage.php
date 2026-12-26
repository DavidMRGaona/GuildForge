<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Application\Messaging\Services\MessageModerationInterface;
use App\Domain\Messaging\Enums\ModerationOutcome;
use App\Domain\Messaging\Enums\ReportReason;
use App\Domain\Messaging\Enums\ReportResolution;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Profiles\PublicName;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Filament\Resources\UserResource;
use App\Filament\Support\DecisionReasonFields;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * «Mensajes denunciados» (core#906): reports of private messages, never the conversations. The
 * moderation reads only the frozen copy taken when each one was reported, with the account that
 * really wrote the message, and can hide it, leave it, or withdraw private messages from its author
 * for a while and give them back. The author is told why (core#1317). Every action needs
 * `messages.moderate`, asks for a box to be ticked and is logged with ids only.
 */
final class MessageReportsPage extends Page implements HasTable
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithTable;

    public const string FILTER_OPEN = 'open';

    public const string FILTER_RESOLVED = 'resolved';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-flag';

    protected static ?int $navigationSort = 40;

    protected static ?string $slug = 'mensajes-denunciados';

    protected string $view = 'filament.pages.message-reports';

    /** @var array<string, string>|null public names of the authors on the page drawn */
    private ?array $authors = null;

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Communication->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return __('filament.message_reports.title');
    }

    public static function getNavigationBadge(): ?string
    {
        $open = self::reportsQuery()->whereNull('resolution')->count();

        return $open > 0 ? (string) $open : null;
    }

    /**
     * Reports the signed-in moderator may answer: never those about their own messages, which they
     * neither see nor count.
     *
     * @return Builder<MessagingReportModel>
     */
    private static function reportsQuery(): Builder
    {
        $viewer = auth()->id();

        return MessagingReportModel::query()->where(static fn (Builder $query): Builder => $query
            ->whereNull('message_author_id')
            ->orWhere('message_author_id', '!=', strtolower((string) $viewer)));
    }

    public function getTitle(): string
    {
        return __('filament.message_reports.title');
    }

    public function getSubheading(): string
    {
        return __('filament.message_reports.subheading');
    }

    public static function canAccess(): bool
    {
        return self::userCan(MessageModerationInterface::PERMISSION);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(self::reportsQuery())
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reason')
                    ->label(__('filament.message_reports.fields.reason'))
                    ->formatStateUsing(static fn (ReportReason $state): string => __('messaging.reports.reasons.'.$state->value))
                    ->description(fn (MessagingReportModel $record): string => $this->authorName($record))
                    ->wrap(),
                TextColumn::make('resolution')
                    ->label(__('filament.message_reports.fields.status'))
                    ->state(static fn (MessagingReportModel $record): string => $record->resolution->value ?? self::FILTER_OPEN)
                    ->formatStateUsing(static fn (string $state): string => __('filament.message_reports.statuses.'.$state))
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        self::FILTER_OPEN => 'warning',
                        ReportResolution::Hidden->value => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('created_at')
                    ->label(__('filament.message_reports.fields.created_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->visibleFrom('sm'),
                TextColumn::make('note')
                    ->label(__('filament.message_reports.fields.note'))
                    ->placeholder('—')
                    ->limit(80)
                    ->wrap()
                    ->visibleFrom('xl'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('filament.message_reports.fields.status'))
                    ->options([
                        self::FILTER_OPEN => __('filament.message_reports.statuses.open'),
                        self::FILTER_RESOLVED => __('filament.message_reports.statuses.resolved'),
                    ])
                    ->default(self::FILTER_OPEN)
                    ->query(static fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        self::FILTER_OPEN => $query->whereNull('resolution'),
                        self::FILTER_RESOLVED => $query->whereNotNull('resolution'),
                        default => $query,
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    $this->viewAction(),
                    RowDetailsAction::make(),
                    $this->hideAction(),
                    $this->dismissAction(),
                    $this->restrictAction(),
                    $this->giveBackAction(),
                ]),
            ])
            ->recordAction('viewCopy')
            ->emptyStateHeading(__('filament.message_reports.empty.heading'))
            ->emptyStateDescription(__('filament.message_reports.empty.description'))
            ->emptyStateIcon('heroicon-o-flag');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('core.panel.message-reports')]);
    }

    private function viewAction(): Action
    {
        return ReadOnlyActions::allow(Action::make('viewCopy')
            ->label(__('filament.message_reports.actions.view'))
            ->icon('heroicon-o-eye')
            ->authorize(static fn (): bool => self::userCan(MessageModerationInterface::PERMISSION))
            ->slideOver()
            ->modalHeading(__('filament.message_reports.actions.view_heading'))
            ->modalContent(static fn (MessagingReportModel $record): View => view('filament.pages.message-reports.copy', [
                'copy' => app(MessageModerationInterface::class)->copy($record->id),
                'authorUrl' => $record->message_author_id === null ? null : self::authorUrl($record->message_author_id),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('filament.message_reports.actions.close')));
    }

    private function hideAction(): Action
    {
        return Action::make('hideMessage')
            ->label(__('filament.message_reports.actions.hide'))
            ->icon('heroicon-o-eye-slash')
            ->color('danger')
            ->authorize(static fn (): bool => self::userCan(MessageModerationInterface::PERMISSION))
            ->visible(static fn (MessagingReportModel $record): bool => $record->resolution === null && $record->message_id !== null)
            ->modalHeading(__('filament.message_reports.actions.hide_heading'))
            ->modalDescription(__('filament.message_reports.actions.hide_description'))
            ->modalSubmitActionLabel(__('filament.message_reports.actions.hide'))
            ->schema([
                ...DecisionReasonFields::make('message', __('filament.message_reports.fields.hide_reason_help')),
                $this->confirmation(),
            ])
            ->action(static function (MessagingReportModel $record, array $data): void {
                $outcome = app(MessageModerationInterface::class)->hide((string) Auth::id(), $record->id, (string) ($data['reason'] ?? ''));
                self::tellOutcome($outcome, 'filament.message_reports.actions.hidden');
            });
    }

    private function dismissAction(): Action
    {
        return Action::make('dismissReport')
            ->label(__('filament.message_reports.actions.dismiss'))
            ->icon('heroicon-o-check')
            ->authorize(static fn (): bool => self::userCan(MessageModerationInterface::PERMISSION))
            ->visible(static fn (MessagingReportModel $record): bool => $record->resolution === null)
            ->modalHeading(__('filament.message_reports.actions.dismiss_heading'))
            ->modalDescription(__('filament.message_reports.actions.dismiss_description'))
            ->modalSubmitActionLabel(__('filament.message_reports.actions.dismiss'))
            ->schema([$this->confirmation()])
            ->action(static function (MessagingReportModel $record): void {
                $done = app(MessageModerationInterface::class)->dismiss((string) Auth::id(), $record->id);
                self::tell($done, 'filament.message_reports.actions.dismissed');
            });
    }

    private function restrictAction(): Action
    {
        return Action::make('restrictAuthor')
            ->label(__('filament.message_reports.actions.restrict'))
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->authorize(static fn (): bool => self::userCan(MessageModerationInterface::PERMISSION))
            ->visible(static fn (MessagingReportModel $record): bool => $record->message_author_id !== null
                && app(MessageModerationInterface::class)->mayRestrict((string) Auth::id(), $record->message_author_id))
            ->modalHeading(__('filament.message_reports.actions.restrict_heading'))
            ->modalDescription(__('filament.message_reports.actions.restrict_description'))
            ->modalSubmitActionLabel(__('filament.message_reports.actions.restrict'))
            ->schema([
                TextInput::make('days')
                    ->label(__('filament.message_reports.fields.days'))
                    ->integer()
                    ->required()
                    ->minValue(MessagingRules::RESTRICTION_MIN_DAYS)
                    ->maxValue(MessagingRules::RESTRICTION_MAX_DAYS)
                    ->default(7),
                ...DecisionReasonFields::make('withdrawal', __('filament.message_reports.fields.restrict_reason_help')),
                $this->confirmation(),
            ])
            ->action(static function (MessagingReportModel $record, array $data): void {
                $outcome = app(MessageModerationInterface::class)->restrict((string) Auth::id(), $record->id, (int) ($data['days'] ?? 0), (string) ($data['reason'] ?? ''));
                self::tellOutcome($outcome, 'filament.message_reports.actions.restricted');
            });
    }

    private function giveBackAction(): Action
    {
        return Action::make('giveBackToAuthor')
            ->label(__('filament.message_reports.actions.give_back'))
            ->icon('heroicon-o-lock-open')
            ->authorize(static fn (): bool => self::userCan(MessageModerationInterface::PERMISSION))
            ->visible(static fn (MessagingReportModel $record): bool => $record->message_author_id !== null
                && app(MessageModerationInterface::class)->mayGiveBack((string) Auth::id(), $record->message_author_id))
            ->modalHeading(__('filament.message_reports.actions.give_back_heading'))
            ->modalDescription(__('filament.message_reports.actions.give_back_description'))
            ->modalSubmitActionLabel(__('filament.message_reports.actions.give_back'))
            ->schema([$this->confirmation()])
            ->action(static function (MessagingReportModel $record): void {
                $outcome = app(MessageModerationInterface::class)->giveBack((string) Auth::id(), $record->id);
                self::tellOutcome($outcome, 'filament.message_reports.actions.given_back');
            });
    }

    private function confirmation(): Checkbox
    {
        return Checkbox::make('confirmation')
            ->label(__('filament.message_reports.fields.confirmation'))
            ->accepted()
            ->required();
    }

    private static function tell(bool $done, string $key): void
    {
        $done
            ? Notification::make()->success()->title(__($key))->send()
            : Notification::make()->warning()->title(__('filament.message_reports.actions.gone'))->send();
    }

    private static function tellOutcome(ModerationOutcome $outcome, string $key): void
    {
        if ($outcome !== ModerationOutcome::DoneWithoutTelling) {
            self::tell($outcome->isDone(), $key);

            return;
        }

        Notification::make()
            ->title(__($key))
            ->body(__('filament.message_reports.actions.not_told'))
            ->warning()
            ->persistent()
            ->send();
    }

    private static function authorUrl(string $userId): ?string
    {
        $viewer = Auth::user();
        $author = UserModel::withTrashed()->find($userId);

        // A link to the account only for whoever may edit it
        return $viewer instanceof UserModel && $author instanceof UserModel && $viewer->can('update', $author)
            ? UserResource::getUrl('edit', ['record' => $userId])
            : null;
    }

    /**
     * The public name of the account that wrote the reported message, read for the whole page at
     * once; the moderation sees it even when a party signed.
     */
    private function authorName(MessagingReportModel $record): string
    {
        $authorId = $record->message_author_id;
        if ($authorId !== null && ($this->authors === null || ! array_key_exists($authorId, $this->authors))) {
            // The authors of every row drawn, in one query
            $records = $this->getTableRecords();
            $ids = collect($records instanceof Collection ? $records->all() : $records->items())
                ->map(static fn (mixed $row): ?string => $row instanceof MessagingReportModel ? $row->message_author_id : null)
                ->push($authorId)
                ->filter()
                ->unique()
                ->values()
                ->all();
            $found = UserModel::query()->withTrashed()->whereKey($ids)
                ->get(['id', 'display_name', 'anonymized_at'])
                ->mapWithKeys(static fn (UserModel $user): array => [(string) $user->id => $user->anonymized_at === null && ! PublicName::isMissing($user->display_name) ? trim((string) $user->display_name) : ''])
                ->all();
            $this->authors = [...($this->authors ?? []), ...array_fill_keys($ids, ''), ...$found];
        }

        $name = $authorId === null ? '' : ($this->authors[$authorId] ?? '');

        return __('filament.message_reports.fields.author_line', ['name' => $name !== '' ? $name : __('messaging.people.erased')]);
    }
}
