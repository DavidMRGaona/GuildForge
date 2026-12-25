<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Legal\DTOs\LegalMailNoticeDTO;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalMailNoticeRegistryInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\PrivacyPolicyTemplateInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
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
use Livewire\Attributes\Locked;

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
        $this->form->fill($data);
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
                $before = $this->storedTexts($settingsService);
                $this->saveSettings($settingsService, $formData);
                $this->recordVersions($before, $formData);
                $this->recordTemplateVersion((string) ($formData['legal_privacy_content'] ?? ''));
            });
        } catch (LegalHistoryNotWritableException) {
            Notification::make()
                ->title(__('filament.pages.legal.history.not_saved_title'))
                ->body(__('filament.pages.legal.history.not_saved_body'))
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $this->loadedPrivacyState = $template->storedState();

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
     * The text and the switch of every legal page as they are stored now.
     *
     * @return array<string, LegalPageSnapshotDTO> by page slug
     */
    private function storedTexts(SettingsServiceInterface $settingsService): array
    {
        $texts = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $texts[$slug] = new LegalPageSnapshotDTO(
                (string) $settingsService->get($page['prefix'].'content', ''),
                in_array((string) $settingsService->get($page['prefix'].'published', ''), ['1', 'true'], true),
            );
        }

        return $texts;
    }

    /**
     * Keeps a version of each page whose text changed with this save (core#1286).
     *
     * @param  array<string, LegalPageSnapshotDTO>  $before
     * @param  array<string, mixed>  $formData
     */
    private function recordVersions(array $before, array $formData): void
    {
        $versions = app(LegalPageVersionsInterface::class);
        $actor = Auth::id();

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            // A page the form did not carry is not changed by it
            if (! array_key_exists($page['prefix'].'content', $formData)) {
                continue;
            }

            $versions->recordChange(
                $slug,
                $before[$slug],
                new LegalPageSnapshotDTO((string) $formData[$page['prefix'].'content'], (bool) ($formData[$page['prefix'].'published'] ?? false)),
                $actor === null ? null : (string) $actor,
            );
        }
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
     * The version always comes from the code. Nothing else ever writes it.
     */
    private function recordTemplateVersion(string $savedContent): void
    {
        $template = app(PrivacyPolicyTemplateInterface::class);

        if ($this->templateApplied || ($savedContent !== '' && $template->sameWordsAsTemplate($savedContent))) {
            $template->markCurrentVersionApplied();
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
        return array_filter([$this->knowledgeGuideAction('core.panel.legal-pages')]);
    }
}
