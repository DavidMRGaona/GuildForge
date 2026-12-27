<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Content\Services\RichTextSanitizerInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageVersionTextsDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Domain\Legal\Text\LegalTextDiff;
use App\Domain\Legal\Text\LegalTextFingerprint;
use App\Domain\Profiles\PublicName;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Filament\Support\NarrowTable;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionCoveringModel;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Services\LegalPageService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

/**
 * The versions of the legal pages (core#1286): who changed what and when, to read what a page said on a date, compare
 * it with the text now, or bring it back to the editor. Covering a personal datum has its own page (LegalDatumCovering).
 *
 * The list never loads the texts of the versions. Opening, comparing and restoring need `pages.manage`, checked again
 * when the action runs.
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
                    ])->toHtml().self::kindLine($record).self::redactedLine($record)))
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
            Action::make('coverDatum')
                ->label(__('filament.pages.legal.history.actions.cover'))
                ->icon('heroicon-o-eye-slash')
                ->color('danger')
                ->outlined()
                ->visible(static fn (): bool => LegalDatumCovering::canAccess())
                ->url(LegalDatumCovering::getUrl()),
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
            ->modalHeading(__('filament.pages.legal.history.actions.restore_heading'))
            // A policy always comes back as own text, whatever mode it was written in: the dialog says so
            ->modalDescription(static fn (?LegalPageVersionModel $record): string => __($record?->page === PrivacyPolicyKeys::SLUG ? 'filament.pages.legal.history.actions.restore_description_policy' : 'filament.pages.legal.history.actions.restore_description').($record?->redacted_at === null
                ? ''
                : ' '.__('filament.pages.legal.history.actions.restore_covered', ['mark' => LegalDatumRedaction::MARK])))
            ->modalSubmitActionLabel(__('filament.pages.legal.history.actions.restore_continue'))
            ->hidden(static fn (?LegalPageVersionModel $record): bool => ! $record instanceof LegalPageVersionModel)
            ->action(function (?LegalPageVersionModel $record) {
                if (! $record instanceof LegalPageVersionModel) {
                    return null;
                }

                // Nothing is left waiting in a role view or an impersonation (what it keeps is undone): say so
                if (app(ImpersonationContextInterface::class)->isActive()) {
                    Notification::make()->title(__('filament.pages.legal.history.restored.impersonating'))->warning()->send();

                    return null;
                }

                // The address carries a code that works once, not the version: the editor takes the version from the cache
                try {
                    $code = LegalPagesSettings::stageRestoration($record->id);
                } catch (Throwable $exception) {
                    Log::warning('A version of a legal page could not be left to restore', ['exception' => $exception::class]);
                    Notification::make()->title(__('filament.pages.legal.history.restored.not_opened'))->warning()->send();

                    return null;
                }

                return $this->redirect(LegalPagesSettings::getUrl([LegalPagesSettings::RESTORE_QUERY => $code]));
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

    /**
     * What a page would show now, published or not: the version is compared with the text the page uses, which for the
     * privacy policy depends on its mode.
     */
    private static function currentText(string $page): string
    {
        $current = app(LegalTextStoreInterface::class)->read()[$page] ?? null;

        return $current === null || $current->content === '' ? '' : app(LegalTextRendererInterface::class)->render($current->content, $current->kind);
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
            __('filament.pages.legal.history.kind') => $version->page === PrivacyPolicyKeys::SLUG ? (string) __('filament.pages.legal.history.kinds.'.$version->kind->value) : '',
            __('filament.pages.legal.history.columns.actor') => self::actorNameOf($version->changedBy),
            __('filament.pages.legal.history.columns.published') => $version->published ? __('filament.pages.legal.history.published_yes') : __('filament.pages.legal.history.published_no'),
            __('filament.pages.legal.history.columns.covered') => self::coverings($version->id),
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

    /**
     * Which of the two texts of the privacy policy a version holds. The other pages only have one.
     */
    private static function kindLine(LegalPageVersionModel $record): string
    {
        return $record->page === PrivacyPolicyKeys::SLUG ? '<span class="block">'.e(__('filament.pages.legal.history.kinds.'.$record->kind)).'</span>' : '';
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

    /**
     * Every day a datum was covered in the version, and who did it.
     */
    private static function coverings(string $versionId): string
    {
        return LegalPageVersionCoveringModel::query()->with('actor')->where('version_id', $versionId)->orderBy('covered_at')->orderBy('id')->get()
            ->map(static fn (LegalPageVersionCoveringModel $covering): string => __('filament.pages.legal.history.covered_by', [
                'date' => app(TimezoneServiceInterface::class)->format($covering->covered_at, 'd/m/Y'),
                'name' => $covering->actor === null ? __('filament.pages.legal.history.erased_actor') : PublicName::orAccountName($covering->actor->display_name, $covering->actor->name),
            ]))
            ->unique()
            ->implode(', ');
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
