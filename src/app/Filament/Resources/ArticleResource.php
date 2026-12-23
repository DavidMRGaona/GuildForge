<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Profiles\PublicName;
use App\Domain\Proposals\Enums\ProposalType;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Forms\Components\MediaLibraryPicker;
use App\Filament\Forms\ImageUploads;
use App\Filament\Forms\RichEditor\EditorImages;
use App\Filament\Proposals\ProposalReviewPanel;
use App\Filament\Resources\ArticleResource\Pages\CreateArticle;
use App\Filament\Resources\ArticleResource\Pages\EditArticle;
use App\Filament\Resources\ArticleResource\Pages\ListArticles;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Scopes\WithoutBots;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ArticleResource extends BaseResource
{
    protected static ?string $model = ArticleModel::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'title';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Content->getLabel();
    }

    public static function getNavigationBadge(): ?string
    {
        return ProposalReviewPanel::navigationBadge(ProposalType::Article, ArticleModel::class);
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): string
    {
        return __('filament.proposals.navigation_badge');
    }

    public static function getModelLabel(): string
    {
        return __('artículo');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Artículos');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                ProposalReviewPanel::reviewSection(),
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
                    ->rules(['alpha_dash'])
                    ->helperText(__('filament.proposals.slug_hint')),
                Textarea::make('excerpt')
                    ->label(__('Extracto'))
                    ->rows(3)
                    ->maxLength(255)
                    ->columnSpanFull(),
                EditorImages::configure(RichEditor::make('content')
                    ->label(__('Contenido'))
                    ->required()
                    ->columnSpanFull(), EditorImageOrigin::Articles),
                MediaLibraryPicker::attachTo(
                    FileUpload::make('featured_image_public_id')
                        ->label(__('Imagen destacada'))
                        ->tap(ImageUploads::images(...))
                        ->disk('images')
                        ->directory(fn (): string => 'articles/'.now()->format('Y/m'))
                        ->getUploadedFileNameForStorageUsing(
                            fn (TemporaryUploadedFile $file): string => Str::uuid()->toString().'.'.$file->getClientOriginalExtension()
                        )
                        ->maxSize(2048)
                        ->nullable(),
                ),
                Select::make('additional_tag_ids')
                    ->label(__('filament.tags.fields.additional'))
                    ->options(fn (Get $get) => TagModel::whereNotNull('parent_id')
                        ->forType('articles')
                        ->when($get('category_id'), fn (Builder $q, string $id) => $q->where('id', '!=', $id))
                        ->ordered()
                        ->get()
                        ->mapWithKeys(fn (TagModel $tag): array => [$tag->id => $tag->getIndentedNameForSelect()]))
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->afterStateHydrated(function (Select $component, ?Model $record): void {
                        if ($record instanceof ArticleModel) {
                            $tagIds = $record->tags()
                                ->whereNotNull('parent_id')
                                ->pluck('id')
                                ->toArray();
                            $component->state($tagIds);
                        }
                    }),
                // What the web never asks for, after what it shares with the panel (core#655)
                ProposalReviewPanel::reviewerBlock([
                    Select::make('category_id')
                        ->label(__('filament.tags.fields.category'))
                        ->options(fn () => TagModel::roots()
                            ->forType('articles')
                            ->ordered()
                            ->pluck('name', 'id'))
                        ->required()
                        ->searchable()
                        ->preload()
                        ->afterStateHydrated(function (Select $component, ?Model $record): void {
                            if ($record instanceof ArticleModel) {
                                $categoryId = $record->tags()
                                    ->whereNull('parent_id')
                                    ->first()?->id;
                                $component->state($categoryId);
                            }
                        }),
                    Select::make('author_id')
                        ->label(__('Autor'))
                        ->relationship('author', 'display_name', self::selectableAuthors(...))
                        ->getOptionLabelFromRecordUsing(self::authorLabel(...))
                        // An id that is no uuid is refused like any other: PostgreSQL would fail on it
                        ->getSelectedRecordUsing(static fn (mixed $state, ?Model $record): ?UserModel => is_string($state) && Str::isUuid($state)
                            ? self::selectableAuthors(UserModel::query()->whereKey($state), $record)->first()
                            : null)
                        // The label falls back to the name, so the search looks there too: most proposers have no display name
                        ->searchable(['display_name', 'name'])
                        ->preload()
                        ->required()
                        // Who proposed it is kept apart (proposed_by): changing this only changes the byline
                        ->helperText(__('filament.proposals.author_hint')),
                ]),
                Toggle::make('is_published')
                    ->label(__('Publicado'))
                    ->default(false)
                    ->disabled(fn (?Model $record): bool => ! ProposalReviewPanel::mayPublishWithToggle($record))
                    ->helperText(fn (?Model $record): ?string => ProposalReviewPanel::publishLockedHint($record))
                    ->live(),
                DateTimePicker::make('published_at')
                    ->label(__('Fecha de publicación'))
                    ->native(false)
                    ->displayFormat('d/m/Y H:i')
                    ->visible(fn (Get $get): bool => $get('is_published') === true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Deactivated accounts and bots still name their articles
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->scopes('withAnyAuthor'))
            ->columns([
                ImageColumn::make('featured_image_public_id')
                    ->label(__('Imagen'))
                    ->square()
                    ->disk('images')
                    ->visibleFrom('md'),
                TextColumn::make('title')
                    ->label(__('Título'))
                    ->searchable()
                    ->sortable()
                    ->limit(50)
                    ->wrap(),
                TextColumn::make('author.display_name')
                    ->getStateUsing(fn (ArticleModel $record): ?string => self::authorName($record->author))
                    ->label(__('Autor'))
                    // By the name shown, whoever signs (authorName())
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                        UserModel::query()->withoutGlobalScopes([SoftDeletingScope::class, WithoutBots::class])
                            ->selectRaw("coalesce(nullif(trim(display_name, ?), ''), name)", [PublicName::BLANK_CHARACTERS])
                            ->whereColumn('users.id', 'articles.author_id'),
                        $direction === 'desc' ? 'desc' : 'asc',
                    ))
                    ->wrap()
                    ->visibleFrom('xl'),
                IconColumn::make('is_published')
                    ->label(__('Publicado'))
                    ->boolean(),
                ProposalReviewPanel::statusColumn()
                    ->visibleFrom('2xl'),
                ProposalReviewPanel::proposerColumn()
                    ->visibleFrom('2xl'),
                TextColumn::make('published_at')
                    ->label(__('Fecha de publicación'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->placeholder(__('Sin publicar'))
                    ->visibleFrom('sm'),
                TextColumn::make('created_at')
                    ->label(__('Creado'))
                    ->dateTime('d/m/Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_published')
                    ->label(__('Publicado')),
                ProposalReviewPanel::statusFilter(),
                SelectFilter::make('author_id')
                    ->label(__('Autor'))
                    ->relationship('author', 'display_name')
                    ->getOptionLabelFromRecordUsing(fn (UserModel $record): ?string => self::authorName($record)),
            ])
            // The whole row opens the record: «Ver detalles» shows what narrow screens hide (core#399)
            ->recordActions([
                RowDetailsAction::makeIconButton(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * The people who may sign, and whoever already signs this article even when the account is
     * deactivated or a bot, so saving anything else keeps the byline (core#1178).
     *
     * @param  Builder<UserModel>  $query
     * @return Builder<UserModel>
     */
    private static function selectableAuthors(Builder $query, ?Model $record): Builder
    {
        $current = $record instanceof ArticleModel ? $record->getOriginal('author_id') : null;

        return $query
            ->withoutGlobalScopes([SoftDeletingScope::class, WithoutBots::class])
            ->where(static fn (Builder $selectable): Builder => $selectable
                ->where(static fn (Builder $active): Builder => $active
                    ->whereNull('users.deleted_at')
                    ->whereNull('users.'.WithoutBots::COLUMN))
                ->when($current !== null, static fn (Builder $kept): Builder => $kept->orWhere('users.id', $current)));
    }

    /**
     * How the panel names whoever signs: the public name, or the account's when there is none.
     */
    public static function authorName(?UserModel $author): ?string
    {
        if (! $author instanceof UserModel) {
            return null;
        }

        return PublicName::isMissing($author->display_name) ? $author->name : $author->display_name;
    }

    private static function authorLabel(UserModel $record): string
    {
        $status = match (true) {
            $record->isBot() => 'bot_author',
            $record->anonymized_at !== null => 'anonymized_author',
            $record->trashed() => 'deactivated_author',
            default => null,
        };
        $name = (string) self::authorName($record);

        return $status === null ? $name : __("filament.proposals.{$status}", ['name' => $name]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListArticles::route('/'),
            'create' => CreateArticle::route('/create'),
            'edit' => EditArticle::route('/{record}/edit'),
        ];
    }
}
