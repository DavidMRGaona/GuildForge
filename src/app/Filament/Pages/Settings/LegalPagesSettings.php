<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Content\Services\RichTextSanitizerInterface;
use App\Application\Legal\DTOs\LegalMailNoticeDTO;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalTemplateStatusDTO;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyReviewDTO;
use App\Application\Legal\DTOs\PrivacyPolicyStateDTO;
use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Application\Legal\Services\AssembledPolicyInterface;
use App\Application\Legal\Services\LegalMailNoticeRegistryInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTemplatesInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Legal\Enums\LegalTemplateRefusal;
use App\Domain\Legal\Enums\LegalTemplateState;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Enums\PolicyNotAppliedReason;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Domain\Legal\Text\LegalEditorState;
use App\Domain\Legal\Text\LegalTextFingerprint;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Concerns\ManagesPageSettings;
use App\Filament\Forms\RichEditor\EditorImages;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Filament\Impersonation\ReadsOnly;
use App\Filament\Livewire\AssembledPolicyPreview;
use App\Filament\Support\LegalLabels\LegalLabelsCatalog;
use App\Filament\Support\LegalLabels\LegalTextPage;
use App\Filament\Support\LegalLabels\UnknownLegalLabels;
use App\Filament\Support\LegalPolicy\AssembledPolicyPanel;
use App\Filament\Support\LegalText\LegalTextComparer;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Legal\Templates\CookiePolicyTemplate;
use App\Infrastructure\Legal\Templates\LegalNoticeTemplate;
use App\Infrastructure\Legal\Templates\TermsTemplate;
use App\Infrastructure\Services\LegalPageService;
use App\Infrastructure\Support\DailyWarnings;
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
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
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
     * the panel of the assembled mode, a component of its own, has it (`takeAssembly()`), and when it could not be put
     * together.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $assembly = null;

    /**
     * The other three texts and their switches as they were when the page opened (a fingerprint each): saving is refused
     * when another save changed any of them meanwhile (core#1286), and applying a template when its page changed. It is
     * empty in a page that was opened before there was one for each, so its save is refused like any other old one.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $loadedTexts = [];

    /**
     * The version of each template when the page opened (core#1307): applying another one is refused.
     *
     * @var array<string, int>
     */
    #[Locked]
    public array $seenTemplates = [];

    /**
     * The version of the template the editor offered, for the pages the site had saved no text of.
     *
     * @var array<string, int>
     */
    #[Locked]
    public array $offeredTemplates = [];

    /** @var array<string, LegalTemplateStatusDTO|null> asked several times while the page is drawn */
    private array $templateStatuses = [];

    /** The changes shown when the dialog to keep the applied policy opened (a fingerprint): only those are kept (core#1287) */
    #[Locked]
    public string $seenReview = '';

    /** Asked several times while the page is drawn */
    private ?PolicyReviewDTO $appliedPolicyReview = null;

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

    /**
     * The own text in the editor came from an old version or from a copy, so saving it replaces the one that is stored:
     * that one is kept in the history first.
     */
    #[Locked]
    public bool $ownTextReplaced = false;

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

    /** Filament's own event: the menu is drawn apart from the page, and its number changes with what is done here */
    public const string REDRAW_MENU = 'refresh-sidebar';

    /** What the panel of the assembled policy says when it has put it together */
    public const string ASSEMBLED = 'privacy-policy-assembled';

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

    /**
     * The pages with a template nobody has looked at (core#1307), and the privacy policy when the applied one no longer
     * fits the site (core#1287). It is drawn with every page of the panel, so what cannot be worked out is not counted
     * and the panel goes on.
     */
    public static function getNavigationBadge(): ?string
    {
        $notices = 0;

        foreach (['templates' => static fn (): int => app(LegalTemplatesInterface::class)->notices(), 'policy' => static fn (): int => (int) app(AppliedPolicyReviewInterface::class)->hasNotice()] as $what => $count) {
            try {
                $notices += self::canAccess() ? $count() : 0;
            } catch (Throwable $exception) {
                (new DailyWarnings('legal_notices:warned:', static fn (): CacheRepository => app(CacheRepository::class)))->warn(
                    $what,
                    'Some notices of the legal pages could not be counted, so the number of the menu leaves them out.',
                    ['what' => $what, 'exception' => $exception::class],
                );
            }
        }

        return $notices > 0 ? (string) $notices : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): string
    {
        return __('filament.pages.legal.template.navigation_badge');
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
        $this->loadedPolicyState = $policy->fingerprint();
        $this->loadedTexts = $this->textsState($this->readTexts());

        foreach (app(LegalTemplatesInterface::class)->pages() as $page) {
            $this->seenTemplates[$page] = (int) $this->templateStatus($page)?->version;

            // With nothing saved the form offers the template
            if ($settingsService->get(LegalPageService::LEGAL_PAGES[$page]['prefix'].'content') === null) {
                $this->offeredTemplates[$page] = $this->seenTemplates[$page];
            }
        }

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
            $this->ownTextReplaced = true;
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
                            ->badge(fn (): ?string => $this->appliedPolicyReview()->hasNotice() ? '1' : null)
                            ->badgeColor('warning')
                            ->badgeTooltip(__('filament.pages.legal.policy.review.tab_badge'))
                            ->schema([
                                $this->modeField(),
                                Toggle::make(PrivacyPolicyKeys::PUBLISHED)
                                    ->label(__('filament.pages.legal.fields.published')),
                                $this->assembledPolicySection(),
                                // The browser shows the ones of the mode at once, without asking the server. Both texts are
                                // saved with the page whichever is in sight: changing the mode loses nothing
                                EditorImages::configure(RichEditor::make(PrivacyPolicyKeys::ADDENDUM)
                                    ->label(__('filament.pages.legal.policy.addendum'))
                                    ->helperText(__('filament.pages.legal.policy.addendum_help'))
                                    ->visibleJs($this->whileMode(PrivacyPolicyMode::Assembled))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                EditorImages::configure(RichEditor::make(PrivacyPolicyKeys::OWN_TEXT)
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->visibleJs($this->whileMode(PrivacyPolicyMode::Own))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->unknownLabels(PrivacyPolicyKeys::ADDENDUM, PrivacyPolicyMode::Assembled),
                                $this->unknownLabels(PrivacyPolicyKeys::OWN_TEXT, PrivacyPolicyMode::Own),
                                $this->labelsTable(LegalTextPage::PrivacyPolicy),
                            ]),

                        $this->withTemplateNotice(Tab::make(__('filament.pages.legal.tabs.notice')), 'aviso-legal')
                            ->schema([
                                $this->templateSection('aviso-legal'),
                                Toggle::make('legal_notice_published')
                                    ->label(__('filament.pages.legal.fields.published')),
                                EditorImages::configure(RichEditor::make('legal_notice_content')
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->unknownLabels('legal_notice_content'),
                                $this->labelsTable(LegalTextPage::LegalNotice),
                            ]),

                        $this->withTemplateNotice(Tab::make(__('filament.pages.legal.tabs.cookies')), 'politica-de-cookies')
                            ->schema([
                                $this->templateSection('politica-de-cookies'),
                                Toggle::make('legal_cookies_published')
                                    ->label(__('filament.pages.legal.fields.published')),
                                EditorImages::configure(RichEditor::make('legal_cookies_content')
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->unknownLabels('legal_cookies_content'),
                                $this->labelsTable(LegalTextPage::CookiePolicy),
                            ]),

                        $this->withTemplateNotice(Tab::make(__('filament.pages.legal.tabs.terms')), 'terminos-y-condiciones')
                            ->schema([
                                $this->templateSection('terminos-y-condiciones'),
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

    public function save(): void
    {
        $formData = $this->form->getState();
        $policy = $this->policy();
        $after = $this->policyAfter($policy, $formData);

        // The page would stop showing the assembled policy: whoever saves says so first. A page opened before somebody
        // changed the policy goes straight on, to be refused
        if ($policy->usesAssembled() && $after->mode === PrivacyPolicyMode::Own && $policy->fingerprint() === $this->loadedPolicyState) {
            // One made only of labels is found out when saving, with the data of the association that are saved with it
            if (LegalTextFingerprint::blank($after->ownText)) {
                $this->refuseNothingToShow($policy, $after, $this->showsNothing($policy));
            }

            $this->mountAction('goToOwnText');

            return;
        }

        $this->persist($formData);
    }

    /**
     * Asked when saving takes the page from the assembled policy to the own text.
     */
    public function goToOwnTextAction(): Action
    {
        return Action::make('goToOwnText')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-document-text')
            ->modalHeading(__('filament.pages.legal.policy.to_own.heading'))
            ->modalDescription(function (): string {
                $start = Str::limit(Str::squish(UnknownLegalLabels::textOf($this->data[PrivacyPolicyKeys::OWN_TEXT] ?? null, ' ')), 160);

                return implode(' ', [
                    $start === '' ? __('filament.pages.legal.policy.to_own.no_words') : __('filament.pages.legal.policy.to_own.text', ['start' => $start]),
                    // Saving with the switch on and nothing to show has already been refused
                    __('filament.pages.legal.policy.to_own.'.(($this->data[PrivacyPolicyKeys::PUBLISHED] ?? false) ? 'published' : 'unpublished')),
                    __('filament.pages.legal.policy.to_own.kept'),
                ]);
            })
            ->modalSubmitActionLabel(__('filament.pages.legal.policy.to_own.submit'))
            ->action(function (): void {
                try {
                    $this->persist($this->form->getState());
                } catch (ValidationException $exception) {
                    // Said apart: the field is behind the dialog, which closes
                    $this->refused('filament.pages.legal.history.not_saved_title', $exception->getMessage());
                }
            });
    }

    /**
     * @param  array<string, mixed>  $formData
     */
    private function persist(array $formData): void
    {
        abort_unless(self::userCan('pages.manage'), 403);

        $settingsService = app(SettingsServiceInterface::class);
        $stillOwn = false;
        $nothingToShow = null;

        // The text and its version are written together: when the history cannot be written, nothing is saved
        try {
            DB::transaction(function () use ($settingsService, $formData, &$stillOwn, &$nothingToShow): void {
                // The rows of the four texts are locked and read from the table, so two people saving at once
                // never undo each other, and a page opened with an older text never overwrites a newer one
                $before = app(LegalTextStoreInterface::class)->readForSave();
                $policy = $this->policy();

                // Undone with the rows just created to lock them, so a refused save leaves nothing behind
                if ($this->textsState($before) !== $this->loadedTexts || $policy->fingerprint() !== $this->loadedPolicyState) {
                    throw new LegalTextChangedMeanwhileException;
                }

                // What each page shows now, or nothing when a datum its text uses cannot be read: that alone never
                // stops a save, only a page this save changes and that would still not be readable does
                $beforeShown = array_map($this->shownOrNull(...), $before);

                $formData = $this->keepTextsNotEdited($before, $policy, $formData);
                $stillOwn = $policy->mode === PrivacyPolicyMode::Own && $this->chosenMode($policy, $formData) === PrivacyPolicyMode::Assembled;
                $formData[PrivacyPolicyKeys::MODE] = $this->modeToStore($policy, $formData);
                $after = $this->policyAfter($policy, $formData);
                $showedNothing = $this->showsNothing($policy);
                $this->saveSettings($settingsService, $formData);
                // With the data of the association already saved: a text made of labels may have been left with nothing
                $nothingToShow = $this->refuseNothingToShow($policy, $after, $showedNothing);

                // Before the version that takes its place, or the history would seem to say that it came back
                $this->keepReplacedText($policy, $after, $beforeShown[PrivacyPolicyKeys::SLUG]);
                $textsAfter = $this->textsAfter($before, $after, $formData);
                $this->recordVersions($before, $beforeShown, $textsAfter);
                $this->noteTemplates($before, $textsAfter);
                // Nothing is recorded when the page goes on showing the same with other words written (a label and its datum)
                $this->keepReplacedText($policy, $after);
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

        $this->loadedTexts = $this->textsState($this->readTexts());
        $this->loadedPolicyState = $this->policy()->fingerprint();
        $this->restoredVersion = '';
        $this->restoredPage = '';
        $this->restoredEditorState = '';
        $this->ownTextReplaced = false;
        $this->offeredTemplates = [];
        $this->templateStatuses = [];
        $this->appliedPolicyReview = null;
        $this->dispatch(self::REDRAW_MENU);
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

        if ($stillOwn) {
            $this->warn('filament.pages.legal.policy.still_own_title', __('filament.pages.legal.policy.still_own_body'));
        }

        if (is_string($nothingToShow)) {
            $this->warn('filament.pages.legal.policy.nothing_to_show_title', $nothingToShow);
        }

        $this->warnOfUnknownLabels();
        $this->dispatch(AssembledPolicyPreview::CHANGED)->to(AssembledPolicyPreview::class);
    }

    private function policy(): PrivacyPolicyStateDTO
    {
        return app(LegalTextStoreInterface::class)->privacyPolicy();
    }

    private function whileMode(PrivacyPolicyMode $mode): string
    {
        return sprintf("\$get('%s') === '%s'", PrivacyPolicyKeys::MODE, $mode->value);
    }

    /**
     * The mode marked in the form, or the one there is when what comes is not one of the two.
     *
     * @param  array<string, mixed>  $formData
     */
    private function chosenMode(PrivacyPolicyStateDTO $policy, array $formData): PrivacyPolicyMode
    {
        return PrivacyPolicyMode::tryFrom((string) ($formData[PrivacyPolicyKeys::MODE] ?? '')) ?? $policy->mode;
    }

    /**
     * The mode this save leaves. Saving goes to the own text and never to the assembled policy: that is for applying it,
     * which shows what the page is going to say (core#1286).
     *
     * @param  array<string, mixed>  $formData
     */
    private function modeToStore(PrivacyPolicyStateDTO $policy, array $formData): string
    {
        if ($policy->mode === PrivacyPolicyMode::Own || $this->chosenMode($policy, $formData) === PrivacyPolicyMode::Own) {
            return PrivacyPolicyMode::Own->value;
        }

        // While nobody has chosen, nothing is written, unless an own text written and left aside would be taken for the choice
        return $policy->chosen || ! LegalTextFingerprint::blank((string) ($formData[PrivacyPolicyKeys::OWN_TEXT] ?? '')) ? PrivacyPolicyMode::Assembled->value : '';
    }

    /**
     * What is kept of the policy after this save.
     *
     * @param  array<string, mixed>  $formData
     */
    private function policyAfter(PrivacyPolicyStateDTO $policy, array $formData): PrivacyPolicyStateDTO
    {
        return PrivacyPolicyStateDTO::fromStored(
            $this->modeToStore($policy, $formData),
            (string) ($formData[PrivacyPolicyKeys::OWN_TEXT] ?? ''),
            $policy->appliedText,
            (string) ($formData[PrivacyPolicyKeys::ADDENDUM] ?? ''),
            ($formData[PrivacyPolicyKeys::PUBLISHED] ?? false) ? '1' : '',
        );
    }

    /**
     * An empty policy is never published: a save that would leave the switch on with nothing to show is refused, saying
     * what is missing. When it was already so before the save, the rest of the page can still be saved, and what is
     * missing comes back to be told.
     *
     * @param  bool  $showedNothing  whether the policy had nothing to show before anything was saved
     *
     * @throws ValidationException
     */
    private function refuseNothingToShow(PrivacyPolicyStateDTO $before, PrivacyPolicyStateDTO $after, bool $showedNothing): ?string
    {
        if (! $after->published || ! $this->showsNothing($after)) {
            return null;
        }

        $missing = (string) __('filament.pages.legal.policy.nothing_to_show.'.$after->mode->value);

        if ($before->published && $before->mode === $after->mode && $showedNothing) {
            return $missing;
        }

        // Takes the person to the switch, whichever tab they are in
        $this->dispatch('form-validation-error', livewireId: $this->getId());

        throw ValidationException::withMessages(['data.'.PrivacyPolicyKeys::PUBLISHED => $missing]);
    }

    /**
     * No text, or one made only of labels with nothing to fill them in. One that cannot be read now is not known to be
     * empty.
     */
    private function showsNothing(PrivacyPolicyStateDTO $policy): bool
    {
        $text = $policy->inForce();
        $shown = $this->shownOrNull($text);

        return LegalTextFingerprint::blank($text->content) || ($shown !== null && LegalTextFingerprint::blank($shown));
    }

    /**
     * An own text that a restored version or a copy takes the place of is kept in the history, if it is not there yet.
     *
     * @param  string|null  $shown  what the page showed, to leave to `recordVersions()` what it is going to keep itself
     */
    private function keepReplacedText(PrivacyPolicyStateDTO $before, PrivacyPolicyStateDTO $after, ?string $shown = null): void
    {
        if (! $this->ownTextReplaced || $before->ownText === $after->ownText) {
            return;
        }

        $actor = Auth::id();
        $inForce = $before->mode === PrivacyPolicyMode::Own;

        app(LegalPageVersionsInterface::class)->keepReplaced(
            PrivacyPolicyKeys::SLUG,
            new LegalPageSnapshotDTO($before->ownText, $inForce && $before->inForce()->published, $inForce ? $shown : null, LegalTextKind::Own),
            $actor === null ? null : (string) $actor,
            $inForce && $shown !== null,
        );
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

        $after[PrivacyPolicyKeys::SLUG] = $policy->inForce();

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
     * @return array<string, string> by page slug
     */
    private function textsState(array $texts): array
    {
        unset($texts[PrivacyPolicyKeys::SLUG]);

        return array_map(static fn (LegalPageSnapshotDTO $text): string => $text->fingerprint(), $texts);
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
            $changed = $now->content !== $before[$slug]->content || $now->published !== $before[$slug]->published;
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
     * Whose text the policy is. The choice only changes what is in sight, in the browser and at once: the page goes on
     * showing what it showed until something is saved or applied.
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
            ->visibleJs($this->whileMode(PrivacyPolicyMode::Assembled))
            ->schema([
                // Asks for what would come out now by itself, once it is in sight
                LivewireComponent::make(AssembledPolicyPreview::class)->key('assembledPolicyPreview'),
            ])
            ->footerActions([$this->applyAction(), $this->keepAppliedAction(), $this->copyAction()])
            ->columnSpanFull();
    }

    private function applyAction(): Action
    {
        return Action::make('applyAssembledPolicy')
            ->label(__('filament.pages.legal.policy.apply'))
            ->icon('heroicon-o-check')
            ->visible(fn (): bool => $this->canApply())
            ->modalHeading(__('filament.pages.legal.policy.apply_heading'))
            ->modalDescription(function (): string {
                $policy = $this->policy();

                return implode(' ', array_filter([
                    __('filament.pages.legal.policy.apply_description'),
                    // Already in sight of everybody, nothing changes about that
                    $policy->inForce()->published ? null : __('filament.pages.legal.policy.'.($policy->published ? 'apply_publishes' : 'apply_unpublished')),
                ]));
            })
            ->modalSubmitActionLabel(__('filament.pages.legal.policy.apply'))
            ->schema(fn (): array => $this->gapsToAccept(app(AssembledPolicyPanel::class)->gaps($this->assembled()), 'confirmation', 'apply_checkbox'))
            ->action(function (array $data): void {
                $this->applyAssembledPolicy((bool) ($data['confirmation'] ?? false));
            });
    }

    /**
     * Goes on with the applied policy though it no longer fits the site (core#1287): the notice goes until something
     * else changes.
     */
    private function keepAppliedAction(): Action
    {
        return Action::make('keepAppliedPolicy')
            ->label(__('filament.pages.legal.policy.review.keep'))
            ->icon('heroicon-o-bell-slash')
            ->color('gray')
            ->visible(fn (): bool => $this->appliedPolicyReview()->hasNotice())
            ->modalHeading(__('filament.pages.legal.policy.review.keep_heading'))
            // A module with no text, or that cannot be read, may leave the policy as it is: then there is nothing to apply
            ->modalDescription(fn (): string => __('filament.pages.legal.policy.review.'.(app(AssembledPolicyPanel::class)->review()['nothingToApply'] ? 'keep_description_gaps' : 'keep_description')))
            ->modalContent(fn (): View => view('filament.pages.settings.assembled-policy-review-list', app(AssembledPolicyPanel::class)->review()))
            ->modalSubmitActionLabel(__('filament.pages.legal.policy.review.keep'))
            ->mountUsing(function (): void {
                $this->seenReview = $this->appliedPolicyReview()->fingerprint();
            })
            ->action(fn () => $this->keepAppliedPolicy());
    }

    private function keepAppliedPolicy(): void
    {
        abort_unless(self::userCan('pages.manage'), 403);

        $actor = Auth::id();

        try {
            $kept = app(AppliedPolicyReviewInterface::class)->keep($this->seenReview, $actor === null ? null : (string) $actor);
        } catch (LegalHistoryNotWritableException $exception) {
            $this->refusedByHistory($exception);

            return;
        } finally {
            $this->appliedPolicyReview = null;
        }

        $this->dispatch(self::REDRAW_MENU);
        $this->dispatch(AssembledPolicyPreview::CHANGED)->to(AssembledPolicyPreview::class);

        if (! $kept) {
            $this->refused('filament.pages.legal.policy.review.not_kept_title', __('filament.pages.legal.policy.review.not_kept_body'));

            return;
        }

        Notification::make()
            ->title(__('filament.pages.legal.policy.review.kept_title'))
            ->body(__('filament.pages.legal.policy.review.kept_body'))
            ->success()
            ->send();
    }

    private function appliedPolicyReview(): PolicyReviewDTO
    {
        return $this->appliedPolicyReview ??= app(AppliedPolicyReviewInterface::class)->status();
    }

    private function copyAction(): Action
    {
        return Action::make('copyToOwnText')
            ->label(__('filament.pages.legal.policy.copy'))
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->visible(fn (): bool => $this->canCopy())
            ->modalHeading(__('filament.pages.legal.policy.copy_heading'))
            ->modalDescription(fn (): string => implode(' ', array_filter([
                __($this->policy()->hasApplied() ? 'filament.pages.legal.policy.copy_description' : 'filament.pages.legal.policy.copy_description_not_applied'),
                $this->hasOwnText() ? __('filament.pages.legal.policy.copy_replaces') : null,
            ])))
            ->modalSubmitActionLabel(__('filament.pages.legal.policy.copy'))
            ->schema(fn (): array => [
                ...$this->gapsToAccept($this->gapsOfTheCopy(), 'gaps', 'copy_gaps_checkbox'),
                ...($this->hasOwnText() ? [$this->mandatoryBox('confirmation', 'copy_checkbox')] : []),
            ])
            ->action(function (array $data): void {
                $this->copyToOwnText((bool) ($data['gaps'] ?? false), (bool) ($data['confirmation'] ?? false));
            });
    }

    /**
     * What is missing, named, and the box to go on all the same. Nothing when nothing is.
     *
     * @param  list<array{module: ?string, text: string}>  $gaps
     * @return list<ViewComponent|Checkbox>
     */
    private function gapsToAccept(array $gaps, string $box, string $text): array
    {
        return $gaps === [] ? [] : [
            ViewComponent::make('filament.pages.settings.assembled-policy-gaps')->viewData(['gaps' => $gaps]),
            $this->mandatoryBox($box, $text),
        ];
    }

    private function mandatoryBox(string $name, string $text, string $group = 'policy'): Checkbox
    {
        return Checkbox::make($name)
            ->label(__('filament.pages.legal.'.$group.'.'.$text))
            ->accepted()
            ->validationMessages(['accepted' => __('filament.pages.legal.'.$group.'.'.$text.'_required')]);
    }

    public static function templateSectionKey(string $page): string
    {
        return 'legalTemplate'.Str::studly($page);
    }

    public static function templateActionName(string $action, string $page): string
    {
        return $action.'Template'.Str::studly($page);
    }

    private function templateStatus(string $page): ?LegalTemplateStatusDTO
    {
        return $this->templateStatuses[$page] ??= app(LegalTemplatesInterface::class)->status($page);
    }

    /**
     * Which tabs the number of the menu is about: the numbers of the tabs add up to it.
     */
    private function withTemplateNotice(Tab $tab, string $page): Tab
    {
        return $tab
            ->badge(fn (): ?string => $this->templateStatus($page)?->hasNotice() ? '1' : null)
            ->badgeColor('warning')
            ->badgeTooltip(__('filament.pages.legal.template.tab_badge'));
    }

    /**
     * The template of the site next to the stored text (core#1307): what the text is, and comparing, applying and keeping.
     * A site that never saved a text has the template in the editor already.
     */
    private function templateSection(string $page): Section
    {
        return Section::make(__('filament.pages.legal.template.title'))
            ->key(self::templateSectionKey($page))
            ->visible(fn (): bool => ! in_array($this->templateStatus($page)?->state, [null, LegalTemplateState::NoText], true))
            ->schema([
                ViewComponent::make('filament.pages.settings.legal-template-status')
                    ->viewData(fn (): array => ['status' => $this->templateStatus($page)]),
            ])
            ->footerActions([
                ReadOnlyActions::allow(Action::make(self::templateActionName('compare', $page))
                    ->label(__('filament.pages.legal.template.compare'))
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('gray')
                    ->visible(fn (): bool => $this->differsFromTemplate($page) && ! $this->isBlank($page))
                    ->slideOver()
                    ->modalHeading(__('filament.pages.legal.template.compare_heading'))
                    ->modalContent(fn (): View => $this->templateComparison($page))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('common.close'))),
                Action::make(self::templateActionName('apply', $page))
                    ->label(__('filament.pages.legal.template.apply'))
                    ->icon('heroicon-o-check')
                    ->visible(fn (): bool => $this->differsFromTemplate($page))
                    ->modalHeading(__('filament.pages.legal.template.apply_heading'))
                    ->modalDescription(fn (): string => implode(' ', array_filter([
                        __('filament.pages.legal.template.'.($this->isBlank($page) ? 'apply_description_blank' : 'apply_description')),
                        __('filament.pages.legal.template.'.(($this->readTexts()[$page] ?? null)?->published ? 'apply_published' : 'apply_unpublished')),
                        ($this->loadedEditorStates[$page] ?? null) === $this->editorStates()[$page] ? null : __('filament.pages.legal.template.apply_unsaved'),
                    ])))
                    ->modalSubmitActionLabel(__('filament.pages.legal.template.apply'))
                    ->schema(fn (): array => [$this->mandatoryBox('confirmation', $this->isBlank($page) ? 'apply_checkbox_blank' : 'apply_checkbox', 'template')])
                    ->action(function (array $data) use ($page): void {
                        $this->applyTemplate($page, (bool) ($data['confirmation'] ?? false));
                    }),
                Action::make(self::templateActionName('keep', $page))
                    ->label(__('filament.pages.legal.template.keep'))
                    ->icon('heroicon-o-bell-slash')
                    ->color('gray')
                    ->visible(fn (): bool => $this->templateStatus($page)?->hasNotice() === true)
                    ->action(fn () => $this->keepOwnText($page)),
            ])
            ->columnSpanFull();
    }

    private function differsFromTemplate(string $page): bool
    {
        return ! in_array($this->templateStatus($page)?->state, [null, LegalTemplateState::NoText, LegalTemplateState::Current], true);
    }

    private function isBlank(string $page): bool
    {
        return $this->templateStatus($page)?->state === LegalTemplateState::Blank;
    }

    /**
     * What the page shows with the stored text and what it would show with the template.
     */
    private function templateComparison(string $page): View
    {
        $renderer = app(LegalTextRendererInterface::class);
        $template = $renderer->render((string) app(LegalTemplatesInterface::class)->content($page));

        return view('filament.pages.settings.legal-template-comparison', [
            'comparison' => app(LegalTextComparer::class)->compare($renderer->render(($this->readTexts()[$page] ?? null)->content ?? ''), $template),
            'template' => app(RichTextSanitizerInterface::class)->sanitize($template, EditorImageOrigin::Legal),
        ]);
    }

    private function applyTemplate(string $page, bool $accepted): void
    {
        $wasBlank = $this->isBlank($page);
        $text = null;
        $this->changeTemplate($page, static function (LegalTemplatesInterface $templates, int $version, string $seen, ?string $actor) use ($page, $accepted, &$text): ?LegalTemplateRefusal {
            $result = $templates->apply($page, $version, $seen, $accepted, $actor);
            $text = $result->text;

            return $result->refusal;
        });

        if (! $text instanceof LegalPageSnapshotDTO) {
            return;
        }

        // What was written, never read again: somebody may have saved the page since. Only this one was written, so a change
        // to another one meanwhile is still found out on saving
        $this->loadedTexts[$page] = $text->fingerprint();
        $this->form->fill(array_merge($this->data ?? [], [LegalPageService::LEGAL_PAGES[$page]['prefix'].'content' => $text->content]));
        $this->loadedEditorStates[$page] = $this->editorStates()[$page];

        if ($this->restoredPage === $page) {
            $this->restoredVersion = '';
            $this->restoredPage = '';
            $this->restoredEditorState = '';
        }

        Notification::make()
            ->title(__('filament.pages.legal.template.applied_title'))
            ->body(__('filament.pages.legal.'.($wasBlank ? 'policy' : 'template').'.'.($text->published ? 'applied_published' : 'applied_unpublished')))
            ->success()
            ->send();
    }

    private function keepOwnText(string $page): void
    {
        if ($this->changeTemplate($page, static fn (LegalTemplatesInterface $templates, int $version, string $text, ?string $actor): ?LegalTemplateRefusal => $templates->keepOwnText($page, $version, $text, $actor))) {
            Notification::make()
                ->title(__('filament.pages.legal.template.kept_title'))
                ->body(__('filament.pages.legal.template.kept_body'))
                ->success()
                ->send();
        }
    }

    /**
     * @param  Closure(LegalTemplatesInterface, int, string, ?string): ?LegalTemplateRefusal  $change
     * @return bool whether it was done. When not, the person has been told why
     */
    private function changeTemplate(string $page, Closure $change): bool
    {
        abort_unless(self::userCan('pages.manage'), 403);

        $actor = Auth::id();

        try {
            $refusal = $change(app(LegalTemplatesInterface::class), $this->seenTemplates[$page] ?? 0, $this->loadedTexts[$page] ?? '', $actor === null ? null : (string) $actor);
        } catch (LegalTextChangedMeanwhileException) {
            $this->refused('filament.pages.legal.history.stale_title', __('filament.pages.legal.history.stale_body'));

            return false;
        } catch (LegalTextNotReadableException) {
            $this->refused('filament.pages.legal.template.refused_title', __('filament.pages.legal.template.refusals.unreadable'));

            return false;
        } catch (LegalHistoryNotWritableException $exception) {
            $this->refusedByHistory($exception);

            return false;
        } finally {
            $this->templateStatuses = [];
        }

        $this->dispatch(self::REDRAW_MENU);

        if ($refusal instanceof LegalTemplateRefusal) {
            $this->refused('filament.pages.legal.template.refused_title', __('filament.pages.legal.template.refusals.'.$refusal->value));

            return false;
        }

        return true;
    }

    /**
     * Notes which template each text this save changed comes from.
     *
     * @param  array<string, LegalPageSnapshotDTO>  $before
     * @param  array<string, LegalPageSnapshotDTO>  $after
     */
    private function noteTemplates(array $before, array $after): void
    {
        $templates = app(LegalTemplatesInterface::class);

        foreach ($templates->pages() as $page) {
            if ($before[$page]->content !== $after[$page]->content) {
                $templates->noteSaved(
                    $page,
                    $before[$page]->content,
                    $after[$page]->content,
                    $this->offeredTemplates[$page] ?? null,
                    $this->restoredVersion !== '' && $this->restoredPage === $page,
                );
            }
        }
    }

    /**
     * The panel of the assembled policy has put it together, or could not. It says which one by its fingerprint: the
     * policy itself comes from the server, so the browser never says what it is.
     */
    #[On(self::ASSEMBLED)]
    #[ReadsOnly]
    public function takeAssembly(?string $fingerprint = null): void
    {
        abort_unless(self::userCan('pages.manage'), 403);

        $this->keepAssembly($fingerprint === null ? null : app(SharedPolicyAssemblyInterface::class)->find($fingerprint));
    }

    private function keepAssembly(?PolicyAssemblyDTO $assembly): void
    {
        $this->assembly = $assembly instanceof PolicyAssemblyDTO ? PolicyAssemblyOutput::toArray($assembly) : null;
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
            $result = app(AssembledPolicyInterface::class)->apply($seen->fingerprint(), $this->loadedPolicyState, $gapsAccepted, $actor === null ? null : (string) $actor);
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

        // What came out this time is what is shown from now on, so the person decides on it. While somebody else is at it,
        // what there is stays
        if ($result->reason !== PolicyNotAppliedReason::Busy) {
            $this->keepAssembly($result->assembly);
            $this->dispatch(AssembledPolicyPreview::CHANGED, fingerprint: $result->assembly?->fingerprint(), failed: ! $result->assembly instanceof PolicyAssemblyDTO)->to(AssembledPolicyPreview::class);
        }

        if ($result->reason instanceof PolicyNotAppliedReason) {
            $this->refused('filament.pages.legal.policy.not_applied_title', __('filament.pages.legal.policy.not_applied.'.$result->reason->value));

            return;
        }

        $this->appliedPolicyReview = null;
        $this->dispatch(self::REDRAW_MENU);
        $policy = $this->policy();
        // Only the policy was written: a change somebody made to another page meanwhile is still found out on saving
        $this->loadedPolicyState = $policy->fingerprint();
        // What there is now, not what the form said when it opened: the next save would undo it
        $this->data[PrivacyPolicyKeys::MODE] = $policy->mode->value;
        $this->data[PrivacyPolicyKeys::PUBLISHED] = $policy->published;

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
     * A copy comes from the applied policy, which is only applied with the modules read, or from one that could read them:
     * without that nobody knows what is missing from the text.
     */
    private function canCopy(): bool
    {
        return $this->policy()->hasApplied() || $this->assembled()?->modulesRead === true;
    }

    /**
     * @return list<array{module: ?string, text: string}>
     */
    private function gapsOfTheCopy(): array
    {
        $panel = app(AssembledPolicyPanel::class);

        return $this->policy()->hasApplied() ? $panel->appliedGaps() : $panel->gaps($this->assembled());
    }

    /**
     * Puts the assembled policy, as applied, in the editor of the own text and goes to that mode. Like restoring a
     * version, nothing is saved or published until the person saves.
     */
    private function copyToOwnText(bool $gapsAccepted, bool $replaceAccepted): void
    {
        abort_unless(self::userCan('pages.manage') && $this->canCopy(), 403);
        abort_unless($gapsAccepted || $this->gapsOfTheCopy() === [], 403);
        abort_unless($replaceAccepted || ! $this->hasOwnText(), 403);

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
        $this->ownTextReplaced = true;

        Notification::make()
            ->title(__('filament.pages.legal.policy.copied_title'))
            ->body(__('filament.pages.legal.policy.copied_body'))
            ->warning()
            ->send();
    }

    /**
     * The labels of an editor nobody would fill in, said under it: the page would show them as they are written.
     */
    private function unknownLabels(string $field, ?PrivacyPolicyMode $mode = null): ViewComponent
    {
        return ViewComponent::make('filament.components.legal-unknown-labels')
            ->viewData(fn (): array => ['labels' => app(UnknownLegalLabels::class)->in($this->data[$field] ?? null)])
            ->visible(fn (): bool => app(UnknownLegalLabels::class)->in($this->data[$field] ?? null) !== [])
            ->visibleJs($mode instanceof PrivacyPolicyMode ? $this->whileMode($mode) : null)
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

    private function warn(string $title, string $body): void
    {
        Notification::make()->title(__($title))->body($body)->warning()->persistent()->send();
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
