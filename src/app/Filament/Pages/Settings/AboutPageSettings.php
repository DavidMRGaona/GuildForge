<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Services\SettingsServiceInterface;
use App\Application\Social\SocialNetwork;
use App\Application\Social\SocialUrl;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Concerns\ManagesPageSettings;
use App\Filament\Forms\Components\MediaLibraryPicker;
use App\Filament\Forms\ImageUploads;
use App\Filament\Forms\RichEditor\EditorImages;
use App\Filament\Support\PanelNavigationGroup;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * @property Schema $form
 */
final class AboutPageSettings extends Page implements HasForms
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;
    use ManagesPageSettings;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.pages.settings.about-page-settings';

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('filament.pages.about.title');
    }

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Site->getLabel();
    }

    public function getTitle(): string
    {
        return __('filament.pages.about.title');
    }

    public static function canAccess(): bool
    {
        return self::userCan('pages.manage');
    }

    public function mount(SettingsServiceInterface $settingsService): void
    {
        $this->form->fill($this->loadSettings($settingsService));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Tabs')
                    ->tabs([
                        Tab::make(__('filament.pages.about.tabs.hero'))
                            ->schema([
                                MediaLibraryPicker::attachTo(
                                    FileUpload::make('about_hero_image')
                                        ->label(__('filament.settings.about.hero_image'))
                                        ->helperText(__('filament.settings.about.hero_image_help'))
                                        ->tap(ImageUploads::images(...))
                                        ->disk('images')
                                        ->directory('about')
                                        ->getUploadedFileNameForStorageUsing(
                                            fn (TemporaryUploadedFile $file): string => Str::uuid()->toString().'.'.$file->getClientOriginalExtension()
                                        )
                                        ->maxSize(2048)
                                        ->nullable()
                                        ->columnSpanFull(),
                                    storedPaths: fn (): array => self::storedImagePaths('about_hero_image'),
                                ),

                                TextInput::make('about_tagline')
                                    ->label(__('filament.settings.about.tagline'))
                                    ->helperText(__('filament.settings.about.tagline_help'))
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                            ]),

                        Tab::make(__('filament.pages.about.tabs.content'))
                            ->schema([
                                Repeater::make('about_activities')
                                    ->label(__('filament.settings.about.activities'))
                                    ->helperText(__('filament.settings.about.activities_help'))
                                    ->schema([
                                        Select::make('icon')
                                            ->label(__('filament.settings.about.activity_icon'))
                                            ->options($this->getActivityIconOptions())
                                            ->required()
                                            ->native(false),
                                        TextInput::make('title')
                                            ->label(__('filament.settings.about.activity_title'))
                                            ->required()
                                            ->maxLength(100),
                                        Textarea::make('description')
                                            ->label(__('filament.settings.about.activity_description'))
                                            ->required()
                                            ->rows(2)
                                            ->maxLength(500),
                                    ])
                                    ->reorderable()
                                    ->collapsible()
                                    ->collapsed()
                                    ->itemLabel(fn (array $state): ?string => $state['title'] ?? null)
                                    ->maxItems(8)
                                    ->columnSpanFull(),

                                EditorImages::configure(RichEditor::make('about_history')
                                    ->label(__('filament.settings.about.history'))
                                    ->helperText(__('filament.settings.about.history_help'))
                                    ->columnSpanFull(), EditorImageOrigin::About),
                            ]),

                        Tab::make(__('filament.pages.about.tabs.join'))
                            ->schema([
                                Repeater::make('join_steps')
                                    ->label(__('filament.settings.about.join_steps'))
                                    ->helperText(__('filament.settings.about.join_steps_help'))
                                    ->schema([
                                        TextInput::make('title')
                                            ->label(__('filament.settings.about.join_step_title'))
                                            ->required()
                                            ->maxLength(100),
                                        Textarea::make('description')
                                            ->label(__('filament.settings.about.join_step_description'))
                                            ->rows(2)
                                            ->maxLength(500),
                                    ])
                                    ->reorderable()
                                    ->collapsible()
                                    ->collapsed()
                                    ->itemLabel(fn (array $state): ?string => $state['title'] ?? null)
                                    ->maxItems(6)
                                    ->columnSpanFull(),
                            ]),

                        Tab::make(__('filament.pages.about.tabs.location'))
                            ->schema([
                                TextInput::make('location_name')
                                    ->label(__('filament.settings.location.name'))
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('location_address')
                                    ->label(__('filament.settings.location.address'))
                                    ->required()
                                    ->maxLength(255)
                                    ->columnSpanFull(),
                                TextInput::make('location_lat')
                                    ->label(__('filament.settings.location.lat'))
                                    ->required()
                                    ->numeric()
                                    ->rules(['required', 'numeric', 'between:-90,90']),
                                TextInput::make('location_lng')
                                    ->label(__('filament.settings.location.lng'))
                                    ->required()
                                    ->numeric()
                                    ->rules(['required', 'numeric', 'between:-180,180']),
                                TextInput::make('location_zoom')
                                    ->label(__('filament.settings.location.zoom'))
                                    ->required()
                                    ->numeric()
                                    ->rules(['required', 'integer', 'between:1,18'])
                                    ->default('15'),
                            ])->columns(2),

                        Tab::make(__('filament.pages.about.tabs.contact'))
                            ->schema([
                                TextInput::make('contact_email')
                                    ->label(__('filament.settings.contact.email'))
                                    ->email()
                                    ->maxLength(255),
                                TextInput::make('contact_phone')
                                    ->label(__('filament.settings.contact.phone'))
                                    ->tel()
                                    ->maxLength(255),
                                Textarea::make('contact_address')
                                    ->label(__('filament.settings.contact.address'))
                                    ->rows(3)
                                    ->maxLength(500)
                                    ->columnSpanFull(),
                            ])->columns(2),

                        Tab::make(__('filament.pages.about.tabs.social'))
                            ->schema($this->socialNetworkFields()),
                    ])
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    public function save(SettingsServiceInterface $settingsService): void
    {
        $formData = $this->form->getState();
        $this->saveSettings($settingsService, $formData);

        Notification::make()
            ->title(__('filament.pages.about.saved'))
            ->success()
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
            'about_hero_image',
            'about_tagline',
            'about_activities',
            'about_history',
            'join_steps',
            'location_name',
            'location_address',
            'location_lat',
            'location_lng',
            'location_zoom',
            'contact_email',
            'contact_phone',
            'contact_address',
            'social_facebook',
            'social_instagram',
            'social_twitter',
            'social_discord',
            'social_tiktok',
            'social_bluesky',
            'social_telegram',
            'social_whatsapp',
            'social_youtube',
            'social_twitch',
            ...array_map(static fn (SocialNetwork $network): string => $network->visibilityKey(), SocialNetwork::cases()),
        ];
    }

    /**
     * Get the list of field names that need JSON encoding/decoding.
     *
     * @return array<string>
     */
    protected function getJsonFields(): array
    {
        return ['about_activities', 'join_steps'];
    }

    /**
     * Get the list of field names that are image uploads.
     *
     * @return array<string>
     */
    protected function getImageFields(): array
    {
        return ['about_hero_image'];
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
            'about_hero_image' => '',
            'about_tagline' => '',
            'about_activities' => [],
            'about_history' => '',
            'join_steps' => [],
            'location_name' => '',
            'location_address' => '',
            'location_lat' => '',
            'location_lng' => '',
            'location_zoom' => '15',
            'contact_email' => '',
            'contact_phone' => '',
            'contact_address' => '',
            'social_facebook' => '',
            'social_instagram' => '',
            'social_twitter' => '',
            'social_discord' => '',
            'social_tiktok' => '',
            'social_bluesky' => '',
            'social_telegram' => '',
            'social_whatsapp' => '',
            'social_youtube' => '',
            'social_twitch' => '',
            ...array_fill_keys(
                array_map(static fn (SocialNetwork $network): string => $network->visibilityKey(), SocialNetwork::cases()),
                '1',
            ),
        ];
    }

    /**
     * One row per social network: its address and whether it is shown on the public site.
     *
     * @return array<Grid>
     */
    private function socialNetworkFields(): array
    {
        $placeholders = [
            'facebook' => 'www.facebook.com/tu-pagina',
            'instagram' => 'www.instagram.com/tu-usuario',
            'twitter' => 'x.com/tu-usuario',
            'discord' => 'discord.gg/tu-servidor',
            'tiktok' => 'www.tiktok.com/@tu-usuario',
            'bluesky' => 'bsky.app/profile/tu-usuario',
            'telegram' => 't.me/tu-grupo',
            'whatsapp' => 'chat.whatsapp.com/tu-grupo',
            'youtube' => 'www.youtube.com/@tu-canal',
            'twitch' => 'www.twitch.tv/tu-canal',
        ];

        return array_map(
            static fn (SocialNetwork $network): Grid => Grid::make(['default' => 1, 'md' => 3])
                ->schema([
                    TextInput::make($network->settingKey())
                        ->label(__('filament.settings.social.'.$network->value))
                        ->prefix('https://')
                        ->placeholder($placeholders[$network->value])
                        ->maxLength(255)
                        ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($network): void {
                            if (is_string($value) && trim($value) !== '' && ! SocialUrl::isValid($value, $network)) {
                                $fail(__($network->allowedHosts() === null
                                    ? 'filament.settings.social.invalid'
                                    : 'filament.settings.social.invalid_host'));
                            }
                        })
                        ->columnSpan(['md' => 2]),
                    Toggle::make($network->visibilityKey())
                        ->label(__('filament.settings.social.visible'))
                        ->inline(false)
                        ->default(true),
                ]),
            SocialNetwork::cases(),
        );
    }

    /**
     * Get available activity icon options.
     *
     * @return array<string, string>
     */
    private function getActivityIconOptions(): array
    {
        return [
            'dice' => __('filament.settings.about.icons.dice'),
            'sword' => __('filament.settings.about.icons.sword'),
            'book' => __('filament.settings.about.icons.book'),
            'users' => __('filament.settings.about.icons.users'),
            'calendar' => __('filament.settings.about.icons.calendar'),
            'map' => __('filament.settings.about.icons.map'),
            'trophy' => __('filament.settings.about.icons.trophy'),
            'puzzle' => __('filament.settings.about.icons.puzzle'),
            'sparkles' => __('filament.settings.about.icons.sparkles'),
            'heart' => __('filament.settings.about.icons.heart'),
        ];
    }

    /**
     * Get location latitude for map preview.
     */
    public function getLocationLat(): string
    {
        return (string) ($this->data['location_lat'] ?? '');
    }

    /**
     * Get location longitude for map preview.
     */
    public function getLocationLng(): string
    {
        return (string) ($this->data['location_lng'] ?? '');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('core.panel.legal-pages')]);
    }
}
