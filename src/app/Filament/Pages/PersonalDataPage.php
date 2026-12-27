<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\PersonalData\DTOs\PersonalDataCopyDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasedDTO;
use App\Application\PersonalData\DTOs\PersonalDataFindingDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataTargetDTO;
use App\Application\PersonalData\DTOs\UnfinishedReadingDTO;
use App\Application\PersonalData\Services\PersonalDataRequestsInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataRequestRefusedException;
use App\Domain\PersonalData\Requests\PersonalDataErasureProgress;
use App\Domain\PersonalData\Requests\PersonalDataRequestAction;
use App\Domain\PersonalData\Requests\PersonalDataRequestRefusal;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Profiles\PublicName;
use App\Domain\TwoFactor\Exceptions\TwoFactorException;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Resources\UserResource;
use App\Filament\Support\ArticlesOfAnonymized;
use App\Filament\Support\IdentityProof;
use App\Filament\Support\NarrowTable;
use App\Filament\Support\PanelNavigationGroup;
use App\Filament\Support\PersonalDataSourceNames;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataRequestModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\ModuleLabels;
use App\Infrastructure\PersonalData\Requests\ErasureReply;
use App\Infrastructure\PersonalData\Requests\PersonalDataRequestLog;
use App\Infrastructure\PersonalData\SourceReadingWatch;
use Closure;
use DateTimeImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Datos personales» (core#1059): the administration answers whoever asks for their data, or wants it
 * erased, with an account or without one. An address is looked up, the page says whose it is and where
 * there is something, never what, and from there a copy is downloaded or everything is erased. Below, what
 * was done before.
 *
 * Everything goes through PersonalDataRequestsInterface, which checks the permission, impersonation and
 * the person again on every call. The address travels in the body of the requests, never in a URL: the
 * link from a user page carries the account's id only.
 *
 * @property Schema $form
 */
final class PersonalDataPage extends Page implements HasTable
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithTable;

    /** Account to look up, in the link from its page */
    public const string ACCOUNT_PARAMETER = 'cuenta';

    private const string TEXTS = 'filament.data_requests.';

    /** Looking up and previewing read, or run and roll back, everything the site keeps of somebody */
    private const int LOOKUPS_PER_MINUTE = 20;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'datos-personales';

    protected string $view = 'filament.pages.personal-data';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * The person found, as the page tells it. The address is here to be asked for again, and shown to whoever typed it.
     *
     * @var array{searched: string|null, userId: string|null, address: string|null, otherAccounts: list<string>, addressUnreadable: bool, sources: list<array{key: string, label: string, module: string|null, records: int, notice: string|null, forStaff: string|null}>, modules: array{inactive: list<string>, undeclared: list<string>, uninstalled: list<string>}}|null
     */
    #[Locked]
    public ?array $found = null;

    /**
     * What the dialog of the erasure shows, worked out when it opens.
     *
     * @var array{acceptance: string, kept: list<array{label: string, reason: string, until: string|null, atLeast: bool, review: bool, restErased: bool, forStaff: string|null}>, erased: list<string>, modules: array{inactive: list<string>, undeclared: list<string>, uninstalled: list<string>}}|null
     */
    #[Locked]
    public ?array $preview = null;

    /** What may be answered to whoever asked for the erasure just done */
    #[Locked]
    public ?string $reply = null;

    private ?PersonalDataSourceNames $sourceNames = null;

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::People->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return __(self::TEXTS.'title');
    }

    public function getTitle(): string
    {
        return __(self::TEXTS.'title');
    }

    public function getSubheading(): string
    {
        return __(self::TEXTS.'subheading');
    }

    public static function canAccess(): bool
    {
        return self::userCan(PersonalDataRequestsInterface::PERMISSION);
    }

    public function mount(): void
    {
        $this->form->fill();
        $account = request()->query(self::ACCOUNT_PARAMETER);

        if (is_string($account) && $account !== '') {
            $this->lookUp(fn (): PersonalDataTargetDTO => $this->requests()->targetOfAccount($this->actorId(), $account));
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('email')
                    ->label(__(self::TEXTS.'search.label'))
                    ->helperText(__(self::TEXTS.'search.help'))
                    // The service decides what an address is: the browser's own check refuses some that are
                    ->inputMode('email')
                    ->autocomplete(false)
                    ->maxLength(255)
                    ->required(),
            ])
            ->statePath('data');
    }

    public function search(): void
    {
        /** @var array{email: string} $data */
        $data = $this->form->getState();
        $this->lookUp(fn (): PersonalDataTargetDTO => $this->requests()->targetOfAddress($this->actorId(), $data['email']));
    }

    public function clear(): void
    {
        $this->forgetPerson();
        $this->reply = null;
        $this->form->fill();
        $this->resetTable();
    }

    /**
     * The process died looking somebody up, or making their copy (core#1093): the page itself could say
     * nothing then, so it is said the next time.
     */
    public function unfinished(Schema $schema): Schema
    {
        $unfinished = app(SourceReadingWatch::class)->lastUnfinished();

        return $schema->components($unfinished instanceof UnfinishedReadingDTO ? [
            Callout::make(__(self::TEXTS.'unfinished.heading'))
                ->description(__(self::TEXTS.'unfinished.description', [
                    'when' => app(TimezoneServiceInterface::class)->format($unfinished->at),
                    'source' => $this->sourceNames()->of($unfinished->source),
                ]))
                ->danger(),
        ] : []);
    }

    /** Who it is and where there is something */
    public function result(Schema $schema): Schema
    {
        $found = $this->found;

        if ($found === null) {
            return $schema->components([]);
        }

        return $schema->components([
            $this->whoseCallout($found),
            ...($found['otherAccounts'] === [] ? [] : [
                Callout::make(trans_choice(self::TEXTS.'others.heading', count($found['otherAccounts']), ['count' => count($found['otherAccounts'])]))
                    ->description($this->accountLinks($found['otherAccounts'], __(self::TEXTS.'others.description')))
                    ->warning(),
            ]),
            ...array_map(static fn (array $source): Callout => Callout::make(__(self::TEXTS.'review.heading', ['source' => $source['label']]))
                ->description(new HtmlString(implode('<br>', array_map(e(...), array_filter([
                    (string) __(self::TEXTS.'review.description', ['notice' => $source['notice']]),
                    $source['forStaff'] === null ? null : (string) __(self::TEXTS.'review.for_staff', ['note' => $source['forStaff']]),
                ])))))
                ->warning(), array_values(array_filter($found['sources'], static fn (array $source): bool => $source['notice'] !== null))),
            ...$this->moduleCallouts($found['modules']),
            View::make('filament.pages.personal-data.sources')->viewData([
                'with' => array_values(array_filter($found['sources'], static fn (array $source): bool => $source['records'] > 0)),
                'without' => array_column(array_filter($found['sources'], static fn (array $source): bool => $source['records'] === 0), 'label'),
            ]),
        ]);
    }

    public function exportAction(): Action
    {
        return Action::make('export')
            ->label(__(self::TEXTS.'export.label'))
            ->icon('heroicon-o-arrow-down-tray')
            ->databaseTransaction(false)
            ->visible(fn (): bool => $this->found !== null)
            ->modalHeading(__(self::TEXTS.'export.heading'))
            ->modalDescription(__(self::TEXTS.'export.description'))
            ->modalSubmitActionLabel(__(self::TEXTS.'export.label'))
            ->mountUsing(function (?Schema $schema, Action $action): void {
                $this->assertCodeCanBeAsked($action);
                $schema?->fill();
            })
            ->schema(fn (): array => $this->found === null ? [] : [
                ...$this->moduleCallouts($this->found['modules']),
                Checkbox::make('tell')
                    ->label(__(self::TEXTS.'export.tell'))
                    ->helperText(__(self::TEXTS.'export.tell_help'))
                    ->default(true)
                    ->visible($this->found['address'] !== null),
                ...$this->identityFields(),
            ])
            ->action(function (array $data, Action $action): ?StreamedResponse {
                $this->prove($data, $action);
                $copy = $this->unlessRefused(fn (): PersonalDataCopyDTO => $this->requests()->export($this->actorId(), $this->target(), ($data['tell'] ?? false) === true));

                if (! $copy instanceof PersonalDataCopyDTO) {
                    return null;
                }

                $this->resetTable();
                $this->tellCopied($copy);

                return $this->download($copy);
            });
    }

    public function eraseAction(): Action
    {
        return Action::make('erase')
            ->label(fn (): string => __(self::TEXTS.'erase.'.($this->isAccount() ? 'label_account' : 'label')))
            ->icon('heroicon-o-eye-slash')
            ->color('danger')
            ->databaseTransaction(false)
            ->visible(fn (): bool => $this->found !== null)
            ->modalHeading(fn (): string => __(self::TEXTS.'erase.'.($this->isAccount() ? 'heading_account' : 'heading')))
            ->modalDescription(fn (): string => __(self::TEXTS.'erase.'.($this->isAccount() ? 'description_account' : 'description')))
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(__(self::TEXTS.'erase.confirm'))
            ->mountUsing(function (?Schema $schema, Action $action): void {
                $this->assertCodeCanBeAsked($action);
                $this->preparePreview($action);
                $schema?->fill();
            })
            // Filament builds the list before the dialog is prepared, and what is inside the group after
            ->schema(fn (): array => $this->found === null ? [] : [
                Group::make(fn (): array => $this->previewComponents()),
                ...($this->found['userId'] === null ? [] : ArticlesOfAnonymized::fields($this->found['userId'])),
                ...$this->identityFields(),
                Checkbox::make('confirmation')
                    ->label(__(self::TEXTS.'erase.confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->action(function (array $data, Action $action): void {
                $this->prove($data, $action);
                $erased = $this->unlessRefused(fn (): PersonalDataErasedDTO => $this->requests()->erase(
                    $this->actorId(),
                    $this->target(),
                    $this->preview['acceptance'] ?? '',
                    ArticlesOfAnonymized::receiver($data),
                ));
                $this->preview = null;

                if (! $erased instanceof PersonalDataErasedDTO) {
                    return;
                }

                // The person is gone: nothing of the search is left on the page
                $this->clear();
                $this->reply = app(ErasureReply::class)->for($erased);
                $this->tellErased($erased);
            });
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->entries()->with(['actor', 'user']))
            ->defaultSort(static fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->heading(fn (): string => __(self::TEXTS.($this->found === null ? 'log.heading' : 'log.heading_person')))
            ->columns([
                TextColumn::make('action')
                    ->label(__(self::TEXTS.'log.action'))
                    ->formatStateUsing(static fn (PersonalDataRequestAction $state): string => __(self::TEXTS.'log.actions.'.$state->value))
                    // When and who, where they have no column of their own
                    ->description(static fn (PersonalDataRequestModel $record): HtmlString => NarrowTable::until('xl', [
                        self::person($record),
                        app(TimezoneServiceInterface::class)->format($record->created_at),
                        __(self::TEXTS.'log.actor') => self::accountName($record->actor),
                    ]))
                    ->wrap(),
                TextColumn::make('person')
                    ->label(__(self::TEXTS.'log.person'))
                    ->state(self::person(...))
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME])
                    ->visibleFrom('xl'),
                TextColumn::make('kept')
                    ->label(__(self::TEXTS.'log.kept'))
                    ->state($this->keptIn(...))
                    ->placeholder('—')
                    ->listWithLineBreaks()
                    ->wrap()
                    ->visibleFrom('md'),
                TextColumn::make('created_at')
                    ->label(__(self::TEXTS.'log.created_at'))
                    ->dateTime('d/m/Y H:i')
                    ->visibleFrom('xl'),
                TextColumn::make('actor_name')
                    ->label(__(self::TEXTS.'log.actor'))
                    ->state(static fn (PersonalDataRequestModel $record): string => self::accountName($record->actor))
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME])
                    ->visibleFrom('xl'),
            ])
            ->recordActions([RowDetailsAction::makeIconButton()])
            ->paginated([10, 25, 50])
            ->emptyStateIcon('heroicon-o-identification')
            ->emptyStateHeading(fn (): string => __(self::TEXTS.($this->found === null ? 'log.empty' : 'log.empty_person')));
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('core.panel.personal-data')]);
    }

    /**
     * @param  Closure(): PersonalDataTargetDTO  $locate
     */
    private function lookUp(Closure $locate): void
    {
        $this->forgetPerson();
        $this->reply = null;
        $this->resetTable();

        if (! $this->mayLookUp()) {
            return;
        }

        $this->unlessRefused(function () use ($locate): bool {
            $target = $locate();
            $findings = $this->requests()->find($this->actorId(), $target);
            $this->found = [
                'searched' => $target->searchedAddress,
                'userId' => $target->subject->userId(),
                'address' => $target->subject->email(),
                'otherAccounts' => $target->otherAccounts,
                'addressUnreadable' => $target->addressUnreadable,
                'sources' => $this->sourcesAsArray($findings->sources),
                'modules' => $this->modulesAsArray($findings->modules),
            ];

            return true;
        });
    }

    private function preparePreview(Action $action): void
    {
        $this->preview = null;

        if (! $this->mayLookUp()) {
            $action->cancel();
        }

        $this->unlessRefused(function (): bool {
            $preview = $this->requests()->previewErasure($this->actorId(), $this->target());

            if ($this->found !== null) {
                $this->found['sources'] = $this->sourcesAsArray($preview->found);
            }

            $inPart = array_map(
                static fn (PersonalDataSourceErasureDTO $source): string => $source->key,
                array_filter($preview->kept, static fn (PersonalDataSourceErasureDTO $source): bool => $source->erasure->restErased),
            );
            $this->preview = [
                'acceptance' => $preview->acceptance(),
                'kept' => array_map(static fn (PersonalDataSourceErasureDTO $source): array => [
                    'label' => $source->label,
                    'reason' => (string) $source->erasure->retentionReason,
                    'until' => $source->erasure->retainedUntil?->format('d/m/Y'),
                    'atLeast' => $source->erasure->atLeast,
                    'review' => $source->erasure->needsReview,
                    'restErased' => $source->erasure->restErased,
                    'forStaff' => $source->erasure->forStaff,
                ], $preview->kept),
                'erased' => array_map(static fn (PersonalDataFindingDTO $source): string => in_array($source->key, $inPart, true)
                    ? __(self::TEXTS.'erase.goes_in_part', ['source' => $source->label])
                    : $source->label, $preview->goes()),
                'modules' => $this->modulesAsArray($preview->modules),
            ];

            return true;
        });

        // Told why already
        if ($this->preview === null) {
            $action->cancel();
        }
    }

    /**
     * The person on the page, looked up again: one that is not the same any more is refused.
     */
    private function target(): PersonalDataTargetDTO
    {
        $found = $this->found ?? throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::PersonChanged);
        $target = $found['searched'] === null
            ? $this->requests()->targetOfAccount($this->actorId(), (string) $found['userId'])
            : $this->requests()->targetOfAddress($this->actorId(), $found['searched']);

        return $target->subject->userId() === $found['userId'] && $target->subject->email() === $found['address']
            ? $target
            : throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::PersonChanged);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T|null null when it was refused, already told
     */
    private function unlessRefused(Closure $do): mixed
    {
        try {
            return $do();
        } catch (PersonalDataRequestRefusedException $refused) {
            Notification::make()
                ->danger()
                ->persistent()
                ->title(__('personal_data.requests.refused.'.$refused->reason->value))
                ->body($refused->failedSources === [] ? null : (string) __(self::TEXTS.'failed_sources', ['sources' => $this->sourceNames()->list($refused->failedSources)]))
                ->send();

            // Whoever is on the page may not be who it says any more
            if (in_array($refused->reason, [PersonalDataRequestRefusal::PersonChanged, PersonalDataRequestRefusal::UnknownAccount], true)) {
                $this->forgetPerson();
            }

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function prove(#[\SensitiveParameter] array $data, Action $action): void
    {
        try {
            app(IdentityProof::class)->assert($data, $this);
        } catch (TwoFactorException) {
            $this->tellCodeUnavailable();
            $action->cancel();
        } finally {
            // Once checked they never go back in the page. A dialog refused before that (the box not ticked)
            // keeps what was typed, as any other, in the browser that typed it
            $index = array_key_last($this->mountedActions ?? []);

            if ($index !== null) {
                unset($this->mountedActions[$index]['data'][IdentityProof::PASSWORD], $this->mountedActions[$index]['data'][IdentityProof::CODE]);
            }
        }
    }

    /**
     * @return list<Component>
     */
    private function previewComponents(): array
    {
        return $this->preview === null ? [] : [
            View::make('filament.pages.personal-data.preview')->viewData(['preview' => $this->preview]),
            ...$this->moduleCallouts($this->preview['modules'], erasing: true),
            ...(($this->found['userId'] ?? null) !== null && $this->found['address'] === null
                ? [Callout::make(__(self::TEXTS.'erase.address_left_out'))->description(__(self::TEXTS.'erase.address_left_out_help'))->warning()]
                : []),
        ];
    }

    /**
     * None while it cannot be told whether a code is needed: the dialog does not open then.
     *
     * @return list<TextInput>
     */
    private function identityFields(): array
    {
        try {
            return app(IdentityProof::class)->fields();
        } catch (TwoFactorException) {
            return [];
        }
    }

    private function assertCodeCanBeAsked(Action $action): void
    {
        if ($this->identityFields() === []) {
            $this->tellCodeUnavailable();
            $action->cancel();
        }
    }

    private function tellCodeUnavailable(): void
    {
        Notification::make()->danger()->persistent()->title(__('personal_data.requests.refused.two_factor_unavailable'))->send();
    }

    private function mayLookUp(): bool
    {
        $key = 'personal-data-lookup:'.$this->actorId();

        if (! RateLimiter::tooManyAttempts($key, self::LOOKUPS_PER_MINUTE)) {
            RateLimiter::hit($key);

            return true;
        }

        Notification::make()->warning()->title(__('personal_data.requests.refused.too_many_attempts', ['seconds' => RateLimiter::availableIn($key)]))->send();

        return false;
    }

    private function download(PersonalDataCopyDTO $copy): StreamedResponse
    {
        $stream = $copy->stream;

        // Named by the day alone: a download folder must not tell whose it is
        return response()->streamDownload(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, __(self::TEXTS.'export.file').'-'.app(TimezoneServiceInterface::class)->today()->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip']);
    }

    /** The same the answer for the person says: never «done» while something waits to be looked into */
    private function tellErased(PersonalDataErasedDTO $erased): void
    {
        $progress = $erased->progress();
        $notes = array_filter([
            $progress === PersonalDataErasureProgress::Complete ? null : (string) __(self::TEXTS.'erase.pending_help'),
            $erased->followUpFailed ? (string) __(self::TEXTS.'erase.follow_up_failed') : null,
        ]);
        $notice = Notification::make()->title(__(self::TEXTS.'erase.told.'.$progress->value));
        ($notes === [] ? $notice->success() : $notice->body(implode(' ', $notes))->warning()->persistent())->send();
    }

    private function tellCopied(PersonalDataCopyDTO $copy): void
    {
        $notes = array_filter([
            __(self::TEXTS.'export.careful'),
            $copy->told === true ? __(self::TEXTS.'export.told') : null,
            $copy->told === false ? __(self::TEXTS.'export.not_told') : null,
            $copy->sourcesToReview === [] ? null : __(self::TEXTS.'export.to_review', ['sources' => $this->sourceNames()->list($copy->sourcesToReview)]),
            $copy->filesLeftOut === 0 ? null : trans_choice(self::TEXTS.'export.files_left_out', $copy->filesLeftOut),
        ]);
        $notice = Notification::make()->title(__(self::TEXTS.'export.done'))->body(implode(' ', $notes))->persistent();
        ($copy->told === false || $copy->sourcesToReview !== [] || $copy->filesLeftOut > 0 ? $notice->warning() : $notice->success())->send();
    }

    /**
     * @param  array{userId: string|null, address: string|null, addressUnreadable: bool, ...}  $found
     */
    private function whoseCallout(array $found): Callout
    {
        if ($found['userId'] === null) {
            return Callout::make(__(self::TEXTS.'whose.address.heading'))
                ->description(__(self::TEXTS.'whose.address.description'))
                ->info();
        }

        $kind = match (true) {
            $found['addressUnreadable'] => 'unreadable',
            $found['address'] === null => 'unverified',
            default => 'account',
        };

        return Callout::make(__(self::TEXTS.'whose.'.$kind.'.heading'))
            ->description($this->accountLinks([$found['userId']], __(self::TEXTS.'whose.'.$kind.'.description')))
            ->color($kind === 'account' ? 'info' : 'warning');
    }

    /**
     * The accounts by the name the panel shows, with a link for whoever may edit them.
     *
     * @param  list<string>  $userIds
     */
    private function accountLinks(array $userIds, string $text): HtmlString
    {
        $links = [];

        foreach (UserModel::query()->withTrashed()->whereKey($userIds)->get() as $user) {
            $name = e(PublicName::orAccountName($user->display_name, $user->name).($user->trashed() ? ' ('.__('filament.users.status.deactivated').')' : ''));
            $links[] = Auth::user()?->can('update', $user) === true
                ? '<a class="font-medium underline" href="'.e(UserResource::getUrl('edit', ['record' => $user->id])).'">'.$name.'</a>'
                : $name;
        }

        return new HtmlString(e($text).' '.__(self::TEXTS.'accounts').' '.implode(', ', $links).'.');
    }

    /**
     * @param  array{inactive: list<string>, undeclared: list<string>, uninstalled: list<string>}  $modules
     * @return list<Component>
     */
    private function moduleCallouts(array $modules, bool $erasing = false): array
    {
        $callouts = [];

        foreach ($modules as $kind => $names) {
            if ($names === []) {
                continue;
            }

            $callouts[] = Callout::make(__(self::TEXTS.'modules.'.$kind, ['modules' => implode(', ', $kind === 'uninstalled' ? $names : app(ModuleLabels::class)->of($names))]))
                ->description(__(self::TEXTS.'modules.'.$kind.($erasing ? '_erasing' : '_help')))
                ->warning();
        }

        return $callouts;
    }

    /**
     * Everything done, or what was done with the person on the page.
     *
     * @return Builder<PersonalDataRequestModel>
     */
    private function entries(): Builder
    {
        $found = $this->found;

        return match (true) {
            $found === null => PersonalDataRequestModel::query(),
            $found['userId'] !== null => app(PersonalDataRequestLog::class)->about(PersonalDataSubject::forAccount($found['userId'], $found['address'])),
            default => app(PersonalDataRequestLog::class)->about(PersonalDataSubject::forEmail((string) $found['address'])),
        };
    }

    /** Whose data it was, without the address: the log does not have it */
    private static function person(PersonalDataRequestModel $entry): string
    {
        return $entry->user_id === null
            ? __(self::TEXTS.'log.address', ['mark' => substr((string) $entry->address_mark, 0, 8)])
            : self::accountName($entry->user);
    }

    private static function accountName(?UserModel $account): string
    {
        return match (true) {
            ! $account instanceof UserModel => __(self::TEXTS.'log.gone'),
            $account->anonymized_at !== null => __(self::TEXTS.'log.anonymized'),
            default => PublicName::orAccountName($account->display_name, $account->name),
        };
    }

    /**
     * What was kept and what was not reached, a line each.
     *
     * @return list<string>
     */
    private function keptIn(PersonalDataRequestModel $entry): array
    {
        $lines = [];

        foreach ($entry->kept as $kept) {
            $lines[] = __(self::TEXTS.'log.'.match (true) {
                $kept['rest_erased'] ?? false => 'kept_part_review',
                $kept['review'] => 'kept_review',
                $kept['until'] === null => 'kept_no_end',
                $kept['at_least'] ?? false => 'kept_at_least_until',
                default => 'kept_until',
            }, [
                'source' => $this->sourceNames()->of($kept['source']),
                'day' => $kept['until'] === null ? '' : (new DateTimeImmutable($kept['until']))->format('d/m/Y'),
            ]);
        }

        $modules = $entry->modules_left_out;
        $names = [...app(ModuleLabels::class)->of([...$modules['inactive'], ...$modules['undeclared']]), ...$modules['uninstalled']];

        if ($names !== []) {
            $lines[] = __(self::TEXTS.'log.modules', ['modules' => implode(', ', $names)]);
        }

        if ($entry->files_left_out > 0) {
            $lines[] = trans_choice(self::TEXTS.'log.files', $entry->files_left_out);
        }

        return $lines;
    }

    /** Asked for once, for every row of the log too */
    private function sourceNames(): PersonalDataSourceNames
    {
        return $this->sourceNames ??= app(PersonalDataSourceNames::class);
    }

    /**
     * @return array{inactive: list<string>, undeclared: list<string>, uninstalled: list<string>}
     */
    private function modulesAsArray(ModulesLeftOutDTO $modules): array
    {
        return ['inactive' => $modules->inactive, 'undeclared' => $modules->undeclared, 'uninstalled' => $modules->uninstalled];
    }

    /**
     * @param  list<PersonalDataFindingDTO>  $sources
     * @return list<array{key: string, label: string, module: string|null, records: int, notice: string|null, forStaff: string|null}>
     */
    private function sourcesAsArray(array $sources): array
    {
        return array_map(static fn (PersonalDataFindingDTO $source): array => [
            'key' => $source->key,
            'label' => $source->label,
            'module' => $source->module,
            'records' => $source->records,
            'notice' => $source->notice,
            'forStaff' => $source->forStaff,
        ], $sources);
    }

    private function forgetPerson(): void
    {
        $this->found = null;
        $this->preview = null;
    }

    private function isAccount(): bool
    {
        return ($this->found['userId'] ?? null) !== null;
    }

    private function requests(): PersonalDataRequestsInterface
    {
        return app(PersonalDataRequestsInterface::class);
    }

    private function actorId(): string
    {
        return (string) Auth::id();
    }
}
