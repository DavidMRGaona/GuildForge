<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Legal\DTOs\LegalMailNoticeDTO;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PrivacyPolicyStateDTO;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\LegalMailNoticeRegistryInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Enums\PolicyNotAppliedReason;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;
use App\Domain\Legal\Exceptions\PolicyNotAppliedException;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Domain\Legal\Text\LegalEditorState;
use App\Domain\Legal\Text\LegalTextFingerprint;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Concerns\ManagesPageSettings;
use App\Filament\Forms\RichEditor\EditorImages;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Filament\Impersonation\ReadsOnly;
use App\Filament\Support\LegalLabels\LegalLabelsCatalog;
use App\Filament\Support\LegalLabels\LegalTextPage;
use App\Filament\Support\LegalLabels\UnknownLegalLabels;
use App\Filament\Support\LegalPolicy\AssembledPolicyPanel;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Legal\Templates\CookiePolicyTemplate;
use App\Infrastructure\Legal\Templates\LegalNoticeTemplate;
use App\Infrastructure\Legal\Templates\TermsTemplate;
use App\Infrastructure\Services\LegalPageService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use RuntimeException;
use Throwable;

/**
 * @property Schema $form
 */
final class LegalPagesSettings extends Page implements HasForms
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;
    use ManagesPageSettings;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    protected static ?int $navigationSort = 40;

    protected string $view = 'filament.pages.settings.legal-pages-settings';

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    /**
     * The email shown by the open preview, rendered when it opens, never while the modal is drawn:
     * inside Livewire's render Blade adds morph markers that break the email's Markdown (the
     * greeting shows as «# …», lines run together), and rendering it once keeps the frame from
     * reloading with new sample data on every later request.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $mailNoticePreviews = [];

    /**
     * Everything kept of the privacy policy as it was when the page opened (a fingerprint), whatever its mode
     * (core#1286): saving or applying is refused when somebody changed any of it meanwhile.
     */
    #[Locked]
    public string $loadedPolicyState = '';

    /**
     * The policy the site would have now, as the process that put it together answered (PolicyAssemblyOutput). Null until
     * the panel of the assembled mode is seen for the first time, and when it could not be put together.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $assembly = null;

    #[Locked]
    public bool $assemblyFailed = false;

    /**
     * The other three texts and their switches as they were when the page opened (a fingerprint): saving is refused when
     * another save changed them meanwhile (core#1286).
     */
    #[Locked]
    public string $loadedTextsState = '';

    /**
     * The version put in the editor from the history (core#1286), and the page it belongs to: saving records that the
     * text is a restored one while it is still that version's. Only the server sets them (never a form field).
     */
    #[Locked]
    public string $restoredVersion = '';

    #[Locked]
    public string $restoredPage = '';

    /** What the editor of the restored page held once the text was put in (a fingerprint): edited further, it is a new text */
    #[Locked]
    public string $restoredEditorState = '';

    /** The address parameter that carries the code (never the version): spent when the editor opens */
    public const string RESTORE_QUERY = 'restaurar';

    /** How long a version left for the editor waits for it */
    private const int RESTORE_SECONDS = 300;

    /**
     * The code of the version to bring in, as the address carries it. Livewire takes it from the address and drops it
     * from there once it is spent, so reloading never asks again.
     */
    #[Url(as: 'restaurar', except: '')]
    public string $restoreCode = '';

    /**
     * What each editor held when the page opened (a fingerprint per page): a text still held that way was not edited.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $loadedEditorStates = [];

    /** The section of the assembled policy, which holds its actions (core#1286) */
    public const string ASSEMBLED_POLICY_KEY = 'assembledPolicy';

    public static function getNavigationLabel(): string
    {
        return __('filament.pages.legal.title');
    }

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Site->getLabel();
    }

    public function getTitle(): string
    {
        return __('filament.pages.legal.title');
    }

    public static function canAccess(): bool
    {
        return self::userCan('pages.manage');
    }

    public function mount(SettingsServiceInterface $settingsService): void
    {
        $data = $this->loadSettings($settingsService);

        // A notice without saved text shows the module's default, so the admin can start from it
        foreach ($this->mailNotices() as $notice) {
            $saved = (string) $settingsService->get($this->noticeSettingKey($notice->key), '');
            $data[self::noticeFieldName($notice->key)] = trim($saved) !== '' ? $saved : $notice->defaultContent;
        }

        $policy = $this->policy();
        $data[PrivacyPolicyKeys::MODE] = $policy->mode->value;

        // With nothing applied there is nothing published, whatever a switch left on says
        if ($policy->mode === PrivacyPolicyMode::Assembled && ! $policy->hasApplied()) {
            $data[PrivacyPolicyKeys::PUBLISHED] = '';
        }

        $this->loadedPolicyState = $policy->fingerprint();
        $this->loadedTextsState = $this->textsState($this->readTexts());
        $this->form->fill($data);
        // What the editors held with the stored texts, before a restored one is put in
        $this->loadedEditorStates = $this->editorStates();

        if ($this->restoreFromHistory($data)) {
            $this->form->fill($data);
            $this->restoredEditorState = $this->editorStates()[$this->restoredPage] ?? '';
        }
    }

    /**
     * Leaves a version to restore for the editor to pick up (core#1286) and returns its code, which goes in the address.
     * The version waits in the cache under a key made of the session and the code (hashed, never in the clear), for a few
     * minutes and for one use: two tabs restoring at once each have their own entry and never write over each other, a
     * reload or Back and Forward only bring a spent code, which opens nothing, and another session (another account, once signed out and in) has
     * another key. A cache that fails is a refusal to restore, never an error page.
     *
     * @throws Throwable when the cache cannot keep it
     */
    public static function stageRestoration(string $versionId): string
    {
        $code = Str::random(40);

        if (! Cache::put(self::restoreCacheKey($code), $versionId, self::RESTORE_SECONDS)) {
            throw new RuntimeException('The version to restore could not be kept.');
        }

        return $code;
    }

    /**
     * The cache key of a code in this session.
     */
    public static function restoreCacheKey(string $code): string
    {
        return 'legal_pages.restore:'.hash('sha256', session()->getId()."\0".$code);
    }

    /**
     * The version a code stands for, once: taking it removes it. Null when the code is spent, old, from another
     * session or never given, or when the cache fails.
     */
    private function takeStagedRestoration(string $code): ?string
    {
        try {
            $id = Cache::pull(self::restoreCacheKey($code));
        } catch (Throwable $exception) {
            Log::warning('A version of a legal page left to restore could not be read', ['exception' => $exception::class]);

            return null;
        }

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }

    /**
     * Puts the text of the version the history left in the editor (core#1286). It only fills the form: nothing is
     * saved or published until the person saves, and the switch is left as it is.
     *
     * @param  array<string, mixed>  $data
     */
    private function restoreFromHistory(array &$data): bool
    {
        $code = $this->restoreCode;
        // The address stops asking for it from here on
        $this->restoreCode = '';
        $id = $this->takeStagedRestoration($code);

        if ($id === null) {
            // The address is clean after a reload, Back or Forward: a code that arrives and does not open anything is a failure
            if ($code !== '') {
                Notification::make()->title(__('filament.pages.legal.history.restored.not_opened'))->warning()->send();
            }

            return false;
        }

        try {
            $version = app(LegalPageVersionsInterface::class)->find($id);
        } catch (Throwable $exception) {
            Log::warning('A version of a legal page could not be read to restore it', ['exception' => $exception::class]);
            $version = null;
        }

        $prefix = $version === null ? null : (LegalPageService::LEGAL_PAGES[$version->page]['prefix'] ?? null);

        if ($version === null || $prefix === null) {
            Notification::make()->title(__('filament.pages.legal.history.restored.missing'))->warning()->send();

            return false;
        }

        $data[$prefix.'content'] = $version->content;

        // Whatever mode it was written in, a version comes back as a text of the association's own
        if ($version->page === PrivacyPolicyKeys::SLUG) {
            $data[PrivacyPolicyKeys::MODE] = PrivacyPolicyMode::Own->value;
        }

        $this->restoredVersion = $version->id;
        $this->restoredPage = $version->page;

        Notification::make()
            ->title(__('filament.pages.legal.history.restored.title'))
            ->body(__($version->page === PrivacyPolicyKeys::SLUG ? 'filament.pages.legal.history.restored.body_policy' : 'filament.pages.legal.history.restored.body', [
                'date' => app(TimezoneServiceInterface::class)->format($version->createdAt, 'd/m/Y H:i'),
                'page' => __('filament.pages.legal.history.pages.'.$version->page),
            ]))
            ->success()
            ->send();

        if ($version->redactedAt !== null) {
            Notification::make()
                ->title(__('filament.pages.legal.history.restored.covered_body', ['mark' => LegalDatumRedaction::MARK]))
                ->warning()
                ->persistent()
                ->send();
        }

        return true;
    }

    /**
     * The tab to open: the restored page's, or the first.
     */
    private function activeTabNumber(): int
    {
        $position = array_search($this->restoredPage, array_keys(LegalPageService::LEGAL_PAGES), true);

        // The first tab holds the data of the association, the legal pages follow in order
        return $position === false ? 1 : $position + 2;
    }

    /**
     * Form field name of a mail notice: setting keys contain characters the form state cannot hold.
     */
    public static function noticeFieldName(string $noticeKey): string
    {
        return 'legal_mail_notice__'.sha1($noticeKey);
    }

    public static function noticePreviewActionName(string $noticeKey): string
    {
        return 'preview_mail_notice_'.sha1($noticeKey);
    }

    public static function noticeRestoreActionName(string $noticeKey): string
    {
        return 'restore_mail_notice_'.sha1($noticeKey);
    }

    public static function noticeSectionKey(string $noticeKey): string
    {
        return 'legal_mail_notice_section_'.sha1($noticeKey);
    }

    private function noticeSettingKey(string $noticeKey): string
    {
        return 'legal_mail_notice:'.$noticeKey;
    }

    /**
     * Text to store for a notice: empty when it matches the module's default, so the site keeps
     * following later changes of the default.
     */
    private function noticeValueToStore(LegalMailNoticeDTO $notice, string $text): string
    {
        $text = trim($text);

        return $this->normaliseNoticeText($text) === $this->normaliseNoticeText($notice->defaultContent) ? '' : $text;
    }

    private function normaliseNoticeText(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    /**
     * @return list<LegalMailNoticeDTO>
     */
    private function mailNotices(): array
    {
        return app(LegalMailNoticeRegistryInterface::class)->all();
    }

    private function mailNoticesTab(): ?Tab
    {
        $notices = $this->mailNotices();

        if ($notices === []) {
            return null;
        }

        $sections = [];

        foreach ($notices as $notice) {
            $field = self::noticeFieldName($notice->key);

            $sections[] = Section::make($notice->label)
                ->key(self::noticeSectionKey($notice->key))
                ->description($notice->help)
                ->schema([
                    // The section heading already names the notice
                    Textarea::make($field)
                        ->label($notice->label)
                        ->hiddenLabel()
                        ->extraInputAttributes(['aria-label' => $notice->label])
                        ->rows(8)
                        ->helperText(__('filament.pages.legal.mail_notices.placeholders_help', [
                            'lista' => implode(', ', $notice->placeholders),
                        ]))
                        ->columnSpanFull(),
                ])
                ->footerActions([
                    Action::make(self::noticeRestoreActionName($notice->key))
                        ->label(__('filament.pages.legal.mail_notices.restore_default'))
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('gray')
                        ->action(function (Set $set) use ($notice, $field): void {
                            $set($field, $notice->defaultContent);
                        }),
                    Action::make(self::noticePreviewActionName($notice->key))
                        ->label(__('filament.pages.legal.mail_notices.preview'))
                        ->icon('heroicon-o-eye')
                        ->color('gray')
                        ->modalHeading(__('filament.pages.legal.mail_notices.preview_title', ['label' => $notice->label]))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('common.close'))
                        ->modalWidth('5xl')
                        ->mountUsing(function (Get $get) use ($notice, $field): void {
                            $text = trim((string) $get($field));

                            $this->mailNoticePreviews = [
                                $notice->key => ($notice->preview)($text !== '' ? $text : $notice->defaultContent),
                            ];
                        })
                        ->modalContent(fn (): View => view('filament.pages.settings.legal-mail-notice-preview', [
                            'html' => $this->mailNoticePreviews[$notice->key] ?? '',
                            'title' => $notice->label,
                        ])),
                ]);
        }

        return Tab::make(__('filament.pages.legal.tabs.mail_notices'))->schema($sections);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Tabs')
                    ->activeTab(fn (): int => $this->activeTabNumber())
                    ->tabs(array_filter([
                        Tab::make(__('filament.pages.legal.tabs.entity'))
                            ->schema([
                                TextInput::make('legal_entity_name')
                                    ->label(__('filament.pages.legal.fields.entity_name'))
                                    ->maxLength(255),
                                TextInput::make('legal_entity_cif')
                                    ->label(__('filament.pages.legal.fields.entity_cif'))
                                    ->maxLength(20),
                                TextInput::make('legal_entity_address')
                                    ->label(__('filament.pages.legal.fields.entity_address'))
                                    ->maxLength(500)
                                    ->columnSpanFull(),
                                TextInput::make('legal_entity_email')
                                    ->label(__('filament.pages.legal.fields.entity_email'))
                                    ->email()
                                    ->maxLength(255),
                                TextInput::make('legal_entity_phone')
                                    ->label(__('filament.pages.legal.fields.entity_phone'))
                                    ->tel()
                                    ->maxLength(20),
                                TextInput::make('legal_entity_dpo_email')
                                    ->label(__('filament.pages.legal.fields.entity_dpo_email'))
                                    ->helperText(__('filament.pages.legal.fields.entity_dpo_email_help'))
                                    ->email()
                                    ->maxLength(255),
                                TextInput::make('legal_entity_registry')
                                    ->label(__('filament.pages.legal.fields.entity_registry'))
                                    ->maxLength(500)
                                    ->columnSpanFull(),
                                TextInput::make('legal_entity_domain')
                                    ->label(__('filament.pages.legal.fields.entity_domain'))
                                    ->maxLength(255),
                            ])->columns(2),

                        Tab::make(__('filament.pages.legal.tabs.privacy'))
                            ->schema([
                                $this->modeField(),
                                Toggle::make(PrivacyPolicyKeys::PUBLISHED)
                                    ->label(__('filament.pages.legal.fields.published')),
                                $this->assembledPolicySection(),
                                // Both texts are saved with the page whichever is in sight: changing the mode loses nothing
                                EditorImages::configure(RichEditor::make(PrivacyPolicyKeys::ADDENDUM)
                                    ->label(__('filament.pages.legal.policy.addendum'))
                                    ->helperText(__('filament.pages.legal.policy.addendum_help'))
                                    ->visible(fn (Get $get): bool => $this->isMode($get, PrivacyPolicyMode::Assembled))
                                    ->dehydratedWhenHidden()
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                EditorImages::configure(RichEditor::make(PrivacyPolicyKeys::OWN_TEXT)
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->visible(fn (Get $get): bool => $this->isMode($get, PrivacyPolicyMode::Own))
                                    ->dehydratedWhenHidden()
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->unknownLabels(PrivacyPolicyKeys::ADDENDUM, PrivacyPolicyMode::Assembled),
                                $this->unknownLabels(PrivacyPolicyKeys::OWN_TEXT, PrivacyPolicyMode::Own),
                                $this->labelsTable(LegalTextPage::PrivacyPolicy),
                            ]),

                        Tab::make(__('filament.pages.legal.tabs.notice'))
                            ->schema([
                                Toggle::make('legal_notice_published')
                                    ->label(__('filament.pages.legal.fields.published')),
                                EditorImages::configure(RichEditor::make('legal_notice_content')
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->unknownLabels('legal_notice_content'),
                                $this->labelsTable(LegalTextPage::LegalNotice),
                            ]),

                        Tab::make(__('filament.pages.legal.tabs.cookies'))
                            ->schema([
                                Toggle::make('legal_cookies_published')
                                    ->label(__('filament.pages.legal.fields.published')),
                                EditorImages::configure(RichEditor::make('legal_cookies_content')
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->unknownLabels('legal_cookies_content'),
                                $this->labelsTable(LegalTextPage::CookiePolicy),
                            ]),

                        Tab::make(__('filament.pages.legal.tabs.terms'))
                            ->schema([
                                Toggle::make('legal_terms_published')
                                    ->label(__('filament.pages.legal.fields.published')),
                                EditorImages::configure(RichEditor::make('legal_terms_content')
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->unknownLabels('legal_terms_content'),
                                $this->labelsTable(LegalTextPage::Terms),
                            ]),

                        $this->mailNoticesTab(),
                    ]))
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    /**
     * The table of labels under an editor (core#1306): the data of the association, plus the labels that belong
     * to that page (see LegalTextPage). Worked out when the page is drawn.
     */
    private function labelsTable(LegalTextPage $page): ViewComponent
    {
        return ViewComponent::make('filament.components.legal-labels-table')
            ->viewData(fn (): array => [
                'groups' => app(LegalLabelsCatalog::class)->groups($page),
                'note' => $page->note(),
            ])
            ->columnSpanFull();
    }

    public function save(SettingsServiceInterface $settingsService): void
    {
        $formData = $this->form->getState();

        // The text and its version are written together: when the history cannot be written, nothing is saved
        try {
            DB::transaction(function () use ($settingsService, $formData): void {
                // The rows of the four texts are locked and read from the table, so two people saving at once
                // never undo each other, and a page opened with an older text never overwrites a newer one
                $before = app(LegalTextStoreInterface::class)->readForSave();
                $policy = $this->policy();

                // Undone with the rows just created to lock them, so a refused save leaves nothing behind
                if ($this->textsState($before) !== $this->loadedTextsState || $policy->fingerprint() !== $this->loadedPolicyState) {
                    throw new LegalTextChangedMeanwhileException;
                }

                // What each page shows now, or nothing when a datum its text uses cannot be read: that alone never
                // stops a save, only a page this save changes and that would still not be readable does
                $beforeShown = array_map($this->shownOrNull(...), $before);

                $formData = $this->keepTextsNotEdited($before, $policy, $formData);
                $formData[PrivacyPolicyKeys::MODE] = $this->modeToStore($policy, $formData);
                $this->saveSettings($settingsService, $formData);
                $this->recordVersions($before, $beforeShown, $this->textsAfter($before, $policy, $formData));
            });
        } catch (LegalTextChangedMeanwhileException) {
            $this->refused('filament.pages.legal.history.stale_title', __('filament.pages.legal.history.stale_body'));

            return;
        } catch (LegalTextNotReadableException $exception) {
            // Nothing was saved and the form keeps what was written
            $this->refused('filament.pages.legal.history.unreadable_title', __('filament.pages.legal.history.unreadable_body', ['pages' => $this->pageTitles($exception->pages)]));

            return;
        } catch (LegalHistoryNotWritableException $exception) {
            $this->refusedByHistory($exception);

            return;
        }

        $this->loadedTextsState = $this->textsState($this->readTexts());
        $this->loadedPolicyState = $this->policy()->fingerprint();
        $this->restoredVersion = '';
        $this->restoredPage = '';
        $this->restoredEditorState = '';
        $this->loadedEditorStates = $this->editorStates();

        foreach ($this->mailNotices() as $notice) {
            $settingsService->set(
                $this->noticeSettingKey($notice->key),
                $this->noticeValueToStore($notice, (string) ($formData[self::noticeFieldName($notice->key)] ?? '')),
            );
        }

        Notification::make()
            ->title(__('filament.pages.legal.saved'))
            ->success()
            ->send();

        $this->warnOfUnknownLabels();
    }

    private function policy(): PrivacyPolicyStateDTO
    {
        return app(LegalTextStoreInterface::class)->privacyPolicy();
    }

    private function isMode(Get $get, PrivacyPolicyMode $mode): bool
    {
        return $get(PrivacyPolicyKeys::MODE) === $mode->value;
    }

    /**
     * The mode this save leaves. It comes from the choice in the form only when it is one of the two, and the assembled
     * one is never stored before there is something applied to show: applying it is what goes to it (`modeField()`
     * refuses the save that would take a text or a published page away).
     *
     * @param  array<string, mixed>  $formData
     */
    private function modeToStore(PrivacyPolicyStateDTO $policy, array $formData): string
    {
        $chosen = PrivacyPolicyMode::tryFrom((string) ($formData[PrivacyPolicyKeys::MODE] ?? '')) ?? $policy->mode;

        if ($chosen === PrivacyPolicyMode::Assembled && ! $policy->hasApplied()) {
            return $policy->chosen ? $policy->mode->value : '';
        }

        return $chosen->value;
    }

    /**
     * What each page holds after this save: the form's text, or what it already held.
     *
     * @param  array<string, LegalPageSnapshotDTO>  $before
     * @param  array<string, mixed>  $formData
     * @return array<string, LegalPageSnapshotDTO>
     */
    private function textsAfter(array $before, PrivacyPolicyStateDTO $policy, array $formData): array
    {
        $after = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $after[$slug] = new LegalPageSnapshotDTO(
                array_key_exists($page['prefix'].'content', $formData) ? (string) $formData[$page['prefix'].'content'] : $before[$slug]->content,
                array_key_exists($page['prefix'].'published', $formData) ? (bool) $formData[$page['prefix'].'published'] : $before[$slug]->published,
            );
        }

        $after[PrivacyPolicyKeys::SLUG] = PrivacyPolicyStateDTO::fromStored(
            (string) $formData[PrivacyPolicyKeys::MODE],
            (string) ($formData[PrivacyPolicyKeys::OWN_TEXT] ?? ''),
            $policy->appliedText,
            (string) ($formData[PrivacyPolicyKeys::ADDENDUM] ?? ''),
            ($formData[PrivacyPolicyKeys::PUBLISHED] ?? false) ? '1' : '',
        )->inForce();

        return $after;
    }

    /**
     * The text and the switch of every legal page as they are stored now, read from the table and never from the
     * cache. With `$lock`, the rows are locked until the end of the transaction, as the daily review locks them.
     *
     * @return array<string, LegalPageSnapshotDTO> by page slug
     */
    private function readTexts(bool $lock = false): array
    {
        return app(LegalTextStoreInterface::class)->read($lock);
    }

    /**
     * What the texts are, to know whether another save changed them since this page opened. The privacy policy has a
     * state of its own, which also tells what its mode does not show (`loadedPolicyState`).
     *
     * @param  array<string, LegalPageSnapshotDTO>  $texts
     */
    private function textsState(array $texts): string
    {
        unset($texts[PrivacyPolicyKeys::SLUG]);

        return hash('sha256', (string) json_encode(array_map(static fn (LegalPageSnapshotDTO $text): array => [$text->content, $text->published], $texts)));
    }

    /**
     * What each editor held when the page opened, as the editor itself keeps it (a fingerprint): the stored text the
     * way the editor read it, before anyone touched it.
     *
     * @return array<string, string> by page slug, and the section of the association by its setting
     */
    private function editorStates(): array
    {
        $states = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $states[$slug] = LegalEditorState::fingerprint($this->data[$page['prefix'].'content'] ?? null);
        }

        $states[PrivacyPolicyKeys::ADDENDUM] = LegalEditorState::fingerprint($this->data[PrivacyPolicyKeys::ADDENDUM] ?? null);

        return $states;
    }

    /**
     * A stored text whose editor holds exactly what it held when the page opened was not edited: the form carries it as
     * the editor writes it, which may not be how it was stored, so it stays as it was stored. Saving another field
     * never rewrites such a text, nor makes a version in anybody's name. Any change in the editor, even a blank
     * line or a space between two words in bold and a link, is an edit and is saved as written.
     *
     * @param  array<string, LegalPageSnapshotDTO>  $before
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    private function keepTextsNotEdited(array $before, PrivacyPolicyStateDTO $policy, array $formData): array
    {
        $now = $this->editorStates();
        $stored = [PrivacyPolicyKeys::ADDENDUM => [PrivacyPolicyKeys::ADDENDUM, $policy->addendum]];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            // The editor of the policy holds the own text, whatever the page shows
            $stored[$slug] = [$page['prefix'].'content', $slug === PrivacyPolicyKeys::SLUG ? $policy->ownText : $before[$slug]->content];
        }

        foreach ($stored as $editor => [$key, $text]) {
            // With nothing stored the form offers the template: leaving it as it is accepts it, and it is saved
            if (array_key_exists($key, $formData) && trim($text) !== '' && ($this->loadedEditorStates[$editor] ?? null) === $now[$editor]) {
                $formData[$key] = $text;
            }
        }

        return $formData;
    }

    /**
     * Keeps a version of each page whose shown text changed with this save (core#1286): a new text, the data of
     * the association it fills in, or the switch.
     *
     * A page whose text cannot be read now (a period, a datum of the analytics tool or the cookies) never keeps the
     * sentence that stands in for it: a page this save changes, that stays published and still cannot be read,
     * stops the whole save. Unpublishing a page, and saving a text that no longer uses the datum, always work.
     *
     * @param  array<string, LegalPageSnapshotDTO>  $before
     * @param  array<string, string|null>  $beforeShown  what each page showed before, null when it could not be read
     * @param  array<string, LegalPageSnapshotDTO>  $after
     *
     * @throws LegalTextNotReadableException
     */
    private function recordVersions(array $before, array $beforeShown, array $after): void
    {
        $versions = app(LegalPageVersionsInterface::class);
        $actor = Auth::id();
        $blocked = [];
        $plan = [];

        foreach ($after as $slug => $now) {
            $changed = $now->content !== $before[$slug]->content || $now->published !== $before[$slug]->published || $now->kind !== $before[$slug]->kind;
            $shown = $this->shownOrNull($now);

            if ($shown === null) {
                // Unpublishing is always allowed, and a page nobody changed is the review's to keep when it can be read
                if ($changed && (! $before[$slug]->published || $now->published)) {
                    $blocked[] = $slug;
                }

                continue;
            }

            // Not changed and not readable before: nothing is known about what it showed, the review keeps it
            if (! $changed && $beforeShown[$slug] === null) {
                continue;
            }

            $plan[$slug] = [
                $beforeShown[$slug] === null ? null : new LegalPageSnapshotDTO($before[$slug]->content, $before[$slug]->published, $beforeShown[$slug], $before[$slug]->kind),
                new LegalPageSnapshotDTO($now->content, $now->published, $shown, $now->kind),
            ];
        }

        if ($blocked !== []) {
            throw new LegalTextNotReadableException($blocked);
        }

        foreach ($plan as $slug => [$was, $now]) {
            $reason = $now->kind === LegalTextKind::Own && $this->restoredFrom($slug) ? LegalVersionReason::Restored : LegalVersionReason::Saved;

            $versions->recordChange($slug, $was, $now, $actor === null ? null : (string) $actor, $reason);
        }
    }

    /**
     * What the text shows, or null when a datum it uses cannot be read now. The sentence that stands in for the
     * datum is never returned.
     */
    private function shownOrNull(LegalPageSnapshotDTO $text): ?string
    {
        return app(LegalTextRendererInterface::class)->renderReadableOrNull($text->content, $text->kind);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function pageTitles(array $slugs): string
    {
        return implode(', ', array_map(static fn (string $slug): string => '"'.__(LegalPageService::LEGAL_PAGES[$slug]['title_key']).'"', $slugs));
    }

    /**
     * Whether the text of a page is still the one restored from the history: edited further, it is a new text.
     */
    private function restoredFrom(string $slug): bool
    {
        if ($this->restoredVersion === '' || $this->restoredPage !== $slug) {
            return false;
        }

        return $this->restoredEditorState !== '' && ($this->editorStates()[$slug] ?? null) === $this->restoredEditorState;
    }

    /**
     * Whose text the policy is. The choice only changes what is in sight: the page goes on showing what it showed until
     * something is saved or applied.
     */
    private function modeField(): Radio
    {
        return Radio::make(PrivacyPolicyKeys::MODE)
            ->label(__('filament.pages.legal.policy.mode'))
            ->options([
                PrivacyPolicyMode::Assembled->value => __('filament.pages.legal.policy.modes.assembled'),
                PrivacyPolicyMode::Own->value => __('filament.pages.legal.policy.modes.own'),
            ])
            ->descriptions([
                PrivacyPolicyMode::Assembled->value => __('filament.pages.legal.policy.modes.assembled_help'),
                PrivacyPolicyMode::Own->value => __('filament.pages.legal.policy.modes.own_help'),
            ])
            ->helperText(__('filament.pages.legal.policy.mode_help'))
            ->required()
            ->live()
            ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                $policy = $this->policy();

                if ($value !== PrivacyPolicyMode::Assembled->value || $policy->hasApplied()) {
                    return;
                }

                // Nothing applied: saving would leave a published page, or the text there is, with nothing to show
                if ($policy->mode === PrivacyPolicyMode::Own || (bool) $get(PrivacyPolicyKeys::PUBLISHED)) {
                    $fail(__('filament.pages.legal.policy.apply_first'));
                }
            })
            ->columnSpanFull();
    }

    /**
     * The assembled policy, only to read: the last one applied, what would come out now and what changes between them.
     */
    private function assembledPolicySection(): Section
    {
        return Section::make(__('filament.pages.legal.policy.assembled_title'))
            ->key(self::ASSEMBLED_POLICY_KEY)
            ->description(__('filament.pages.legal.policy.assembled_description'))
            ->visible(fn (Get $get): bool => $this->isMode($get, PrivacyPolicyMode::Assembled))
            ->schema([
                ViewComponent::make('filament.pages.settings.assembled-policy')
                    ->viewData(fn (): array => app(AssembledPolicyPanel::class)->data($this->policy(), $this->assembled(), $this->assemblyFailed)),
            ])
            ->footerActions([
                Action::make('applyAssembledPolicy')
                    ->label(__('filament.pages.legal.policy.apply'))
                    ->icon('heroicon-o-check')
                    ->visible(fn (): bool => $this->canApply())
                    ->modalHeading(__('filament.pages.legal.policy.apply_heading'))
                    ->modalDescription(__('filament.pages.legal.policy.apply_description'))
                    ->modalSubmitActionLabel(__('filament.pages.legal.policy.apply'))
                    ->schema(fn (): array => $this->assembled()?->isComplete() !== false ? [] : [
                        ViewComponent::make('filament.pages.settings.assembled-policy-gaps')
                            ->viewData(fn (): array => ['gaps' => app(AssembledPolicyPanel::class)->gaps($this->assembled())]),
                        Checkbox::make('confirmation')
                            ->label(__('filament.pages.legal.policy.apply_checkbox'))
                            ->accepted()
                            ->validationMessages(['accepted' => __('filament.pages.legal.policy.apply_checkbox_required')]),
                    ])
                    ->action(function (array $data): void {
                        $this->applyAssembledPolicy((bool) ($data['confirmation'] ?? false));
                    }),
                Action::make('copyToOwnText')
                    ->label(__('filament.pages.legal.policy.copy'))
                    ->icon('heroicon-o-document-duplicate')
                    ->color('gray')
                    ->visible(fn (): bool => $this->policy()->hasApplied() || $this->assembled() instanceof PolicyAssemblyDTO)
                    ->modalHeading(__('filament.pages.legal.policy.copy_heading'))
                    ->modalDescription(fn (): string => __($this->policy()->hasApplied() ? 'filament.pages.legal.policy.copy_description' : 'filament.pages.legal.policy.copy_description_not_applied'))
                    ->modalSubmitActionLabel(__('filament.pages.legal.policy.copy'))
                    ->schema(fn (): array => $this->hasOwnText() ? [
                        Checkbox::make('confirmation')
                            ->label(__('filament.pages.legal.policy.copy_checkbox'))
                            ->accepted()
                            ->validationMessages(['accepted' => __('filament.pages.legal.policy.copy_checkbox_required')]),
                    ] : [])
                    ->action(function (array $data): void {
                        $this->copyToOwnText((bool) ($data['confirmation'] ?? false));
                    }),
                ReadOnlyActions::allow(Action::make('assembleAgain')
                    ->label(__('filament.pages.legal.policy.assemble_again'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->visible(fn (): bool => $this->assembly !== null || $this->assemblyFailed)
                    ->action(fn () => $this->assemblePolicy())),
            ])
            ->columnSpanFull();
    }

    /**
     * Puts the policy together to show it, in a process of its own. Asked by the page the first time the panel is
     * seen, never while the page is drawn: it takes a moment, and the other tabs do not need it. It saves nothing.
     */
    #[ReadsOnly]
    public function assemblePolicy(): void
    {
        abort_unless(self::userCan('pages.manage'), 403);

        $assembly = app(PolicyAssemblyRunnerInterface::class)->assemble();
        $this->assembly = $assembly instanceof PolicyAssemblyDTO ? PolicyAssemblyOutput::toArray($assembly) : null;
        $this->assemblyFailed = ! $assembly instanceof PolicyAssemblyDTO;
    }

    private function assembled(): ?PolicyAssemblyDTO
    {
        return $this->assembly === null ? null : PolicyAssemblyOutput::fromArray($this->assembly);
    }

    /**
     * There is something to apply: a policy that can be trusted and is not already what the page holds.
     */
    private function canApply(): bool
    {
        $assembly = $this->assembled();
        $policy = $this->policy();

        return $assembly instanceof PolicyAssemblyDTO
            && $assembly->modulesRead
            && ($policy->mode !== PrivacyPolicyMode::Assembled || $policy->appliedText !== $assembly->html);
    }

    /**
     * Applies what the person is looking at, and nothing else of the form: what is typed and not saved stays there.
     */
    private function applyAssembledPolicy(bool $gapsAccepted): void
    {
        abort_unless(self::userCan('pages.manage'), 403);

        $seen = $this->assembled();

        if (! $seen instanceof PolicyAssemblyDTO) {
            return;
        }

        $actor = Auth::id();

        try {
            app(AssembledPolicyInterface::class)->apply($seen->fingerprint(), $this->loadedPolicyState, $gapsAccepted, $actor === null ? null : (string) $actor);
        } catch (PolicyNotAppliedException $exception) {
            // What came out this time is what is shown from now on, so the person decides on it
            if ($exception->reason !== PolicyNotAppliedReason::GapsNotAccepted) {
                $this->assemblePolicy();
            }

            $this->refused('filament.pages.legal.policy.not_applied_title', __('filament.pages.legal.policy.not_applied.'.$exception->reason->value));

            return;
        } catch (LegalTextChangedMeanwhileException) {
            $this->refused('filament.pages.legal.history.stale_title', __('filament.pages.legal.history.stale_body'));

            return;
        } catch (LegalTextNotReadableException) {
            $this->refused('filament.pages.legal.policy.not_applied_title', __('filament.pages.legal.policy.not_applied.unreadable'));

            return;
        } catch (LegalHistoryNotWritableException $exception) {
            $this->refusedByHistory($exception);

            return;
        }

        $policy = $this->policy();
        // Only the policy was written: a change somebody made to another page meanwhile is still found out on saving
        $this->loadedPolicyState = $policy->fingerprint();

        Notification::make()
            ->title(__('filament.pages.legal.policy.applied_title'))
            ->body(__($policy->inForce()->published ? 'filament.pages.legal.policy.applied_published' : 'filament.pages.legal.policy.applied_unpublished'))
            ->success()
            ->send();
    }

    /**
     * Whether there is a text of the association's own, saved or being written, that a copy would replace.
     */
    private function hasOwnText(): bool
    {
        return $this->policy()->hasOwnText() || UnknownLegalLabels::textOf($this->data[PrivacyPolicyKeys::OWN_TEXT] ?? null) !== '';
    }

    /**
     * Puts the assembled policy, as applied, in the editor of the own text and goes to that mode. Like restoring a
     * version, nothing is saved or published until the person saves.
     */
    private function copyToOwnText(bool $confirmed): void
    {
        abort_unless(self::userCan('pages.manage') && ($confirmed || ! $this->hasOwnText()), 403);

        $policy = $this->policy();
        $assembly = $this->assembled();
        $text = ($policy->hasApplied() || ! $assembly instanceof PolicyAssemblyDTO ? $policy : $policy->applying($assembly->html))->assembledText();

        if (LegalTextFingerprint::blank($text)) {
            return;
        }

        $this->form->fill(array_merge($this->data ?? [], [
            PrivacyPolicyKeys::OWN_TEXT => $text,
            PrivacyPolicyKeys::MODE => PrivacyPolicyMode::Own->value,
        ]));

        Notification::make()
            ->title(__('filament.pages.legal.policy.copied_title'))
            ->body(__('filament.pages.legal.policy.copied_body'))
            ->warning()
            ->persistent()
            ->send();
    }

    /**
     * The labels of an editor nobody would fill in, said under it: the page would show them as they are written.
     */
    private function unknownLabels(string $field, ?PrivacyPolicyMode $mode = null): ViewComponent
    {
        return ViewComponent::make('filament.components.legal-unknown-labels')
            ->viewData(fn (): array => ['labels' => app(UnknownLegalLabels::class)->in($this->data[$field] ?? null)])
            ->visible(fn (Get $get): bool => (! $mode instanceof PrivacyPolicyMode || $this->isMode($get, $mode)) && app(UnknownLegalLabels::class)->in($this->data[$field] ?? null) !== [])
            ->columnSpanFull();
    }

    private function warnOfUnknownLabels(): void
    {
        $unknown = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $field = $slug === PrivacyPolicyKeys::SLUG && ($this->data[PrivacyPolicyKeys::MODE] ?? null) === PrivacyPolicyMode::Assembled->value
                ? PrivacyPolicyKeys::ADDENDUM
                : $page['prefix'].'content';
            $labels = app(UnknownLegalLabels::class)->in($this->data[$field] ?? null);

            if ($labels !== []) {
                $unknown[] = $this->pageTitles([$slug]).': '.implode(', ', $labels);
            }
        }

        if ($unknown !== []) {
            Notification::make()
                ->title(__('filament.pages.legal.unknown_labels.title'))
                ->body(e(implode('. ', $unknown)))
                ->warning()
                ->persistent()
                ->send();
        }
    }

    private function refused(string $title, string $body): void
    {
        Notification::make()->title(__($title))->body($body)->danger()->persistent()->send();
    }

    private function refusedByHistory(LegalHistoryNotWritableException $exception): void
    {
        $impersonating = $exception->isImpersonation();

        $this->refused(
            $impersonating ? 'filament.pages.legal.history.impersonating_title' : 'filament.pages.legal.history.not_saved_title',
            __($impersonating ? 'filament.pages.legal.history.impersonating_body' : 'filament.pages.legal.history.not_saved_body'),
        );
    }

    /**
     * Get the list of setting keys this page manages.
     *
     * @return array<string>
     */
    protected function getSettingsKeys(): array
    {
        return [
            'legal_entity_name',
            'legal_entity_cif',
            'legal_entity_address',
            'legal_entity_email',
            'legal_entity_phone',
            'legal_entity_dpo_email',
            'legal_entity_registry',
            'legal_entity_domain',
            PrivacyPolicyKeys::PUBLISHED,
            PrivacyPolicyKeys::OWN_TEXT,
            // Worked out by the server when saving (modeToStore)
            PrivacyPolicyKeys::MODE,
            PrivacyPolicyKeys::ADDENDUM,
            'legal_notice_published',
            'legal_notice_content',
            'legal_cookies_published',
            'legal_cookies_content',
            'legal_terms_published',
            'legal_terms_content',
        ];
    }

    /**
     * Get the list of field names that need JSON encoding/decoding.
     *
     * @return array<string>
     */
    protected function getJsonFields(): array
    {
        return [];
    }

    /**
     * Get the list of field names that are image uploads.
     *
     * @return array<string>
     */
    protected function getImageFields(): array
    {
        return [];
    }

    /**
     * @return array<string>
     */
    protected function getEncryptedFields(): array
    {
        return [];
    }

    /**
     * Get the default values for settings.
     *
     * @return array<string, mixed>
     */
    protected function getDefaultSettings(): array
    {
        return [
            'legal_entity_name' => 'GuildForge',
            'legal_entity_cif' => 'G00000000',
            'legal_entity_address' => 'Calle Ejemplo, 1, 28001 Madrid',
            'legal_entity_email' => 'contacto@guildforge.es',
            'legal_entity_phone' => '+34 600 000 000',
            'legal_entity_dpo_email' => 'privacidad@guildforge.es',
            'legal_entity_registry' => 'Inscrita en el Registro de Asociaciones de Ejemplo con el número 000000',
            'legal_entity_domain' => 'www.guildforge.es',
            'legal_privacy_published' => '',
            // An own text starts blank: who wants to start from the assembled one copies it (core#1286)
            PrivacyPolicyKeys::OWN_TEXT => '',
            'legal_notice_published' => '',
            'legal_notice_content' => LegalNoticeTemplate::content(),
            'legal_cookies_published' => '',
            'legal_cookies_content' => CookiePolicyTemplate::content(),
            'legal_terms_published' => '',
            'legal_terms_content' => TermsTemplate::content(),
        ];
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([
            ReadOnlyActions::allow(Action::make('history')
                ->label(__('filament.pages.legal.history.button'))
                ->icon('heroicon-o-clock')
                ->color('gray')
                // Another tab: what is typed and not saved here is not lost on the way
                ->url(LegalPageHistory::getUrl(), shouldOpenInNewTab: true)),
            $this->knowledgeGuideAction('core.panel.legal-pages'),
        ]);
    }
}
