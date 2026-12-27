<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\AccountDeletion\DTOs\DeactivatedAccountsWaitingDTO;
use App\Application\AccountDeletion\Services\DeactivatedAccountsInterface;
use App\Application\Authorization\Services\MembersRegisterMemoryInterface;
use App\Application\PersonalData\DTOs\DataExportFailuresDTO;
use App\Application\PersonalData\Services\DataExportsInterface;
use App\Application\Privacy\Services\RetentionPolicySettingsInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Enums\RetentionUnit;
use App\Domain\Privacy\Exceptions\InvalidRetentionSettingException;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionSetting;
use App\Domain\Profiles\PublicName;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Support\NarrowTable;
use App\Filament\Support\PersonalDataSourceNames;
use App\Infrastructure\Persistence\Eloquent\Models\PrivacyRetentionChangeModel;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

/**
 * «Privacidad» (core#1056): the retention periods of the privacy policy, read by modules and the
 * core through RetentionPolicyInterface. Admin only (`privacy.manage` is in
 * AdminOnlyPermissionRule::CORE_KEYS), since switching a period off keeps personal data without a
 * limit. Switching one off, or shortening one so that data kept today is erased, asks for a box ticked (checked again on the server) and leaves a
 * warning on the page while it stays off; every change is listed below the form.
 *
 * Only the save action saves (no public method the browser could call with the box skipped), and
 * only the periods the person changed from what the page loaded, each refused when somebody else
 * changed it meanwhile: a page opened earlier never undoes another change. Saving is a write: a
 * read-only impersonation refuses it (RefuseChangesWhileOnlyLooking), since it is never marked as
 * reading. When the stored periods cannot be read, the page says so and saves
 * nothing: never over a value it could not read.
 *
 * It also tells which personal data sources keep people from getting a copy of their data (core#1058), and that
 * the members register is not there and nobody leaves for lack of use meanwhile (core#1260).
 *
 * @property Schema $form
 */
