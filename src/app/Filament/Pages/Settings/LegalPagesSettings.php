<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Legal\DTOs\LegalMailNoticeDTO;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalMailNoticeRegistryInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PrivacyPolicyTemplateInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Domain\Legal\Text\LegalEditorState;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Concerns\ManagesPageSettings;
use App\Filament\Forms\RichEditor\EditorImages;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Filament\Support\LegalLabels\LegalLabelsCatalog;
use App\Filament\Support\LegalLabels\LegalTextPage;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Legal\Templates\CookiePolicyTemplate;
use App\Infrastructure\Legal\Templates\LegalNoticeTemplate;
use App\Infrastructure\Legal\Templates\TermsTemplate;
use App\Infrastructure\Services\LegalPageService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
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
     * The template was put in the form and not saved yet: saving records that the text is based on
     * the current version. Only the server sets it (never a form field).
     */
    #[Locked]
    public bool $templateApplied = false;

    /**
     * The saved privacy text and its template version as they were when the page opened (a
     * fingerprint). Saving is refused when they are not the same any more: another page saved
     * meanwhile, and writing this one's older text would undo it (and keep the newer version mark).
     */
    #[Locked]
    public string $loadedPrivacyState = '';

    /**
     * The four texts and their switches as they were when the page opened (a fingerprint): saving is refused when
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

    /** Where the history leaves the versions to bring to the editor, each under a code of its own: the session */
    public const string RESTORE_SESSION_KEY = 'legal_pages.restore';

    /** The address parameter that carries the code (never the version): spent when the editor opens */
    public const string RESTORE_QUERY = 'restaurar';

    /** How long a version left for the editor waits for it */
    private const int RESTORE_SECONDS = 300;

    /** How many versions can wait at once in one session (the oldest go first) */
    private const int RESTORE_PENDING_MAX = 5;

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

    /** The section holding the template notice's actions (core#1061) */
    public const string TEMPLATE_NOTICE_KEY = 'privacyTemplateNotice';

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

        $this->loadedPrivacyState = app(PrivacyPolicyTemplateInterface::class)->storedState();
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
     * The version stays in the session under a random code that works once and for a few minutes: two tabs restoring at
     * the same time each get their own, and reloading or saving never brings the old text back over a newer one,
     * because the code is spent by then. Only a few can wait at once.
     */
    public static function stageRestoration(string $versionId): string
    {
        $now = now()->getTimestamp();
        $pending = array_filter(
            (array) session()->get(self::RESTORE_SESSION_KEY, []),
            static fn (mixed $entry): bool => is_array($entry) && is_string($entry['id'] ?? null) && is_int($entry['at'] ?? null) && $now - $entry['at'] <= self::RESTORE_SECONDS,
        );
        $code = Str::random(40);
        $pending[$code] = ['id' => $versionId, 'at' => $now];
        session()->put(self::RESTORE_SESSION_KEY, array_slice($pending, -self::RESTORE_PENDING_MAX, null, true));

        return $code;
    }

    /**
     * The version a code stands for, once: taking it removes it. A code that is spent, old or never given leaves the
     * current text, without a word: a reload carries a spent one all the time.
     */
    private function takeStagedRestoration(string $code): ?string
    {
        $pending = session()->get(self::RESTORE_SESSION_KEY);

        if ($code === '' || ! is_array($pending) || ! isset($pending[$code]) || ! is_array($pending[$code])) {
            return null;
        }

        $entry = $pending[$code];
        unset($pending[$code]);
        session()->put(self::RESTORE_SESSION_KEY, $pending);

        if (! is_string($entry['id'] ?? null) || ! is_int($entry['at'] ?? null)) {
            return null;
        }

        $age = now()->getTimestamp() - $entry['at'];

        return $age >= -5 && $age <= self::RESTORE_SECONDS && Str::isUuid($entry['id']) ? $entry['id'] : null;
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
        $this->restoredVersion = $version->id;
        $this->restoredPage = $version->page;

        Notification::make()
            ->title(__('filament.pages.legal.history.restored.title'))
            ->body(__('filament.pages.legal.history.restored.body', [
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
                                $this->templateNotice(),
                                Toggle::make('legal_privacy_published')
                                    ->label(__('filament.pages.legal.fields.published')),
                                EditorImages::configure(RichEditor::make('legal_privacy_content')
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->labelsTable(LegalTextPage::PrivacyPolicy),
                            ]),

                        Tab::make(__('filament.pages.legal.tabs.notice'))
                            ->schema([
                                Toggle::make('legal_notice_published')
                                    ->label(__('filament.pages.legal.fields.published')),
                                EditorImages::configure(RichEditor::make('legal_notice_content')
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->labelsTable(LegalTextPage::LegalNotice),
                            ]),

                        Tab::make(__('filament.pages.legal.tabs.cookies'))
                            ->schema([
                                Toggle::make('legal_cookies_published')
                                    ->label(__('filament.pages.legal.fields.published')),
                                EditorImages::configure(RichEditor::make('legal_cookies_content')
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
                                $this->labelsTable(LegalTextPage::CookiePolicy),
                            ]),

                        Tab::make(__('filament.pages.legal.tabs.terms'))
                            ->schema([
                                Toggle::make('legal_terms_published')
                                    ->label(__('filament.pages.legal.fields.published')),
                                EditorImages::configure(RichEditor::make('legal_terms_content')
                                    ->label(__('filament.pages.legal.fields.content'))
                                    ->columnSpanFull(), EditorImageOrigin::Legal),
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
        $template = app(PrivacyPolicyTemplateInterface::class);

        if ($template->storedState() !== $this->loadedPrivacyState) {
            Notification::make()
                ->title(__('filament.pages.legal.template_notice.stale_title'))
                ->body(__('filament.pages.legal.template_notice.stale_body'))
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $formData = $this->form->getState();

        // The text and its version are written together: when the history cannot be written, nothing is saved
        try {
            DB::transaction(function () use ($settingsService, $formData): void {
                // The rows of the four texts are locked and read from the table, so two people saving at once
                // never undo each other, and a page opened with an older text never overwrites a newer one
                $stored = app(LegalTextStoreInterface::class)->readForSave();

                // Undone with the rows just created to lock them, so a refused save leaves nothing behind
                if ($this->textsState($stored) !== $this->loadedTextsState) {
                    throw new LegalTextChangedMeanwhileException;
                }

                $before = $stored;

                // What each page shows now, or nothing when a datum its text uses cannot be read: that alone never
                // stops a save, only a page this save changes and that would still not be readable does
                $beforeShown = array_map(fn (LegalPageSnapshotDTO $snapshot): ?string => $this->shownOrNull($snapshot->content), $before);

                $formData = $this->keepTextsNotEdited($before, $formData);
                $this->saveSettings($settingsService, $formData);
                $this->recordVersions($before, $beforeShown, $formData);
                $this->recordTemplateVersion((string) ($formData['legal_privacy_content'] ?? ''));
            });
        } catch (LegalTextChangedMeanwhileException) {
            Notification::make()
                ->title(__('filament.pages.legal.history.stale_title'))
                ->body(__('filament.pages.legal.history.stale_body'))
                ->danger()
                ->persistent()
                ->send();

            return;
        } catch (LegalTextNotReadableException $exception) {
            // Nothing was saved and the form keeps what was written
            Notification::make()
                ->title(__('filament.pages.legal.history.unreadable_title'))
                ->body(__('filament.pages.legal.history.unreadable_body', ['pages' => $this->pageTitles($exception->pages)]))
                ->danger()
                ->persistent()
                ->send();

            return;
        } catch (LegalHistoryNotWritableException $exception) {
            Notification::make()
                ->title(__($exception->isImpersonation() ? 'filament.pages.legal.history.impersonating_title' : 'filament.pages.legal.history.not_saved_title'))
                ->body(__($exception->isImpersonation() ? 'filament.pages.legal.history.impersonating_body' : 'filament.pages.legal.history.not_saved_body'))
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $this->loadedTextsState = $this->textsState($this->readTexts());
        $this->loadedPrivacyState = $template->storedState();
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
     * What the four texts are, to know whether another save changed them since this page opened.
     *
     * @param  array<string, LegalPageSnapshotDTO>  $texts
     */
    private function textsState(array $texts): string
    {
        return hash('sha256', (string) json_encode(array_map(static fn (LegalPageSnapshotDTO $text): array => [$text->content, $text->published], $texts)));
    }

    /**
     * What each editor held when the page opened, as the editor itself keeps it (a fingerprint): the stored text the
     * way the editor read it, before anyone touched it.
     *
     * @return array<string, string> by page slug
     */
    private function editorStates(): array
    {
        $states = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $states[$slug] = LegalEditorState::fingerprint($this->data[$page['prefix'].'content'] ?? null);
        }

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
    private function keepTextsNotEdited(array $before, array $formData): array
    {
        $now = $this->editorStates();

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $key = $page['prefix'].'content';

            // With nothing stored the form offers the template: leaving it as it is accepts it, and it is saved
            if (array_key_exists($key, $formData) && trim($before[$slug]->content) !== '' && ($this->loadedEditorStates[$slug] ?? null) === $now[$slug]) {
                $formData[$key] = $before[$slug]->content;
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
     * @param  array<string, mixed>  $formData
     *
     * @throws LegalTextNotReadableException
     */
    private function recordVersions(array $before, array $beforeShown, array $formData): void
    {
        $versions = app(LegalPageVersionsInterface::class);
        $actor = Auth::id();
        $blocked = [];
        $plan = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            // The text the page holds after this save: the form's, or what it already held
            $content = array_key_exists($page['prefix'].'content', $formData) ? (string) $formData[$page['prefix'].'content'] : $before[$slug]->content;
            $published = array_key_exists($page['prefix'].'published', $formData) ? (bool) $formData[$page['prefix'].'published'] : $before[$slug]->published;
            $changed = $content !== $before[$slug]->content || $published !== $before[$slug]->published;
            $shown = $this->shownOrNull($content);

            if ($shown === null) {
                // Unpublishing is always allowed, and a page nobody changed is the review's to keep when it can be read
                if ($changed && (! $before[$slug]->published || $published)) {
                    $blocked[] = $slug;
                }

                continue;
            }

            // Not changed and not readable before: nothing is known about what it showed, the review keeps it
            if (! $changed && $beforeShown[$slug] === null) {
                continue;
            }

            $plan[$slug] = [
                $beforeShown[$slug] === null ? null : new LegalPageSnapshotDTO($before[$slug]->content, $before[$slug]->published, $beforeShown[$slug]),
                new LegalPageSnapshotDTO($content, $published, $shown),
            ];
        }

        if ($blocked !== []) {
            throw new LegalTextNotReadableException($blocked);
        }

        foreach ($plan as $slug => [$was, $now]) {
            $reason = $this->restoredFrom($slug) ? LegalVersionReason::Restored : LegalVersionReason::Saved;

            $versions->recordChange($slug, $was, $now, $actor === null ? null : (string) $actor, $reason);
        }
    }

    /**
     * What the text shows, or null when a datum it uses cannot be read now. The sentence that stands in for the
     * datum is never returned.
     */
    private function shownOrNull(string $content): ?string
    {
        // Drawn inside a savepoint that is always rolled back: a label that fails with an SQL error leaves PostgreSQL's
        // transaction aborted, and only going back to the savepoint lets the save go on. Drawing writes nothing
        DB::beginTransaction();

        try {
            return app(LegalTextRendererInterface::class)->renderReadable($content);
        } catch (LegalHistoryNotWritableException $exception) {
            if ($exception->reason !== 'unreadable') {
                throw $exception;
            }

            return null;
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  list<string>  $slugs
     */
    private function pageTitles(array $slugs): string
    {
        return implode(', ', array_map(static fn (string $slug): string => '"'.__(LegalPageService::LEGAL_PAGES[$slug]['title_key']).'"', $slugs));
    }

    /**
     * Whether the text of the page started as a version brought back from the history, edited since or not.
     */
    private function cameFromARestoration(string $slug): bool
    {
        return $this->restoredVersion !== '' && $this->restoredPage === $slug;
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
     * Whether the page offers the newer privacy policy template (core#1061). Worked out on each draw: it
     * reads the saved text and the two stored versions, never the form.
     */
    public function newerTemplateAvailable(): bool
    {
        return app(PrivacyPolicyTemplateInterface::class)->newerTemplateAvailable();
    }

    /**
     * The saved text is based on the current template when it was put in the form (and then saved), or
     * when what is saved says the same as the template (a site that saves the text the form offered).
     * The version always comes from the code. A policy that started as a restored version forgets it, edited or not. Nothing else ever writes it.
     */
    private function recordTemplateVersion(string $savedContent): void
    {
        $template = app(PrivacyPolicyTemplateInterface::class);

        if ($this->templateApplied || ($savedContent !== '' && $template->sameWordsAsTemplate($savedContent))) {
            $template->markCurrentVersionApplied();
        } elseif ($this->cameFromARestoration('politica-de-privacidad')) {
            // A text that started as an old one brought back from the history, edited or not, is based on no version of the template: the newer one is offered
            $template->forgetAppliedVersion();
        }

        $this->templateApplied = false;
    }

    private function templateNotice(): Section
    {
        return Section::make(fn (): string => $this->templateApplied
            ? __('filament.pages.legal.template_notice.applied_title')
            : __('filament.pages.legal.template_notice.title'))
            ->key(self::TEMPLATE_NOTICE_KEY)
            ->icon('heroicon-o-information-circle')
            ->description(fn (): string => $this->templateApplied
                ? __('filament.pages.legal.template_notice.applied_unsaved')
                : __('filament.pages.legal.template_notice.description'))
            ->visible(fn (): bool => $this->templateApplied || $this->newerTemplateAvailable())
            ->footerActions([
                ReadOnlyActions::allow(Action::make('viewTemplateDifferences')
                    ->label(__('filament.pages.legal.template_notice.differences'))
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(__('filament.pages.legal.template_notice.differences_title'))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('common.close'))
                    ->modalWidth('5xl')
                    ->slideOver()
                    ->modalContent(fn (): View => view('filament.pages.settings.privacy-template-differences', [
                        'diff' => app(PrivacyPolicyTemplateInterface::class)->diffWithSavedText(),
                    ]))),
                Action::make('keepMyPrivacyText')
                    ->label(__('filament.pages.legal.template_notice.keep'))
                    ->icon('heroicon-o-check')
                    ->color('gray')
                    ->visible(fn (): bool => ! $this->templateApplied)
                    ->action(fn () => $this->keepMyPrivacyText()),
                Action::make('applyPrivacyTemplate')
                    ->label(__('filament.pages.legal.template_notice.apply'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (): bool => ! $this->templateApplied)
                    ->modalHeading(__('filament.pages.legal.template_notice.apply_heading'))
                    ->modalDescription(__('filament.pages.legal.template_notice.apply_description'))
                    ->modalSubmitActionLabel(__('filament.pages.legal.template_notice.apply_confirm'))
                    ->schema([
                        Checkbox::make('confirmation')
                            ->label(__('filament.pages.legal.template_notice.apply_checkbox'))
                            ->accepted()
                            ->validationMessages(['accepted' => __('filament.pages.legal.template_notice.apply_checkbox_required')]),
                    ])
                    ->action(function (array $data): void {
                        $this->applyPrivacyTemplate((bool) ($data['confirmation'] ?? false));
                    }),
            ]);
    }

    /**
     * «Mantener mi texto»: the notice of this version is not offered again. The text is not touched.
     */
    private function keepMyPrivacyText(): void
    {
        if (! self::userCan('pages.manage')) {
            abort(403);
        }

        app(PrivacyPolicyTemplateInterface::class)->dismissCurrentVersion();

        Notification::make()
            ->title(__('filament.pages.legal.template_notice.kept'))
            ->success()
            ->send();
    }

    /**
     * Puts the template in the form. Nothing is stored until «Guardar»: the saved text stays as it was
     * until then, and the person is told so.
     */
    private function applyPrivacyTemplate(bool $confirmed): void
    {
        if (! self::userCan('pages.manage') || ! $confirmed) {
            abort(403);
        }

        $this->form->fill(array_merge($this->data ?? [], ['legal_privacy_content' => app(PrivacyPolicyTemplateInterface::class)->content()]));
        $this->templateApplied = true;

        Notification::make()
            ->title(__('filament.pages.legal.template_notice.applied_title'))
            ->body(__('filament.pages.legal.template_notice.applied_body'))
            ->warning()
            ->persistent()
            ->send();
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
            'legal_privacy_published',
            'legal_privacy_content',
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
            'legal_privacy_content' => app(PrivacyPolicyTemplateInterface::class)->content(),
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
