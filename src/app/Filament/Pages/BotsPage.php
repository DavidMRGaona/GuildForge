<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Application\Bots\DTOs\BotDefinitionDTO;
use App\Application\Bots\DTOs\BotDTO;
use App\Application\Bots\Services\BotEditorInterface;
use App\Application\Bots\Services\BotRegistryInterface;
use App\Application\Bots\Services\BotsInterface;
use App\Application\DTOs\ImageOptimizationSettingsDTO;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Services\ImageOptimizationServiceInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Domain\Bots\ValueObjects\BotKey;
use App\Domain\Profiles\PublicName;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Forms\ImageUploads;
use App\Filament\Support\NarrowTable;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Images\AvatarPath;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/**
 * The bots of the modules (core#875): accounts that are not people, kept out of «Usuarios». Lists them
 * with their module, and changes only their public name and avatar. Bots are never created, deleted or
 * impersonated here: their modules create them, and they are no one to impersonate.
 */
final class BotsPage extends Page implements HasTable
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithTable;

    public const string PERMISSION = 'bots.manage';

    public const string STATE_ACTIVE = 'active';

    public const string STATE_DISABLED = 'disabled';

    public const string STATE_UNINSTALLED = 'uninstalled';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?int $navigationSort = 25;

    protected static ?string $slug = 'bots';

    protected string $view = 'filament.pages.bots';

    /**
     * The bots of the page drawn, described once per request (Livewire keeps no private state); null for
     * an id that is no longer a bot.
     *
     * @var array<string, BotDTO|null>|null
     */
    private ?array $described = null;

    /** @var array<string, array{name: string, enabled: bool}>|null installed modules by name */
    private ?array $modules = null;

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::People->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return __('filament.bots.title');
    }

    public function getTitle(): string
    {
        return __('filament.bots.title');
    }

    public function getSubheading(): string
    {
        return __('filament.bots.subheading');
    }

    public static function canAccess(): bool
    {
        return self::userCan(self::PERMISSION);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(UserModel::query()->withBots()->withTrashed()->whereNotNull('bot_key'))
            ->defaultSort('created_at')
            ->columns([
                ImageColumn::make('avatar_public_id')
                    ->label(__('filament.bots.fields.avatar'))
                    ->circular()
                    ->disk('images')
                    ->visibleFrom('md'),
                TextColumn::make('name')
                    ->label(__('filament.bots.fields.name'))
                    ->state(fn (UserModel $record): string => $this->describe($record)->name ?? '')
                    // The label its module gives, or the one stored when the module no longer offers it
                    ->description(fn (UserModel $record): string => $this->definition($record)->label ?? (string) $record->name)
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME]),
                TextColumn::make('module')
                    ->label(__('filament.bots.fields.module'))
                    ->state(fn (UserModel $record): string => $this->modules()[$this->moduleOf($record)]['name'] ?? $this->moduleOf($record))
                    ->visibleFrom('sm'),
                TextColumn::make('module_state')
                    ->label(__('filament.bots.fields.module_state'))
                    ->state(fn (UserModel $record): string => $this->moduleState($record))
                    ->formatStateUsing(static fn (string $state): string => __('filament.bots.module_states.'.$state))
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        self::STATE_ACTIVE => 'success',
                        self::STATE_DISABLED => 'warning',
                        default => 'gray',
                    })
                    ->visibleFrom('sm'),
                TextColumn::make('description')
                    ->label(__('filament.bots.fields.description'))
                    ->state(fn (UserModel $record): ?string => $this->definition($record)->description ?? null)
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('xl'),
                TextColumn::make('created_at')
                    ->label(__('filament.bots.fields.created_at'))
                    ->date('d/m/Y')
                    ->visibleFrom('2xl'),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    $this->editAction(),
                ]),
            ])
            ->recordAction('edit')
            ->emptyStateHeading(__('filament.bots.empty.heading'))
            ->emptyStateDescription(__('filament.bots.empty.description'))
            ->emptyStateIcon('heroicon-o-cpu-chip');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('core.panel.bots')]);
    }

    private function editAction(): Action
    {
        return Action::make('edit')
            ->label(__('filament.bots.edit.action'))
            ->icon('heroicon-o-pencil-square')
            // Checked again on every call, not only when the page opened: a permission taken away meanwhile
            ->authorize(static fn (): bool => self::userCan(self::PERMISSION))
            ->modalHeading(fn (UserModel $record): string => __('filament.bots.edit.heading', [
                'label' => $this->definition($record)->label ?? (string) $record->name,
            ]))
            ->modalSubmitActionLabel(__('common.save'))
            ->fillForm(static fn (UserModel $record): array => [
                'display_name' => $record->display_name,
                'avatar_public_id' => $record->avatar_public_id,
            ])
            ->schema([
                TextInput::make('display_name')
                    ->label(__('filament.bots.fields.name'))
                    ->maxLength(PublicName::MAX_LENGTH)
                    ->placeholder(static fn (): string => resolve(SiteBrandingServiceInterface::class)->siteName())
                    ->helperText(__('filament.bots.fields.name_help')),
                FileUpload::make('avatar_public_id')
                    ->label(__('filament.bots.fields.avatar'))
                    ->avatar()
                    // After avatar(): kept explicit, whatever image() avatar() calls
                    ->tap(ImageUploads::images(...))
                    ->disk('images')
                    ->directory(static fn (): string => BotEditorInterface::AVATAR_FOLDER.now()->format('Y/m'))
                    ->saveUploadedFileUsing(static fn (TemporaryUploadedFile $file): string => self::storeAvatar($file))
                    ->nullable(),
            ])
            ->action(function (UserModel $record, array $data): void {
                $name = $data['display_name'] ?? null;
                $avatar = $data['avatar_public_id'] ?? null;

                $saved = resolve(BotEditorInterface::class)->update(
                    (string) $record->getKey(),
                    is_string($name) ? $name : null,
                    is_string($avatar) ? $avatar : null,
                );

                $saved
                    ? Notification::make()->success()->title(__('filament.bots.edit.saved'))->send()
                    : Notification::make()->danger()->title(__('filament.bots.edit.not_a_bot'))->send();
            });
    }

    /**
     * Optimized like the avatars of people and named after the stored bytes, under `bots/<Y>/<m>/`.
     */
    private static function storeAvatar(TemporaryUploadedFile $file): string
    {
        $contents = $file->get();
        if ($contents === false) {
            throw new RuntimeException('Failed to read uploaded file');
        }

        $optimized = resolve(ImageOptimizationServiceInterface::class)->optimize(
            $contents,
            $file->getMimeType(),
            ImageOptimizationSettingsDTO::withOverrides([
                'maxWidth' => 512,
                'maxHeight' => 512,
                'quality' => 90,
                'minSizeBytes' => 0,
            ]),
        );

        $path = resolve(AvatarPath::class)->forUpload(BotEditorInterface::AVATAR_FOLDER.now()->format('Y/m'), $optimized);
        Storage::disk('images')->put($path, $optimized);

        return $path;
    }

    private function describe(UserModel $record): ?BotDTO
    {
        if ($this->described === null) {
            $records = $this->getTableRecords();
            $ids = [];
            foreach ($records instanceof Collection ? $records->all() : $records->items() as $row) {
                if ($row instanceof Model) {
                    $ids[] = strtolower((string) $row->getKey());
                }
            }
            $this->described = resolve(BotsInterface::class)->describe($ids);
        }

        $id = strtolower((string) $record->getKey());

        // A record outside the page drawn (an action's own request): described on its own
        if (! array_key_exists($id, $this->described)) {
            $this->described[$id] = resolve(BotsInterface::class)->describe([$id])[$id] ?? null;
        }

        return $this->described[$id];
    }

    private function definition(UserModel $record): ?BotDefinitionDTO
    {
        return resolve(BotRegistryInterface::class)->find((string) $record->bot_key);
    }

    private function moduleOf(UserModel $record): string
    {
        return BotKey::of((string) $record->bot_key)->module();
    }

    private function moduleState(UserModel $record): string
    {
        $module = $this->modules()[$this->moduleOf($record)] ?? null;

        return match (true) {
            $module === null => self::STATE_UNINSTALLED,
            $module['enabled'] => self::STATE_ACTIVE,
            default => self::STATE_DISABLED,
        };
    }

    /**
     * @return array<string, array{name: string, enabled: bool}>
     */
    private function modules(): array
    {
        if ($this->modules === null) {
            $this->modules = [];
            foreach (resolve(ModuleManagerServiceInterface::class)->all() as $module) {
                $this->modules[$module->name()->value] = ['name' => $module->displayName(), 'enabled' => $module->isEnabled()];
            }
        }

        return $this->modules;
    }
}