final class PrivacySettings extends Page implements HasForms, HasTable
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;
    use InteractsWithTable;

    public const string PERMISSION = 'privacy.manage';

    /** The notice that the members register is not there, which holds its action (core#1260) */
    public const string MEMBERS_REGISTER_KEY = 'membersRegister';

    private const string RETIRE_REGISTER = 'retireMembersRegister';

    private const string DISABLE = 'disable';

    private const string SHORTEN = 'shorten';

    private const string BOTH = 'both';

    private const string REACTIVATE = 'reactivate';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 80;

    protected static ?string $slug = 'privacidad';

    protected string $view = 'filament.pages.settings.privacy-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The stored periods could not be read: nothing is shown nor saved */
    #[Locked]
    public bool $unreadable = false;

    /** @var list<string> the periods switched off as stored, by RetentionPeriodKey value */
    #[Locked]
    public array $disabledPeriods = [];

    /**
     * The periods as read when the page loaded them: only what the person changed from these is
     * saved, and only while the store still holds them.
     *
     * @var array<string, array{amount: int, enabled: bool}>
     */
    #[Locked]
    public array $loaded = [];

    /** Asked once per request */
    private ?DeactivatedAccountsWaitingDTO $deactivatedWaiting = null;

    public static function getNavigationLabel(): string
    {
        return __('filament.privacy_settings.navigation');
    }

    public function getTitle(): string
    {
        return __('filament.privacy_settings.title');
    }

    public function getSubheading(): string
    {
        return __('filament.privacy_settings.intro');
    }

    public static function canAccess(): bool
    {
        return self::userCan(self::PERMISSION);
    }

    public function mount(RetentionPolicySettingsInterface $settings): void
    {
        $this->load($settings);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Callout::make(__('filament.privacy_settings.unreadable.heading'))
                    ->description(__('filament.privacy_settings.unreadable.description'))
                    ->danger()
                    ->visible(fn (): bool => $this->unreadable),
                Callout::make(__('filament.privacy_settings.disabled_warning.heading'))
                    ->description(fn (): string => __('filament.privacy_settings.disabled_warning.description', [
                        'periods' => $this->labels($this->disabledPeriods),
                    ]))
                    ->warning()
                    ->visible(fn (): bool => ! $this->unreadable && $this->disabledPeriods !== []),
                Callout::make(__('filament.privacy_settings.members_register.heading'))
                    ->key(self::MEMBERS_REGISTER_KEY)
                    ->description(__('filament.privacy_settings.members_register.description'))
                    ->warning()
                    ->actions([$this->retireMembersRegister()])
                    // Also while its dialog is open: with the register back meanwhile, confirming has to say so
                    ->visible(fn (): bool => $this->waitsForTheMembersRegister() || $this->isRetiringTheMembersRegister()),
                Callout::make(__('filament.privacy_settings.export_failures.heading'))
                    ->description(fn (): string => $this->exportFailures() ?? '')
                    ->danger()
                    ->visible(fn (): bool => $this->exportFailures() !== null),
                Callout::make(__('filament.privacy_settings.deactivated_waiting.heading'))
                    ->description(fn (): string => $this->whyDeactivatedWait())
                    ->warning()
                    ->visible(fn (): bool => $this->deactivatedWaiting()->accounts > 0),
                ...array_map($this->periodSection(...), RetentionPeriodKey::cases()),
            ])
            ->statePath('data');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(PrivacyRetentionChangeModel::query()->with('actor'))
            ->defaultSort(static fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->heading(__('filament.privacy_settings.history.heading'))
            ->columns([
                TextColumn::make('period')
                    ->label(__('filament.privacy_settings.history.period'))
                    ->formatStateUsing(static fn (string $state): string => self::label($state))
                    // When and who, where they have no column of their own (core#1238)
                    ->description(static fn (PrivacyRetentionChangeModel $record): HtmlString => new HtmlString(e(self::change($record)).NarrowTable::until('xl', [
                        app(TimezoneServiceInterface::class)->format($record->created_at, 'd/m/Y H:i'),
                        __('filament.privacy_settings.history.actor') => self::actorName($record) ?? '—',
                    ])->toHtml()))
                    ->wrap(),
                TextColumn::make('created_at')
                    ->label(__('filament.privacy_settings.history.created_at'))
                    ->dateTime('d/m/Y H:i')
                    // The cluster's own menu sits beside the page from md: with the sidebar open
                    // only the period fits until xl (320 px at 1024)
                    ->visibleFrom('xl'),
                TextColumn::make('actor_name')
                    ->label(__('filament.privacy_settings.history.actor'))
                    ->state(self::actorName(...))
                    ->placeholder('—')
                    ->wrap()
                    ->extraAttributes(['class' => NarrowTable::NAME])
                    ->visibleFrom('xl'),
            ])
            ->recordActions([RowDetailsAction::makeIconButton()])
            ->paginated([10, 25, 50])
            ->emptyStateHeading(__('filament.privacy_settings.history.empty'));
    }

    public function saveAction(): Action
    {
        return Action::make('save')
            ->label(__('common.save'))
            ->hidden(fn (): bool => $this->unreadable)
            // Only what cannot be undone asks first; otherwise it saves at once
            ->modalHidden(fn (): bool => $this->risk() === null)
            ->modalHeading(fn (): string => __('filament.privacy_settings.risk.'.$this->riskWording().'.heading'))
            ->modalDescription(fn (): string => $this->riskDescription())
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(fn (): string => __('filament.privacy_settings.risk.'.$this->riskWording().'.submit'))
            // Red in the dialog only: the page's own button keeps its colour
            ->modalSubmitAction(static fn (Action $action): Action => $action->color('danger'))
            ->schema(fn (): array => $this->risk() === null ? [] : [
                ...$this->formerMembersWarning(),
                Checkbox::make('confirmation')
                    ->label(__('filament.privacy_settings.risk.'.$this->risk().'.confirmation'))
                    ->accepted()
                    ->required(),
            ])
            // The acceptance comes only from the box above, validated as accepted
            ->action(function (array $data): void {
                $this->persist(($data['confirmation'] ?? false) === true);
            });
    }

    /** Nobody leaves for lack of use until it is back, or until the administration says there is none any more */
    private function waitsForTheMembersRegister(): bool
    {
        return ! $this->unreadable
            && ! in_array(RetentionPeriodKey::AccountInactivity->value, $this->disabledPeriods, true)
            && app(MembersRegisterMemoryInterface::class)->isMissing();
    }

    private function isRetiringTheMembersRegister(): bool
    {
        return in_array(self::RETIRE_REGISTER, array_column($this->mountedActions ?? [], 'name'), true);
    }

    private function retireMembersRegister(): Action
    {
        $texts = 'filament.privacy_settings.members_register.';

        return Action::make(self::RETIRE_REGISTER)
            ->label(__($texts.'retire'))
            ->color('warning')
            ->modalHeading(__($texts.'dialog_heading'))
            ->modalDescription(__($texts.'dialog'))
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(__($texts.'submit'))
            ->modalSubmitAction(static fn (Action $action): Action => $action->color('danger'))
            ->schema([
                Checkbox::make('confirmation')
                    ->label(__($texts.'confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->action(static function () use ($texts): void {
                abort_unless(self::canAccess(), 403);

                $retired = app(MembersRegisterMemoryInterface::class)->retire((string) Auth::id());

                ($retired
                    ? Notification::make()->title(__($texts.'retired'))->body(__($texts.'retired_body'))->success()
                    : Notification::make()->title(__($texts.'back'))->info()
                )->send();
            });
    }

    /**
     * Never a public method: Livewire would let the browser call it with `true` and skip the box.
     * The permission is checked again here, and the acceptance again by the service.
     */
    private function persist(bool $riskAccepted): void
    {
        abort_unless(self::canAccess(), 403);

        $service = app(RetentionPolicySettingsInterface::class);

        if ($this->unreadable) {
            $this->notifyUnreadable();

            return;
        }

        if ($this->predatesAPeriod()) {
            $this->load($service);
            Notification::make()
                ->title(__('filament.privacy_settings.outdated'))
                ->warning()
                ->send();

            return;
        }

        // The changes the dialog told, never the form's own state; the form only validates what was typed
        $this->form->validate();
        $settings = $this->changes();
        $expected = [];
        foreach (array_keys($settings) as $period) {
            $expected[$period] = $this->loadedSetting($period);
        }

        if ($settings === []) {
            Notification::make()
                ->title(__('filament.privacy_settings.nothing_to_save'))
                ->info()
                ->send();

            return;
        }

        try {
            $service->save($settings, (string) Auth::id(), $riskAccepted, $expected);
        } catch (InvalidRetentionSettingException $exception) {
            $period = self::label($exception->period->value ?? '');
            $notification = Notification::make();
            match ($exception->reason) {
                'not_accepted' => $notification->title(__('filament.privacy_settings.not_accepted'))->warning(),
                'changed_meanwhile' => $notification->title(__('filament.privacy_settings.changed_meanwhile', ['period' => $period]))->warning(),
                default => $notification->title(__('filament.privacy_settings.refused', ['period' => $period]))->danger(),
            };
            $notification->send();

            if ($exception->reason === 'changed_meanwhile') {
                // Shows what is stored now, so the person decides again from it
                $this->load($service);
            }

            return;
        } catch (RetentionPolicyUnavailableException) {
            $this->unreadable = true;
            $this->notifyUnreadable();

            return;
        }

        $this->load($service);

        Notification::make()
            ->title(__('filament.privacy_settings.saved'))
            ->body(__('filament.privacy_settings.saved_body'))
            ->success()
            ->send();
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('core.panel.privacy')]);
    }

    private function load(RetentionPolicySettingsInterface $settings): void
    {
        $this->deactivatedWaiting = null;

        try {
            $current = $settings->current();
        } catch (RetentionPolicyUnavailableException) {
            $this->unreadable = true;
            $this->disabledPeriods = [];
            $this->loaded = [];

            return;
        }

        $this->unreadable = false;
        $this->disabledPeriods = [];
        $this->loaded = [];
        $state = [];
        foreach (RetentionPeriodKey::cases() as $key) {
            $setting = $current[$key->value];
            $this->loaded[$key->value] = ['amount' => $setting->amount, 'enabled' => $setting->enabled];
            $state[$key->value.'_amount'] = $setting->amount;
            if ($key->canBeDisabled()) {
                $state[$key->value.'_enabled'] = $setting->enabled;
            }
            if (! $setting->enabled) {
                $this->disabledPeriods[] = $key->value;
            }
        }

        $this->form->fill($state);
    }

    private function periodSection(RetentionPeriodKey $key): Component
    {
        $fields = [];

        if ($key->canBeDisabled()) {
            $fields[] = Toggle::make($key->value.'_enabled')
                ->label(__('filament.privacy_settings.fields.enabled'))
                ->helperText(__('filament.privacy_settings.fields.enabled_help'))
                ->live();
        }

        $fields[] = TextInput::make($key->value.'_amount')
            ->label(__('filament.privacy_settings.fields.amount'))
            ->helperText(__('filament.privacy_settings.fields.bounds', [
                'default' => self::amount($key->unit(), $key->defaultAmount()),
                'minimum' => self::amount($key->unit(), $key->minimum()),
                'maximum' => self::amount($key->unit(), $key->maximum()),
            ]))
            ->suffix(__('filament.privacy_settings.units_suffix.'.$key->unit()->value))
            ->integer()
            ->minValue($key->minimum())
            ->maxValue($key->maximum())
            ->required()
            // While switched off its amount waits, unchanged, for the period to come back
            ->disabled(static fn (Get $get): bool => $key->canBeDisabled() && $get($key->value.'_enabled') === false)
            ->maxWidth('xs');

        return Section::make(self::label($key->value))
            ->description(__('filament.privacy_settings.periods.'.$key->value.'.description'))
            ->schema($fields)
            ->visible(fn (): bool => ! $this->unreadable);
    }

    /**
     * Whether the page was opened before the version that brings one of the periods: it read nothing of it,
     * so what is typed there cannot be compared with anything (core#1194).
     */
    private function predatesAPeriod(): bool
    {
        return array_diff(array_column(RetentionPeriodKey::cases(), 'value'), array_keys($this->loaded)) !== [];
    }

    /**
     * The periods the person changed from what the page loaded, with their new value. The one answer to
     * what the form asks for: the dialog tells it and saving sends it, so nothing is ever saved that the
     * dialog did not say. A period nobody touched is not in it, so it is never switched back on or
     * overwritten; one whose value cannot be saved is not either (its error is told first). Nothing at all
     * in a page that predates a period, which is loaded again instead of saved.
     *
     * @return array<string, RetentionSetting>
     */
    private function changes(): array
    {
        if ($this->predatesAPeriod()) {
            return [];
        }

        $changes = [];
        foreach (RetentionPeriodKey::cases() as $key) {
            $loaded = $this->loadedSetting($key->value);
            $entered = $this->enteredSetting($key);

            if ($entered instanceof RetentionSetting && $entered->effectiveAmount() !== $loaded->effectiveAmount()) {
                $changes[$key->value] = $entered;
            }
        }

        return $changes;
    }

    /**
     * Copies of «Descargar mis datos» that could not be prepared lately (core#1058): which sources fail,
     * never whose copies they were. Null when none did.
     */
    private function exportFailures(): ?string
    {
        $failures = app(DataExportsInterface::class)->recentFailures();

        if (! $failures instanceof DataExportFailuresDTO) {
            return null;
        }

        $when = app(TimezoneServiceInterface::class)->format($failures->lastAt);

        $texts = 'filament.privacy_settings.export_failures.';
        $names = app(PersonalDataSourceNames::class);
        $stopped = $names->list($failures->stoppedAt);

        return match (true) {
            $failures->sources !== [] => implode(' ', array_filter([
                __($texts.'sources', ['when' => $when, 'sources' => $names->list($failures->sources)]),
                $stopped === '' ? null : __($texts.'also_stopped', ['sources' => $stopped]),
            ])),
            $stopped !== '' => __($texts.'stopped', ['when' => $when, 'sources' => $stopped]),
            default => __($texts.'no_source', ['when' => $when]),
        };
    }

    private function whyDeactivatedWait(): string
    {
        $waiting = $this->deactivatedWaiting();

        return implode(' ', [
            trans_choice('filament.privacy_settings.deactivated_waiting.accounts', $waiting->accounts),
            __('filament.privacy_settings.deactivated_waiting.'.($waiting->mailPaused ? 'paused' : 'not_arriving'), ['days' => AccountDeletionRules::BOUNCED_NOTICE_AGAIN_AFTER_DAYS]),
        ]);
    }

    /** Deactivated accounts that stay because no notice about them arrives (core#1265) */
    private function deactivatedWaiting(): DeactivatedAccountsWaitingDTO
    {
        return $this->deactivatedWaiting ??= app(DeactivatedAccountsInterface::class)->waitingForANotice();
    }

    /**
     * The periods on as stored that the form now switches off.
     *
     * @return list<string>
     */
    private function periodsBeingSwitchedOff(): array
    {
        return array_keys(array_filter($this->changes(), static fn (RetentionSetting $new): bool => ! $new->enabled));
    }

    /**
     * The periods the form now shortens so that data kept today is lost, switched back on included.
     *
     * @return array<string, RetentionSetting> the new value of each
     */
    private function periodsBeingShortened(): array
    {
        return array_filter(
            $this->changes(),
            fn (RetentionSetting $new, string $value): bool => RetentionPeriodKey::from($value)->shorteningErases() && $new->isShorterThan($this->loadedSetting($value)),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** What the page read of a period when it loaded it */
    private function loadedSetting(string $period): RetentionSetting
    {
        return new RetentionSetting($this->loaded[$period]['amount'], $this->loaded[$period]['enabled']);
    }

    /** What the form holds of a period; null when it could not be saved */
    private function enteredSetting(RetentionPeriodKey $key): ?RetentionSetting
    {
        // While off its amount waits, unchanged, for the period to come back
        if (! $this->isEnteredOn($key)) {
            return new RetentionSetting($this->loaded[$key->value]['amount'], false);
        }

        $amount = filter_var($this->data[$key->value.'_amount'] ?? null, FILTER_VALIDATE_INT);

        return is_int($amount) && $key->allows($amount) ? new RetentionSetting($amount, true) : null;
    }

    /**
     * The switch, read from what the browser holds and never from the form's own state, which gives a
     * missing switch as off: a page opened before the version that brought it does not have it
     * (core#1236), and then nobody touched that period.
     */
    private function isEnteredOn(RetentionPeriodKey $key): bool
    {
        if (! $key->canBeDisabled()) {
            return true;
        }

        $switch = $this->data[$key->value.'_enabled'] ?? null;

        return is_bool($switch) ? $switch : $this->loaded[$key->value]['enabled'];
    }

    /**
     * What saving the form would do that cannot be undone. Null also while a value cannot be saved: its
     * error is told first, and nobody accepts anything for a save that will be refused.
     *
     * @return self::DISABLE|self::SHORTEN|self::BOTH|null
     */
    private function risk(): ?string
    {
        foreach (array_keys($this->loaded) as $value) {
            if (! $this->enteredSetting(RetentionPeriodKey::from($value)) instanceof RetentionSetting) {
                return null;
            }
        }

        $disables = $this->periodsBeingSwitchedOff() !== [];
        $shortens = $this->periodsBeingShortened() !== [];

        return match (true) {
            $disables && $shortens => self::BOTH,
            $disables => self::DISABLE,
            $shortens => self::SHORTEN,
            default => null,
        };
    }

    /**
     * Which title and button the dialog has. A period switched back on erases like a shorter one, so
     * what is accepted is the same, but nobody is shortening anything (core#1247).
     *
     * @return self::DISABLE|self::SHORTEN|self::BOTH|self::REACTIVATE
     */
    private function riskWording(): string
    {
        $risk = $this->risk() ?? self::SHORTEN;
        $shortened = array_keys($this->periodsBeingShortened());
        $backOn = array_filter($shortened, fn (string $value): bool => ! $this->loaded[$value]['enabled']);

        return match (true) {
            $risk !== self::SHORTEN || $backOn === [] => $risk,
            count($backOn) === count($shortened) => self::REACTIVATE,
            default => self::BOTH,
        };
    }

    private function riskDescription(): string
    {
        $sentences = [];

        if ($this->periodsBeingSwitchedOff() !== []) {
            $sentences[] = __('filament.privacy_settings.risk.disable.description', ['periods' => $this->labels($this->periodsBeingSwitchedOff())]);
        }

        $shortened = [];
        foreach ($this->periodsBeingShortened() as $value => $new) {
            $unit = RetentionPeriodKey::from($value)->unit();
            $shortened[] = __('filament.privacy_settings.risk.shorten.change', [
                'period' => self::label($value),
                'previous' => $this->loaded[$value]['enabled'] ? self::amount($unit, $this->loaded[$value]['amount']) : __('filament.privacy_settings.risk.shorten.no_limit'),
                'new' => self::amount($unit, $new->amount),
            ]);
        }

        if ($shortened !== []) {
            $sentences[] = __('filament.privacy_settings.risk.shorten.description', ['changes' => implode(', ', $shortened)]);
        }

        return implode(' ', $sentences);
    }

    /**
     * What only the former members' period needs to say (core#1236): it keeps the names of people who
     * left, which the association must be able to justify, and an older members module does not
     * understand it; switched back on, it empties at once whatever was waiting. All three say that
     * modules follow it for more than the members' records, without naming any (core#1340).
     *
     * @return list<Component>
     */
    private function formerMembersWarning(): array
    {
        $period = RetentionPeriodKey::FormerMembers;

        if (in_array($period->value, $this->periodsBeingSwitchedOff(), true)) {
            return [
                Callout::make(__('filament.privacy_settings.risk.former_members.off.heading'))
                    ->description(__('filament.privacy_settings.risk.former_members.off.description'))
                    ->warning(),
            ];
        }

        $new = $this->periodsBeingShortened()[$period->value] ?? null;

        if ($new instanceof RetentionSetting && ! $this->loaded[$period->value]['enabled']) {
            return [
                Callout::make(__('filament.privacy_settings.risk.former_members.back_on.heading'))
                    ->description(__('filament.privacy_settings.risk.former_members.back_on.description', ['amount' => self::amount($period->unit(), $new->amount)]))
                    ->danger(),
            ];
        }

        return $new instanceof RetentionSetting ? [
            Callout::make(__('filament.privacy_settings.risk.former_members.shorter.heading'))
                ->description(__('filament.privacy_settings.risk.former_members.shorter.description'))
                ->warning(),
        ] : [];
    }

    private function notifyUnreadable(): void
    {
        Notification::make()
            ->title(__('filament.privacy_settings.unreadable.heading'))
            ->body(__('filament.privacy_settings.unreadable.description'))
            ->danger()
            ->send();
    }

    private static function label(string $period): string
    {
        return RetentionPeriodKey::tryFrom($period) instanceof RetentionPeriodKey
            ? __('filament.privacy_settings.periods.'.$period.'.label')
            : $period;
    }

    /**
     * @param  list<string>  $periods
     */
    private function labels(array $periods): string
    {
        return implode(', ', array_map(static fn (string $period): string => '"'.self::label($period).'"', $periods));
    }

    private static function actorName(PrivacyRetentionChangeModel $record): ?string
    {
        return $record->actor === null ? null : PublicName::orAccountName($record->actor->display_name, $record->actor->name);
    }

    private static function change(PrivacyRetentionChangeModel $record): string
    {
        $unit = RetentionPeriodKey::tryFrom($record->period)?->unit() ?? RetentionUnit::Days;

        return __('filament.privacy_settings.history.change', [
            'previous' => $record->previous_amount === null ? __('filament.privacy_settings.disabled') : self::amount($unit, $record->previous_amount),
            'new' => $record->new_amount === null ? __('filament.privacy_settings.disabled') : self::amount($unit, $record->new_amount),
        ]);
    }

    private static function amount(RetentionUnit $unit, int $amount): string
    {
        return trans_choice('filament.privacy_settings.units.'.$unit->value, $amount, ['count' => $amount]);
    }
}
