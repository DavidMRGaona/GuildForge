<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Application\Navigation\Services\FooterMenusInterface;
use App\Application\Navigation\Services\RouteRegistryInterface;
use App\Domain\Navigation\Enums\LegalLinkObstacle;
use App\Domain\Navigation\Enums\LinkTarget;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Enums\MenuVisibility;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\MenuItemResource\Pages\CreateMenuItem;
use App\Filament\Resources\MenuItemResource\Pages\EditMenuItem;
use App\Filament\Resources\MenuItemResource\Pages\ListMenuItems;
use App\Filament\Support\NarrowTable;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Navigation\Services\LegalMenuLinks;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Throwable;

class MenuItemResource extends BaseResource
{
    protected static ?string $model = MenuItemModel::class;

    protected static ?string $recordTitleAttribute = 'label';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bars-3';

    protected static ?int $navigationSort = 20;

    /** State and tab of the links holding a value this version does not know (core#1035); never stored. */
    public const string UNKNOWN = 'unknown';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Site->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return __('filament.menu_items.navigation');
    }

    public static function getModelLabel(): string
    {
        return __('filament.menu_items.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('filament.menu_items.plural');
    }

    /**
     * Which menu a link is in, since the header and the footers may hold links with one label (core#978)
     *
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof MenuItemModel) {
            return [];
        }

        $location = $record->location?->value;

        return [
            __('filament.menu_items.fields.location') => $location === null
                ? __('filament.menu_items.locations.unknown')
                : self::locationOptions()[$location] ?? $location,
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(2)
                    ->schema([
                        Select::make('location')
                            ->label(__('filament.menu_items.fields.location'))
                            ->options(fn (): array => self::locationOptions())
                            ->required()
                            ->placeholder(fn (?MenuItemModel $record): string => (string) __(self::holdsUnknown($record, 'location')
                                ? 'filament.menu_items.locations.unknown'
                                : 'filament-forms::components.select.placeholder'))
                            ->helperText(fn (?MenuItemModel $record): ?string => self::holdsUnknown($record, 'location')
                                ? (string) __('filament.menu_items.locations.unknown_help')
                                : null)
                            ->native(false)
                            ->live(),

                        Select::make('parent_id')
                            ->label(__('filament.menu_items.fields.parent'))
                            ->options(function (Get $get) {
                                $location = $get('location');
                                if (! $location) {
                                    return [];
                                }

                                return MenuItemModel::query()
                                    ->where('location', $location)
                                    ->whereNull('parent_id')
                                    ->pluck('label', 'id')
                                    ->toArray();
                            })
                            ->searchable()
                            ->nullable()
                            ->native(false)
                            ->helperText(__('filament.menu_items.fields.parent_help')),
                    ]),

                TextInput::make('label')
                    ->label(__('filament.menu_items.fields.label'))
                    ->required()
                    ->maxLength(100),

                Grid::make(2)
                    ->schema([
                        Select::make('route')
                            ->label(__('filament.menu_items.fields.page'))
                            ->options(fn (?MenuItemModel $record): array => self::pageOptions($record))
                            ->searchable()
                            ->nullable()
                            ->native(false)
                            ->helperText(__('filament.menu_items.fields.page_help'))
                            ->afterStateHydrated(function (Select $component, ?string $state, ?MenuItemModel $record): void {
                                if (! $record instanceof MenuItemModel || $state === null) {
                                    return;
                                }
                                $routeParams = $record->route_params;
                                if (isset($routeParams['slug'])) {
                                    $component->state($state.':'.$routeParams['slug']);
                                }
                            }),

                        TextInput::make('url')
                            ->label(__('filament.menu_items.fields.url'))
                            ->helperText(__('filament.menu_items.fields.url_help'))
                            ->url()
                            ->nullable(),
                    ]),

                Grid::make(3)
                    ->schema([
                        TextInput::make('icon')
                            ->label(__('filament.menu_items.fields.icon'))
                            ->placeholder('heroicon-o-home')
                            ->helperText(__('filament.menu_items.fields.icon_help'))
                            ->nullable(),

                        Select::make('target')
                            ->label(__('filament.menu_items.fields.target'))
                            ->options([
                                LinkTarget::Self->value => __('filament.menu_items.targets.self'),
                                LinkTarget::Blank->value => __('filament.menu_items.targets.blank'),
                            ])
                            ->required()
                            ->default(LinkTarget::Self->value)
                            ->native(false),

                        TextInput::make('sort_order')
                            ->label(__('filament.menu_items.fields.sort_order'))
                            ->numeric()
                            ->default(0)
                            ->minValue(0),
                    ]),

                Grid::make(2)
                    ->schema([
                        Select::make('visibility')
                            ->label(__('filament.menu_items.fields.visibility'))
                            ->options(self::visibilityOptions())
                            ->required()
                            ->default(MenuVisibility::Public->value)
                            ->placeholder(fn (?MenuItemModel $record): string => (string) __(self::holdsUnknown($record, 'visibility')
                                ? 'filament.menu_items.visibility.unknown'
                                : 'filament-forms::components.select.placeholder'))
                            ->helperText(fn (?MenuItemModel $record): ?string => self::holdsUnknown($record, 'visibility')
                                ? (string) __('filament.menu_items.visibility.unknown_help')
                                : null)
                            ->native(false)
                            ->live(),

                        Select::make('permissions')
                            ->label(__('filament.menu_items.fields.permissions'))
                            ->options(self::getAvailablePermissions())
                            ->multiple()
                            ->searchable()
                            ->visible(fn (Get $get): bool => $get('visibility') === MenuVisibility::Permission->value)
                            ->helperText(__('filament.menu_items.fields.permissions_help')),
                    ]),

                Toggle::make('is_active')
                    ->label(__('filament.menu_items.fields.is_active'))
                    ->default(true)
                    ->helperText(__('filament.menu_items.fields.is_active_help')),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('label')
                    ->label(__('filament.menu_items.fields.label'))
                    ->searchable()
                    ->sortable()
                    ->description(fn (MenuItemModel $record): string => implode('. ', array_filter([
                        $record->parent_id === null
                            ? null
                            : '↳ '.__('filament.menu_items.submenu_of', ['parent' => $record->parent->label ?? '']),
                        self::whyNotDrawn($record),
                    ])))
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME]),

                TextColumn::make('route')
                    ->label(__('filament.menu_items.fields.link'))
                    // Not formatStateUsing(): it is never asked about a link without a page (core#1240)
                    ->state(function (MenuItemModel $record): string {
                        if ($record->route) {
                            $routes = resolve(RouteRegistryInterface::class)->getAvailableRoutes();
                            $key = $record->route;
                            $routeParams = $record->route_params;
                            if (isset($routeParams['slug'])) {
                                $key .= ':'.$routeParams['slug'];
                            }

                            return $routes[$key] ?? $routes[$record->route] ?? $record->route;
                        }
                        if ($record->url) {
                            return $record->url;
                        }

                        return '-';
                    })
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME])
                    ->toggleable()
                    ->visibleFrom('xl'),

                TextColumn::make('visibility')
                    ->label(__('filament.menu_items.fields.visibility'))
                    ->badge()
                    // Never blank: a value this version does not know has a label of its own (core#1035)
                    ->state(fn (MenuItemModel $record): string => $record->visibility->value ?? self::UNKNOWN)
                    ->color(fn (string $state): string => match (MenuVisibility::tryFrom($state)) {
                        MenuVisibility::Public => 'success',
                        MenuVisibility::Authenticated => 'warning',
                        MenuVisibility::Guests => 'info',
                        MenuVisibility::Members => 'primary',
                        MenuVisibility::Permission => 'danger',
                        null => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => self::visibilityOptions()[$state]
                        ?? __('filament.menu_items.visibility.unknown'))
                    ->visibleFrom('sm'),

                IconColumn::make('is_active')
                    ->label(__('filament.menu_items.fields.is_active'))
                    ->boolean(),

                TextColumn::make('sort_order')
                    ->label(__('filament.menu_items.fields.sort_order'))
                    ->alignCenter()
                    ->sortable()
                    ->visibleFrom('sm')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('module')
                    ->label(__('filament.menu_items.fields.module'))
                    ->badge()
                    ->color(fn (?string $state): string => $state === MenuItemModel::CORE_MODULE ? 'warning' : 'gray')
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        MenuItemModel::CORE_MODULE => __('filament.menu_items.modules.core'),
                        null => '-',
                        default => $state,
                    })
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('visibility')
                    ->label(__('filament.menu_items.fields.visibility'))
                    ->options(self::visibilityOptions()),
            ])
            // One menu: labelled row actions made the table overflow its container
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    EditAction::make(),
                    DeleteAction::make(),
                ]),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->using(function (Collection $records): void {
                        $records
                            ->filter(fn (Model $record): bool => Gate::allows('delete', $record))
                            ->each(fn (Model $record) => $record->delete());
                    }),
            ])
            ->reorderable('sort_order')
            // Children right after their parent. No join: reordering runs an UPDATE on this
            // same query, and a joined table makes `id` ambiguous there
            ->modifyQueryUsing(
                fn (Builder $query) => $query
                    ->with(['parent', 'children'])
                    ->orderByRaw('COALESCE((SELECT parent.sort_order FROM menu_items AS parent WHERE parent.id = menu_items.parent_id), menu_items.sort_order)')
                    ->orderByRaw('COALESCE(menu_items.parent_id, menu_items.id)')
                    ->orderByRaw('menu_items.parent_id IS NOT NULL')
                    ->orderBy('menu_items.sort_order')
            );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMenuItems::route('/'),
            'create' => CreateMenuItem::route('/create'),
            'edit' => EditMenuItem::route('/{record}/edit'),
        ];
    }

    /**
     * The selectable pages, plus the record's own route when it is no longer one of them
     * (its module was uninstalled, or an old sync copied an admin route): the select
     * validates the state against its options, so without it the admin could not even
     * deactivate the link.
     *
     * @return array<string, string>
     */
    private static function pageOptions(?MenuItemModel $record): array
    {
        $options = resolve(RouteRegistryInterface::class)->getAvailableRoutes();

        if (! $record instanceof MenuItemModel || $record->route === null) {
            return $options;
        }

        $key = $record->route;
        $routeParams = $record->route_params;
        if (isset($routeParams['slug'])) {
            $key .= ':'.$routeParams['slug'];
        }

        $options[$key] ??= __('filament.menu_items.fields.page_unavailable', ['route' => $key]);

        return $options;
    }

    /**
     * Parse route keys with embedded params (e.g. "legal.show:aviso-legal")
     * into separate route name and route_params fields.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function splitRouteParams(array $data): array
    {
        $route = $data['route'] ?? null;

        if ($route !== null && str_contains($route, ':')) {
            [$routeName, $slug] = explode(':', $route, 2);
            $data['route'] = $routeName;
            $data['route_params'] = ['slug' => $slug];
        } else {
            $data['route_params'] = null;
        }

        return $data;
    }

    /**
     * The header and every footer menu, with the names the footer page gives them (core#697).
     *
     * @return array<string, string>
     */
    public static function locationOptions(): array
    {
        return [
            MenuLocation::Header->value => __('filament.menu_items.locations.header'),
            ...resolve(FooterMenusInterface::class)->options(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function visibilityOptions(): array
    {
        $options = [];

        foreach (MenuVisibility::cases() as $visibility) {
            $options[$visibility->value] = __('filament.menu_items.visibility.'.$visibility->value);
        }

        return $options;
    }

    /**
     * Whether the stored link holds a value this version does not know, read as null (core#1035).
     *
     * @param  'location'|'visibility'  $column
     */
    private static function holdsUnknown(?MenuItemModel $record, string $column): bool
    {
        return $record instanceof MenuItemModel && $record->exists && $record->{$column} === null;
    }

    /**
     * Why the site does not draw the link though it is active: its legal page is not published (core#1369).
     * In the header it stays as the button that opens the links under it (core#1397).
     */
    private static function whyNotDrawn(MenuItemModel $record): ?string
    {
        if (! $record->is_active) {
            return null;
        }

        $obstacle = self::legalObstacle($record);

        if (! $obstacle instanceof LegalLinkObstacle) {
            return null;
        }

        $opensLinks = $record->location === MenuLocation::Header
            && $record->children->contains(static fn (MenuItemModel $child): bool => $child->is_active
                && ! self::legalObstacle($child) instanceof LegalLinkObstacle);

        return (string) __('filament.menu_items.legal_page.'.$obstacle->value.($opensLinks ? '_opens' : ''));
    }

    private static function legalObstacle(MenuItemModel $record): ?LegalLinkObstacle
    {
        return resolve(LegalMenuLinks::class)->obstacleFor($record->url, $record->route, $record->route_params ?? []);
    }

    /**
     * Get list of available permissions for the select.
     *
     * @return array<string, string>
     */
    protected static function getAvailablePermissions(): array
    {
        // Get permissions from the database
        try {
            return PermissionModel::query()
                ->orderBy('key')
                ->pluck('label', 'key')
                ->toArray();
        } catch (Throwable) {
            return [];
        }
    }
}
