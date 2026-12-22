<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Application\Mail\Content\MailContentFingerprint;
use App\Application\Mail\Content\MailContentRules;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\Media\Services\MediaIndexerInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Forms\RichEditor\EditorImages;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Filament\Media\Sources\MailContentMediaSource;
use App\Infrastructure\Media\Services\MediaSourceSyncState;
use App\Mail\MailContentTestMail;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Throwable;

/**
 * «Contenido de los correos» (core#1005): the association changes the slots each editable mail
 * offers (subject, block, sign-off, buttons). Without a mail chosen it lists them by module with
 * their status; with one (`?correo=<key>`) it edits it, with a preview of every variant, a test mail
 * to the person editing and a way back to the original text. Lines with data are never editable.
 *
 * @property Schema $form
 */
final class MailContentSettings extends Page implements HasForms
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;

    public const string PERMISSION = 'mail.manage_content';

    public const string GUIDE = 'core.panel.mail-content';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-envelope-open';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 25;

    protected static ?string $slug = 'contenido-de-los-correos';

    protected string $view = 'filament.pages.settings.mail-content-settings';

    /** The key of the mail being edited; null lists them all */
    #[Url(as: 'correo')]
    public ?string $mail = null;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * Rendered when the preview opens, never while the modal is drawn (Livewire's markers break the
     * mail's Markdown), one per variant.
     *
     * @var list<array{label: string|null, html: string}>
     */
    #[Locked]
    public array $previews = [];

    private ?EditableMailInterface $editable = null;

    public static function getNavigationLabel(): string
    {
        return __('filament.mail_content.navigation');
    }

    public function getTitle(): string
    {
        $mail = $this->editable();

        return $mail instanceof EditableMailInterface ? $mail->label() : __('filament.mail_content.title');
    }

    public static function canAccess(): bool
    {
        return self::userCan(self::PERMISSION);
    }

    public function mount(): void
    {
        $mail = $this->editable();

        if (! $mail instanceof EditableMailInterface) {
            $this->mail = null;

            return;
        }

        $this->form->fill($this->stateFor($mail, $this->store()->find($mail->key())));
    }

    public function form(Schema $schema): Schema
    {
        $mail = $this->editable();

        return $schema
            ->components($mail instanceof EditableMailInterface ? $this->fields($mail) : [])
            ->statePath('data');
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);
        $mail = $this->editable();
        abort_unless($mail instanceof EditableMailInterface, 404);

        $state = $this->form->getState();
        [$document, $extraKeys] = $this->documentFrom($mail, $state);
        $errors = (new MailContentRules)->errors($mail, $document);

        if ($errors !== []) {
            throw ValidationException::withMessages($this->formErrors($errors, $extraKeys));
        }

        // Nothing changed anywhere: the mail is the module's again, not a customized copy of it
        if ($this->isUntouched($document)) {
            $this->store()->reset($mail->key());
        } else {
            $this->store()->save($mail->key(), $document);
        }

        Log::info('Mail content saved', ['actor_id' => auth()->id(), 'mail_key' => $mail->key()]);
        $this->refreshMedia($mail->key());

        Notification::make()
            ->title(__('filament.mail_content.saved'))
            ->success()
            ->send();
    }

    /**
     * The editable mails by module, the core's first, with their status.
     *
     * @return list<array{label: string, mails: list<array{key: string, label: string, description: string, status: string, url: string}>}>
     */
    public function groups(): array
    {
        $registry = app(EditableMailRegistryInterface::class);
        $groups = [];

        foreach ($registry->all() as $registration) {
            $mail = $registry->build($registration->key);

            if (! $mail instanceof EditableMailInterface) {
                continue;
            }

            $group = $registration->module ?? '';
            $groups[$group] ??= ['label' => $this->moduleLabel($registration->module), 'mails' => []];
            $groups[$group]['mails'][] = [
                'key' => $registration->key,
                'label' => $mail->label(),
                'description' => $mail->description(),
                'status' => $this->statusOf($mail),
                'url' => self::getUrl(['correo' => $registration->key]),
            ];
        }

        return array_values($groups);
    }

    /**
     * What the mail being edited offers to name, for the page.
     *
     * @return list<MailPlaceholderDTO>
     */
    public function placeholders(): array
    {
        return $this->editable()?->placeholders() ?? [];
    }

    /** Whether the module changed the mail's original text since it was customized */
    public function needsReview(): bool
    {
        $mail = $this->editable();

        return $mail instanceof EditableMailInterface && $this->statusOf($mail) === 'review';
    }

    /**
     * The original texts of the mail being edited, for the review notice.
     *
     * @return array{subject: string, body: string, sign_off: string}
     */
    public function originals(): array
    {
        $mail = $this->editable();

        return [
            'subject' => $mail?->defaultSubject() ?? '',
            'body' => $this->plainText($mail?->defaultBody() ?? ''),
            'sign_off' => $mail?->defaultSignOff() ?? '',
        ];
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        if (! $this->editable() instanceof EditableMailInterface) {
            return array_filter([$this->knowledgeGuideAction(self::GUIDE)]);
        }

        return array_filter([
            Action::make('back')
                ->label(__('filament.mail_content.actions.back'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(self::getUrl()),
            ReadOnlyActions::allow(Action::make('preview')
                ->label(__('filament.mail_content.actions.preview'))
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->modalHeading(__('filament.mail_content.actions.preview_heading'))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('common.close'))
                ->modalWidth('5xl')
                ->mountUsing(function (): void {
                    $this->previews = $this->renderPreviews();
                })
                ->modalContent(fn (): View => view('filament.pages.settings.mail-content-preview', ['previews' => $this->previews]))),
            Action::make('sendTest')
                ->label(__('filament.mail_content.actions.send_test'))
                ->icon('heroicon-o-paper-airplane')
                ->color('gray')
                ->action(fn () => $this->sendTest()),
            Action::make('reset')
                ->label(__('filament.mail_content.actions.reset'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('danger')
                ->visible(fn (): bool => $this->mail !== null && $this->store()->find($this->mail) instanceof MailContentDocument)
                ->requiresConfirmation()
                ->modalHeading(__('filament.mail_content.actions.reset_heading'))
                ->modalDescription(__('filament.mail_content.actions.reset_description'))
                ->modalSubmitActionLabel(__('filament.mail_content.actions.reset'))
                ->schema([
                    Checkbox::make('confirmation')
                        ->label(__('filament.mail_content.actions.reset_confirmation'))
                        ->accepted()
                        ->required(),
                ])
                ->action(fn () => $this->resetContent()),
            $this->knowledgeGuideAction(self::GUIDE),
        ]);
    }

    /**
     * @return list<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label(__('common.save'))
                ->submit('save'),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function fields(EditableMailInterface $mail): array
    {
        $slots = $mail->slots();
        $markers = implode(', ', array_map(static fn (MailPlaceholderDTO $placeholder): string => '{{'.$placeholder->name.'}}', $mail->placeholders()));
        $fields = [];

        if ($slots->subject) {
            $fields[] = TextInput::make('subject')
                ->label(__('filament.mail_content.fields.subject'))
                ->helperText(__('filament.mail_content.fields.markers_help', ['markers' => $markers]))
                ->required()
                ->maxLength(MailContentRules::MAX_SUBJECT);
        }

        if ($slots->body) {
            $fields[] = EditorImages::configure(
                RichEditor::make('body')
                    ->label(__('filament.mail_content.fields.body'))
                    ->helperText(__('filament.mail_content.fields.body_help'))
                    ->toolbarButtons([
                        ['bold', 'italic', 'underline', 'link'],
                        ['bulletList', 'orderedList'],
                        ['attachFiles', 'mergeTags'],
                        ['undo', 'redo'],
                    ])
                    ->mergeTags($this->mergeTags($mail))
                    ->columnSpanFull(),
                EditorImageOrigin::Mail,
            );
        }

        if ($slots->signOff) {
            $fields[] = Textarea::make('sign_off')
                ->label(__('filament.mail_content.fields.sign_off'))
                ->helperText(__('filament.mail_content.fields.markers_help', ['markers' => $markers]))
                ->rows(3)
                ->maxLength(MailContentRules::MAX_SIGN_OFF);
        }

        if ($slots->mainButton) {
            $fields[] = Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('main_button_label')
                    ->label(__('filament.mail_content.fields.main_button_label'))
                    ->helperText(__('filament.mail_content.fields.label_help'))
                    ->required()
                    ->maxLength(MailContentRules::MAX_BUTTON_LABEL),
                TextInput::make('main_button_url')
                    ->label(__('filament.mail_content.fields.main_button_url'))
                    ->helperText(__('filament.mail_content.fields.target_help'))
                    ->required(),
            ]);
        }

        if ($slots->extraButtons) {
            $fields[] = Repeater::make('extra_buttons')
                ->label(__('filament.mail_content.fields.extra_buttons'))
                ->addActionLabel(__('filament.mail_content.fields.add_button'))
                ->schema([
                    TextInput::make('label')
                        ->label(__('filament.mail_content.fields.button_label'))
                        ->helperText(__('filament.mail_content.fields.label_help'))
                        ->required()
                        ->maxLength(MailContentRules::MAX_BUTTON_LABEL),
                    TextInput::make('url')
                        ->label(__('filament.mail_content.fields.button_url'))
                        ->helperText(__('filament.mail_content.fields.target_help'))
                        ->required(),
                ])
                ->columns(['default' => 1, 'md' => 2])
                ->maxItems(MailContentDocument::MAX_EXTRA_BUTTONS)
                ->defaultItems(0)
                ->columnSpanFull();
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    private function mergeTags(EditableMailInterface $mail): array
    {
        $tags = [];

        foreach ($mail->placeholders() as $placeholder) {
            $tags[$placeholder->name] = $placeholder->label;
        }

        return $tags;
    }

    /**
     * @return array<string, mixed>
     */
    private function stateFor(EditableMailInterface $mail, ?MailContentDocument $document): array
    {
        $button = $document->mainButton ?? $mail->defaultMainButton();

        return [
            'subject' => $document->subject ?? $mail->defaultSubject(),
            'body' => $document->body ?? $mail->defaultBody(),
            'sign_off' => $document->signOff ?? $mail->defaultSignOff(),
            'main_button_label' => $button?->label,
            'main_button_url' => $button?->url,
            'extra_buttons' => array_map(static fn (MailButton $extra): array => $extra->toArray(), $document->extraButtons ?? []),
        ];
    }

    /**
     * The document the form describes; a slot left as the mail writes it is stored as null, so it
     * keeps following the module. Also the form keys of the extra buttons kept, in order.
     *
     * @param  array<string, mixed>  $state
     * @return array{MailContentDocument, list<string>}
     */
    private function documentFrom(EditableMailInterface $mail, array $state): array
    {
        $slots = $mail->slots();
        $default = $mail->defaultMainButton();

        $subject = $slots->subject ? $this->changed($this->string($state['subject'] ?? null), $mail->defaultSubject()) : null;
        $signOff = $slots->signOff ? $this->changed($this->string($state['sign_off'] ?? null), $mail->defaultSignOff()) : null;
        $body = $slots->body ? $this->changedBody($this->string($state['body'] ?? null), $mail->defaultBody()) : null;

        $mainButton = null;
        if ($slots->mainButton) {
            $button = new MailButton(trim($this->string($state['main_button_label'] ?? null)), trim($this->string($state['main_button_url'] ?? null)));
            $mainButton = $default instanceof MailButton && $button->label === $default->label && $button->url === $default->url ? null : $button;
        }

        $extraButtons = [];
        $extraKeys = [];
        if ($slots->extraButtons) {
            foreach (is_array($state['extra_buttons'] ?? null) ? $state['extra_buttons'] : [] as $itemKey => $item) {
                $label = trim($this->string(is_array($item) ? ($item['label'] ?? null) : null));
                $url = trim($this->string(is_array($item) ? ($item['url'] ?? null) : null));

                if ($label !== '' || $url !== '') {
                    $extraButtons[] = new MailButton($label, $url);
                    $extraKeys[] = (string) $itemKey;
                }
            }
        }

        return [
            new MailContentDocument($subject, $body, $signOff, $mainButton, $extraButtons, MailContentFingerprint::of($mail)),
            $extraKeys,
        ];
    }

    private function changed(string $value, string $default): ?string
    {
        $normalise = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', $text));

        return $normalise($value) === $normalise($default) ? null : trim(str_replace(["\r\n", "\r"], "\n", $value));
    }

    private function changedBody(string $html, string $default): ?string
    {
        // Spaces between tags and attribute order aside, an untouched block is the module's
        $normalise = static fn (string $text): string => trim((string) preg_replace(['/>\s+</', '/\s+/u'], ['><', ' '], $text));

        if ($normalise($html) === $normalise($default)) {
            return null;
        }

        $empty = trim(strip_tags($html)) === '' && ! str_contains($html, '<img') && ! str_contains($html, 'data-type="mergeTag"');

        return $empty ? '' : $html;
    }

    private function isUntouched(MailContentDocument $document): bool
    {
        return $document->subject === null && $document->body === null && $document->signOff === null
            && ! $document->mainButton instanceof MailButton && $document->extraButtons === [];
    }

    /** An editor HTML as text, its merge tags written as markers */
    private function plainText(string $html): string
    {
        $html = (string) preg_replace_callback(
            '~<span\b[^>]*\bdata-type="mergeTag"[^>]*>.*?</span>~is',
            static fn (array $tag): string => preg_match('/\bdata-id="([a-z][a-z0-9_]*)"/', $tag[0], $id) === 1 ? '{{'.$id[1].'}}' : '',
            $html,
        );
        $html = (string) preg_replace('~</(p|li|h[1-6])>~i', "\n", $html);

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Rules' fields to the form's state paths.
     *
     * @param  array<string, string>  $errors
     * @param  list<string>  $extraKeys
     * @return array<string, string>
     */
    private function formErrors(array $errors, array $extraKeys): array
    {
        $mapped = [];

        foreach ($errors as $field => $message) {
            $path = match (true) {
                $field === 'main_button', $field === 'main_button.label' => 'main_button_label',
                $field === 'main_button.url' => 'main_button_url',
                preg_match('/^extra_buttons\.(\d+)\.(label|url)$/', $field, $match) === 1 => 'extra_buttons.'.($extraKeys[(int) $match[1]] ?? $match[1]).'.'.$match[2],
                default => $field,
            };

            $mapped['data.'.$path] = $message;
        }

        return $mapped;
    }

    /**
     * Every variant of the mail with what the form holds now, saved or not.
     *
     * @return list<array{label: string|null, html: string}>
     */
    private function renderPreviews(): array
    {
        $mail = $this->editable();

        if (! $mail instanceof EditableMailInterface) {
            return [];
        }

        [$document] = $this->documentFrom($mail, $this->rawState());
        $variants = $mail->variants() === [] ? ['' => null] : $mail->variants();
        $previews = [];

        foreach ($variants as $variant => $label) {
            $previews[] = [
                'label' => $label,
                'html' => (string) $mail->preview($document, $variant === '' ? null : (string) $variant)->render(),
            ];
        }

        return $previews;
    }

    /**
     * What the form holds now, unvalidated.
     *
     * @return array<string, mixed>
     */
    private function rawState(): array
    {
        $state = $this->form->getRawState();
        /** @var array<string, mixed> $state */
        $state = $state instanceof Arrayable ? $state->toArray() : $state;

        // The editor keeps its content as a document while it is edited, as HTML once saved
        if (is_array($state['body'] ?? null)) {
            try {
                $state['body'] = RichContentRenderer::make($state['body'])->toUnsafeHtml();
            } catch (Throwable) {
                $state['body'] = null;
            }
        }

        return $state;
    }

    private function sendTest(): void
    {
        abort_unless(self::canAccess(), 403);
        $mail = $this->editable();
        $user = auth()->user();
        abort_unless($mail instanceof EditableMailInterface && $user !== null, 404);

        $stopped = app(MailTestServiceInterface::class)->whyMailWouldNotLeave();

        if ($stopped !== null) {
            Notification::make()->title(__('filament.mail_content.actions.send_failed'))->body($stopped)->danger()->send();

            return;
        }

        [$document] = $this->documentFrom($mail, $this->rawState());
        $variants = array_keys($mail->variants());

        try {
            $message = $mail->preview($document, isset($variants[0]) ? (string) $variants[0] : null);
            Mail::to((string) $user->getAttribute('email'))->send(new MailContentTestMail((string) $message->render(), (string) $message->subject));
        } catch (Throwable $exception) {
            Log::warning('The test of an editable mail could not be sent.', ['mail_key' => $mail->key(), 'exception' => $exception::class]);
            Notification::make()->title(__('filament.mail_content.actions.send_failed'))->danger()->send();

            return;
        }

        Notification::make()->title(__('filament.mail_content.actions.sent'))->success()->send();
    }

    private function resetContent(): void
    {
        abort_unless(self::canAccess(), 403);
        $mail = $this->editable();
        abort_unless($mail instanceof EditableMailInterface, 404);

        $this->store()->reset($mail->key());
        Log::info('Mail content reset', ['actor_id' => auth()->id(), 'mail_key' => $mail->key()]);
        $this->refreshMedia($mail->key());
        $this->form->fill($this->stateFor($mail, null));

        Notification::make()->title(__('filament.mail_content.actions.reset_done'))->success()->send();
    }

    /** The library's uses of this mail's images; never fails the save, the nightly sync settles it */
    private function refreshMedia(string $key): void
    {
        try {
            resolve(MediaIndexerInterface::class)->refresh(MailContentMediaSource::TYPE, $key);
        } catch (Throwable $exception) {
            Log::warning('[Media] Could not refresh the media usages of an editable mail; it is concealed until the next sync.', ['exception' => $exception::class]);
            MediaSourceSyncState::markLost(MailContentMediaSource::TYPE);
        }
    }

    private function statusOf(EditableMailInterface $mail): string
    {
        $document = $this->store()->find($mail->key());

        if (! $document instanceof MailContentDocument) {
            return 'original';
        }

        return MailContentFingerprint::matches($mail, $document) ? 'customized' : 'review';
    }

    private function moduleLabel(?string $module): string
    {
        if ($module === null) {
            return __('filament.mail_content.core_group');
        }

        try {
            return app(ModuleManagerServiceInterface::class)->findByName($module)?->displayName() ?? $module;
        } catch (Throwable) {
            return $module;
        }
    }

    private function editable(): ?EditableMailInterface
    {
        if ($this->mail === null) {
            return null;
        }

        if ($this->editable?->key() !== $this->mail) {
            $this->editable = app(EditableMailRegistryInterface::class)->build($this->mail);
        }

        return $this->editable;
    }

    private function store(): MailContentStoreInterface
    {
        return app(MailContentStoreInterface::class);
    }
}
