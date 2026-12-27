<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Content\Services\RichTextSanitizerInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageVersionTextsDTO;
use App\Application\Legal\DTOs\LegalRedactionPreviewDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Domain\Legal\Text\LegalTextDiff;
use App\Domain\Legal\Text\LegalTextFingerprint;
use App\Domain\Profiles\PublicName;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Filament\Support\NarrowTable;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Services\LegalPageService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * The versions of the legal pages (core#1286): who changed what and when, to read what a page said on a date, compare
 * it with the text now, bring it back to the editor, or cover a personal datum that should not have been in it.
 *
 * The list never loads the texts of the versions. Opening, comparing and restoring need `pages.manage`, covering a datum
 * also `privacy.manage` (administration alone), checked again when the action runs.
 */
final class LegalPageHistory extends Page implements HasForms, HasTable
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;
    use InteractsWithTable {
        resolveTableRecord as private resolveTableRecordFromTable;
    }

    public const string PERMISSION = 'pages.manage';

    public const string COVER_PERMISSION = 'privacy.manage';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?string $slug = 'paginas-legales/historial';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.settings.legal-page-history';

    public function getTitle(): string
    {
        return __('filament.pages.legal.history.title');
    }

    public function getSubheading(): string
    {
        return __('filament.pages.legal.history.intro');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            LegalPagesSettings::getUrl() => __('filament.pages.legal.title'),
            self::getUrl() => __('filament.pages.legal.history.title'),
        ];
    }

    public static function canAccess(): bool
    {
        return self::userCan(self::PERMISSION);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(LegalPageVersionModel::query()->withoutTexts()->with('actor'))
            ->defaultSort(static fn (Builder $query) => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('reason')
                    ->label(__('filament.pages.legal.history.columns.reason'))
                    ->formatStateUsing(static fn (string $state): string => self::reasonLabel($state))
                    // When and who, where they have no column of their own
                    ->description(static fn (LegalPageVersionModel $record): HtmlString => new HtmlString(NarrowTable::until('xl', [
                        self::when($record),
                        __('filament.pages.legal.history.columns.actor') => self::actorName($record),
                    ])->toHtml().self::redactedLine($record)))
                    ->wrap(),
                TextColumn::make('created_at')
                    ->label(__('filament.pages.legal.history.columns.created_at'))
                    ->dateTime('d/m/Y H:i')
                    ->visibleFrom('xl'),
                TextColumn::make('actor_name')
                    ->label(__('filament.pages.legal.history.columns.actor'))
                    ->state(self::actorName(...))
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME])
                    ->visibleFrom('xl'),
                IconColumn::make('published')
                    ->label(__('filament.pages.legal.history.columns.published'))
                    ->boolean()
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('page')
                    ->label(__('filament.pages.legal.history.columns.page'))
                    ->options(self::pageOptions())
                    ->default(array_key_first(LegalPageService::LEGAL_PAGES))
                    ->selectablePlaceholder(false)
                    ->indicateUsing(static fn (): array => [])
                    ->query(static fn (Builder $query, array $data): Builder => $query->where('page', self::validPage($data['value'] ?? null))),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns(2)
            ->recordActions([
                ActionGroup::make([
                    $this->viewAction(),
                    $this->compareAction(),
                    $this->restoreAction(),
                    $this->coverAction(),
                    RowDetailsAction::make(),
                ]),
            ])
            ->recordAction('viewVersion')
            ->paginated([10, 25, 50])
            ->emptyStateHeading(__('filament.pages.legal.history.empty.heading'))
            ->emptyStateDescription(__('filament.pages.legal.history.empty.description'))
            ->emptyStateIcon('heroicon-o-clock');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([
            Action::make('backToEditor')
                ->label(__('filament.pages.legal.history.back'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(LegalPagesSettings::getUrl()),
            $this->knowledgeGuideAction('core.panel.legal-pages'),
        ]);
    }

    /**
     * A row key that is not an id is no row: the database would refuse it with an error.
     *
     * @return Model|array<string, mixed>|null
     */
    protected function resolveTableRecord(?string $key): Model|array|null
    {
        return $key !== null && ! Str::isUuid($key) ? null : $this->resolveTableRecordFromTable($key);
    }

    private function viewAction(): Action
    {
        return ReadOnlyActions::allow(Action::make('viewVersion')
            ->label(__('filament.pages.legal.history.actions.view'))
            ->icon('heroicon-o-eye')
            ->authorize(static fn (): bool => self::userCan(self::PERMISSION))
            ->slideOver()
            ->modalHeading(__('filament.pages.legal.history.actions.view_heading'))
            ->hidden(static fn (?LegalPageVersionModel $record): bool => ! $record instanceof LegalPageVersionModel)
            ->modalContent(static function (?LegalPageVersionModel $record): View {
                $version = $record instanceof LegalPageVersionModel ? app(LegalPageVersionsInterface::class)->find($record->id) : null;

                return view('filament.pages.legal-history.version', [
                    'version' => $version,
                    'details' => $version === null ? [] : self::details($version),
                    'html' => $version === null ? '' : app(RichTextSanitizerInterface::class)->sanitize($version->rendered, EditorImageOrigin::Legal),
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('filament.pages.legal.history.actions.close')));
    }

    private function compareAction(): Action
    {
        return ReadOnlyActions::allow(Action::make('compareVersion')
            ->label(__('filament.pages.legal.history.actions.compare'))
            ->icon('heroicon-o-arrows-right-left')
            ->authorize(static fn (): bool => self::userCan(self::PERMISSION))
            ->slideOver()
            ->modalHeading(__('filament.pages.legal.history.actions.compare_heading'))
            ->hidden(static fn (?LegalPageVersionModel $record): bool => ! $record instanceof LegalPageVersionModel)
            ->modalContent(static function (?LegalPageVersionModel $record): View {
                $version = $record instanceof LegalPageVersionModel ? app(LegalPageVersionsInterface::class)->find($record->id) : null;
                $current = $version === null ? '' : self::currentText($version->page);
                $sameText = $version !== null && LegalTextDiff::same($version->rendered, $current);

                return view('filament.pages.legal-history.compare', [
                    'version' => $version,
                    'details' => $version === null ? [] : self::details($version),
                    'blocks' => $version === null ? [] : LegalTextDiff::compare($version->rendered, $current),
                    'sameText' => $sameText,
                    // The words are the same but not the page: a link, an image or the format changed
                    'sameWords' => $version !== null && $sameText && ! self::sameMarkup($version->rendered, $current),
                    'currentIsEmpty' => LegalTextDiff::blocks($current) === [],
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('filament.pages.legal.history.actions.close')));
    }

    private function restoreAction(): Action
    {
        return ReadOnlyActions::allow(Action::make('restoreVersion')
            ->label(__('filament.pages.legal.history.actions.restore'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->authorize(static fn (): bool => self::userCan(self::PERMISSION))
            ->requiresConfirmation(static fn (LegalPageVersionModel $record): bool => $record->redacted_at !== null)
            ->modalHeading(__('filament.pages.legal.history.actions.restore_heading'))
            ->modalDescription(static fn (LegalPageVersionModel $record): string => (string) __('filament.pages.legal.history.actions.restore_description').($record->redacted_at === null
                ? ''
                : ' '.__('filament.pages.legal.history.actions.restore_covered', ['mark' => LegalDatumRedaction::MARK])))
            ->modalSubmitActionLabel(__('filament.pages.legal.history.actions.restore_continue'))
            ->hidden(static fn (?LegalPageVersionModel $record): bool => ! $record instanceof LegalPageVersionModel)
            ->action(function (?LegalPageVersionModel $record) {
                if (! $record instanceof LegalPageVersionModel) {
                    return null;
                }

                // Nothing waits in the session of a role view or an impersonation (what it keeps is undone): say so
                if (app(ImpersonationContextInterface::class)->isActive()) {
                    Notification::make()->title(__('filament.pages.legal.history.restored.impersonating'))->warning()->send();

                    return null;
                }

                // The address carries a code that works once, not the version: the editor takes the version from the session
                return $this->redirect(LegalPagesSettings::getUrl([LegalPagesSettings::RESTORE_QUERY => LegalPagesSettings::stageRestoration($record->id)]));
            }));
    }

    /**
     * Whether two texts draw the same page: their cleaned HTML, apart from the blanks between tags.
     */
    private static function sameMarkup(string $before, string $after): bool
    {
        $clean = static fn (string $html): string => LegalTextFingerprint::normalise(app(RichTextSanitizerInterface::class)->sanitize($html, EditorImageOrigin::Legal));

        return $clean($before) === $clean($after);
    }

    private function coverAction(): Action
    {
        return Action::make('coverDatum')
            ->label(__('filament.pages.legal.history.actions.cover'))
            ->icon('heroicon-o-eye-slash')
            ->color('danger')
            ->authorize(static fn (): bool => self::userCan(self::PERMISSION) && self::userCan(self::COVER_PERMISSION))
            ->modalHeading(__('filament.pages.legal.history.redaction.heading'))
            ->modalDescription(__('filament.pages.legal.history.redaction.description', ['mark' => LegalDatumRedaction::MARK]))
            ->modalSubmitActionLabel(__('filament.pages.legal.history.redaction.submit'))
            ->schema(static fn (LegalPageVersionModel $record): array => [
                TextInput::make('datum')
                    ->label(__('filament.pages.legal.history.redaction.datum'))
                    ->helperText(__('filament.pages.legal.history.redaction.datum_help'))
                    ->required()
                    ->minLength(LegalDatumRedaction::MIN_LENGTH)
                    ->maxLength(LegalDatumRedaction::MAX_LENGTH)
                    ->autocomplete(false)
                    ->live(debounce: 600),
                ViewComponent::make('filament.pages.legal-history.redaction-preview')
                    ->viewData(static fn (Get $get): array => self::previewData($record->id, (string) $get('datum')))
                    ->columnSpanFull(),
                Checkbox::make('everywhere')
                    ->label(__('filament.pages.legal.history.redaction.everywhere'))
                    ->visible(static fn (Get $get): bool => (self::previewFor($record->id, (string) $get('datum'))['preview']->inOtherVersions ?? 0) > 0),
                Checkbox::make('confirmation')
                    ->label(__('filament.pages.legal.history.redaction.confirmation'))
                    ->accepted()
                    ->validationMessages(['accepted' => __('filament.pages.legal.history.redaction.confirmation_required')]),
            ])
            ->action(static function (LegalPageVersionModel $record, array $data): void {
                self::cover($record->id, (string) ($data['datum'] ?? ''), (bool) ($data['everywhere'] ?? false));
            });
    }

    /**
     * What the person sees under the datum they type: how many times it is there, or why it cannot be covered.
     *
     * @return array{preview: ?LegalRedactionPreviewDTO, refusal: ?string}
     */
    private static function previewFor(string $versionId, string $datum): array
    {
        if (trim($datum) === '') {
            return ['preview' => null, 'refusal' => null];
        }

        // Counted once for each request: the form asks again for each field that shows it
        static $asked = [];
        $key = $versionId.'|'.sha1($datum);

        if (! isset($asked[$key])) {
            try {
                $asked[$key] = ['preview' => app(LegalVersionRedactionInterface::class)->preview((string) Auth::id(), $versionId, $datum), 'refusal' => null];
            } catch (LegalRedactionRefusedException $exception) {
                $asked[$key] = ['preview' => null, 'refusal' => $exception->userMessage()];
            }
        }

        return $asked[$key];
    }

    /**
     * What the preview view draws: the preview or the refusal, and the names of the pages whose last version stays.
     *
     * @return array{preview: ?LegalRedactionPreviewDTO, refusal: ?string, stillInPages: string}
     */
    private static function previewData(string $versionId, string $datum): array
    {
        $asked = self::previewFor($versionId, $datum);

        return $asked + ['stillInPages' => self::pageNames($asked['preview']->stillIn ?? [])];
    }

    /**
     * @param  list<string>  $slugs
     */
    private static function pageNames(array $slugs): string
    {
        return implode(', ', array_map(static fn (string $slug): string => '"'.__(LegalPageService::LEGAL_PAGES[$slug]['title_key']).'"', $slugs));
    }

    private static function cover(string $versionId, string $datum, bool $everywhere): void
    {
        try {
            $result = app(LegalVersionRedactionInterface::class)->cover((string) Auth::id(), $versionId, $datum, $everywhere);
        } catch (LegalRedactionRefusedException $exception) {
            Notification::make()->danger()->title(__('filament.pages.legal.history.redaction.not_covered'))->body($exception->userMessage())->persistent()->send();

            return;
        }

        $notification = Notification::make()->success()->title(trans_choice('filament.pages.legal.history.redaction.covered', $result->versions, ['count' => $result->versions]));

        if ($result->stillIn !== []) {
            // It says where it still is, so nobody thinks it is gone: the last version of a page is taken out by editing the text
            $notification->body(__('filament.pages.legal.history.redaction.covered_still_in', ['pages' => self::pageNames($result->stillIn)]))->persistent();
        }

        $notification->send();
    }

    /**
     * What a page would show now, saved or not published: the version is compared with the text in the editor's store.
     */
    private static function currentText(string $page): string
    {
        $prefix = LegalPageService::LEGAL_PAGES[$page]['prefix'] ?? null;

        if ($prefix === null) {
            return '';
        }

        $stored = (string) app(SettingsServiceInterface::class)->getStored($prefix.'content', '');

        return $stored === '' ? '' : app(LegalTextRendererInterface::class)->render($stored);
    }

    /**
     * @return array<string, string>
     */
    private static function details(LegalPageVersionTextsDTO $version): array
    {
        $zone = app(TimezoneServiceInterface::class);

        return array_filter([
            __('filament.pages.legal.history.columns.page') => (string) (self::pageOptions()[$version->page] ?? $version->page),
            __('filament.pages.legal.history.columns.created_at') => $zone->format($version->createdAt, 'd/m/Y H:i'),
            __('filament.pages.legal.history.columns.reason') => self::reasonLabel($version->reason->value),
            __('filament.pages.legal.history.columns.actor') => self::actorNameOf($version->changedBy),
            __('filament.pages.legal.history.columns.published') => $version->published ? __('filament.pages.legal.history.published_yes') : __('filament.pages.legal.history.published_no'),
            __('filament.pages.legal.history.columns.covered') => $version->redactedAt instanceof \DateTimeImmutable ? __('filament.pages.legal.history.covered_on', ['date' => $zone->format($version->redactedAt, 'd/m/Y')]) : '',
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * @return array<string, string>
     */
    private static function pageOptions(): array
    {
        $options = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $options[$slug] = (string) __('filament.pages.legal.history.pages.'.$slug);
        }

        return $options;
    }

    private static function validPage(mixed $page): string
    {
        return is_string($page) && isset(LegalPageService::LEGAL_PAGES[$page]) ? $page : (string) array_key_first(LegalPageService::LEGAL_PAGES);
    }

    private static function reasonLabel(string $reason): string
    {
        $known = LegalVersionReason::tryFrom($reason);

        return $known === null ? $reason : (string) __('filament.pages.legal.history.reasons.'.$known->value);
    }

    private static function when(LegalPageVersionModel $record): string
    {
        return app(TimezoneServiceInterface::class)->format($record->created_at, 'd/m/Y H:i');
    }

    private static function actorName(LegalPageVersionModel $record): string
    {
        if ($record->changed_by === null) {
            return (string) __('filament.pages.legal.history.no_actor');
        }

        return $record->actor === null
            ? (string) __('filament.pages.legal.history.erased_actor')
            : PublicName::orAccountName($record->actor->display_name, $record->actor->name);
    }

    private static function actorNameOf(?string $accountId): string
    {
        if ($accountId === null) {
            return (string) __('filament.pages.legal.history.no_actor');
        }

        $account = UserModel::query()->withTrashed()->find($accountId);

        return $account === null ? (string) __('filament.pages.legal.history.erased_actor') : PublicName::orAccountName($account->display_name, $account->name);
    }

    private static function redactedLine(LegalPageVersionModel $record): string
    {
        if ($record->redacted_at === null) {
            return '';
        }

        return '<span class="mt-1 block text-xs font-medium text-warning-700 dark:text-warning-400">'
            .e(__('filament.pages.legal.history.covered_on', ['date' => app(TimezoneServiceInterface::class)->format($record->redacted_at, 'd/m/Y')]))
            .'</span>';
    }
}
