<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Forms\Components\MediaLibraryPicker;
use App\Filament\Forms\ImageUploads;
use App\Filament\Resources\GalleryResource\Pages\CreateGallery;
use App\Filament\Resources\GalleryResource\Pages\EditGallery;
use App\Filament\Resources\GalleryResource\Pages\ListGalleries;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Persistence\Eloquent\Models\GalleryModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class GalleryResource extends BaseResource
{
    protected static ?string $model = GalleryModel::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-photo';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'title';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Content->getLabel();
    }

    public static function getModelLabel(): string
    {
        return __('galería');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Galerías');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')
                    ->label(__('Título'))
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Set $set, ?string $state) => $set('slug', Str::slug($state ?? ''))),
                TextInput::make('slug')
                    ->label(__('Slug'))
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->rules(['alpha_dash']),
                Textarea::make('description')
                    ->label(__('Descripción'))
                    ->rows(3)
                    ->maxLength(1000)
                    ->columnSpanFull(),
                Select::make('category_id')
                    ->label(__('filament.tags.fields.category'))
                    ->options(fn () => TagModel::roots()
                        ->forType('galleries')
                        ->ordered()
                        ->pluck('name', 'id'))
                    ->required()
                    ->searchable()
                    ->preload()
                    ->afterStateHydrated(function (Select $component, ?Model $record): void {
                        if ($record instanceof GalleryModel) {
                            $categoryId = $record->tags()
                                ->whereNull('parent_id')
                                ->first()?->id;
                            $component->state($categoryId);
                        }
                    }),
                Select::make('additional_tag_ids')
                    ->label(__('filament.tags.fields.additional'))
                    ->options(fn (Get $get) => TagModel::whereNotNull('parent_id')
                        ->forType('galleries')
                        ->when($get('category_id'), fn (Builder $q, string $id) => $q->where('id', '!=', $id))
                        ->ordered()
                        ->get()
                        ->mapWithKeys(fn (TagModel $tag): array => [$tag->id => $tag->getIndentedNameForSelect()]))
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->afterStateHydrated(function (Select $component, ?Model $record): void {
                        if ($record instanceof GalleryModel) {
                            $tagIds = $record->tags()
                                ->whereNotNull('parent_id')
                                ->pluck('id')
                                ->toArray();
                            $component->state($tagIds);
                        }
                    }),
                Toggle::make('is_published')
                    ->label(__('Publicada'))
                    ->default(false),
                Toggle::make('is_featured')
                    ->label(__('Destacada en inicio'))
                    ->helperText(__('Solo una galería puede estar destacada. Al activar esta opción se desactivará en las demás.'))
                    ->default(false)
                    ->afterStateUpdated(function (bool $state): void {
                        if ($state) {
                            GalleryModel::where('is_featured', true)->update(['is_featured' => false]);
                        }
                    }),
                Repeater::make('photos')
                    ->label(__('Fotos'))
                    ->helperText(__('La primera foto será la portada de la galería. Arrastra para reordenar.'))
                    ->relationship()
                    ->schema([
                        MediaLibraryPicker::attachTo(
                            FileUpload::make('image_public_id')
                                ->label(__('Imagen'))
                                ->tap(ImageUploads::images(...))
                                ->disk('images')
                                ->directory(fn (): string => 'galleries/'.now()->format('Y/m'))
                                ->getUploadedFileNameForStorageUsing(
                                    fn (TemporaryUploadedFile $file): string => Str::uuid()->toString().'.'.$file->getClientOriginalExtension()
                                )
                                ->maxSize(10240)
                                ->required(),
                        ),
                        TextInput::make('caption')
                            ->label(__('Descripción'))
                            ->maxLength(255),
                    ])
                    ->orderColumn('sort_order')
                    ->reorderable()
                    ->collapsible()
                    ->collapsed()
                    ->itemLabel(fn (array $state): ?string => $state['caption'] ?? null)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label(__('Título'))
                    ->searchable()
                    ->sortable()
                    ->limit(50)
                    ->wrap(),
                TextColumn::make('photos_count')
                    ->label(__('Fotos'))
                    ->alignCenter()
                    ->counts('photos')
                    ->sortable()
                    ->visibleFrom('sm'),
                IconColumn::make('is_published')
                    ->label(__('Publicada'))
                    ->boolean(),
                IconColumn::make('is_featured')
                    ->label(__('Destacada'))
                    ->boolean()
                    ->visibleFrom('sm'),
                TextColumn::make('created_at')
                    ->label(__('Creada'))
                    ->dateTime('d/m/Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_published')
                    ->label(__('Publicada')),
            ])
            // The whole row opens the record: «Ver detalles» shows what narrow screens hide (core#399)
            ->recordActions([
                RowDetailsAction::makeIconButton(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGalleries::route('/'),
            'create' => CreateGallery::route('/create'),
            'edit' => EditGallery::route('/{record}/edit'),
        ];
    }
}
