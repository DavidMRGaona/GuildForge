<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Services\LegalPageService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

/**
 * Covering a personal datum in the old versions of the legal pages (core#1286): the person looks for it, sees every
 * place that says it and marks which ones go. Nothing is marked beforehand and nothing else changes. It is not undone.
 *
 * What is confirmed is what was shown: the places found, with their fingerprints, travel in locked state, and so do the
 * marks the summary was drawn with. Another datum or other marks need another look.
 *
 * @property Schema $form
 */
final class LegalDatumCovering extends Page
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;

    public const string PERMISSION = 'privacy.manage';

    private const string TEXTS = 'filament.pages.legal.history.redaction.';

    /** What a list may weigh in the browser's requests: Livewire refuses one of more than 1 MB */
    private const int MAX_STATE_BYTES = 700_000;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-eye-slash';

    protected static ?string $slug = 'paginas-legales/historial/tapar-dato';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.settings.legal-datum-covering';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * What the last search found, as it is drawn, for the datum it was made with.
     *
     * @var array{datum: string, groups: array<string, array{page: string, kind: string, before: string, match: string, after: string, link_text: ?string, as_written: ?string, only_in: ?string, latest: bool, coverable: bool, count: int, dates: list<string>, places: array<string, list<string>>}>, in_editor: list<string>, policy_texts: array<string, bool>, policy_assembled: bool}|null
     */
    #[Locked]
    public ?array $found = null;

    /** @var array<int|string, mixed> ids of the groups the person marked */
    public array $marked = [];

    /** @var list<string> the marks the summary on the screen was drawn with */
    #[Locked]
    public array $summarised = [];

    /** The box, as the browser sends it: only `true` is a yes */
    public mixed $confirmed = false;

    public function getTitle(): string
    {
        return __(self::TEXTS.'heading');
    }

    public function getSubheading(): string
    {
        return __(self::TEXTS.'description', ['mark' => LegalDatumRedaction::MARK]);
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            LegalPagesSettings::getUrl() => __('filament.pages.legal.title'),
            LegalPageHistory::getUrl() => __('filament.pages.legal.history.title'),
            self::getUrl() => __(self::TEXTS.'heading'),
        ];
    }

    public static function canAccess(): bool
    {
        return self::userCan(self::PERMISSION) && self::userCan(LegalPageHistory::PERMISSION);
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('datum')
                    ->label(__(self::TEXTS.'datum'))
                    ->helperText(__(self::TEXTS.'datum_help'))
                    ->autocomplete(false)
                    ->required()
                    ->minLength(LegalDatumRedaction::MIN_LENGTH)
                    ->maxLength(LegalDatumRedaction::MAX_LENGTH)
                    // The list goes as soon as it is not of what is typed
                    ->live(debounce: 400),
            ])
            ->statePath('data');
    }

    public function updatedData(): void
    {
        if ($this->found !== null && $this->typed() !== $this->found['datum']) {
            $this->forget();
        }
    }

    public function updatedMarked(): void
    {
        $this->confirmed = false;
        $this->resetErrorBag('confirmed');
    }

    public function search(): void
    {
        $this->forget();
        $this->form->getState();

        try {
            $this->lookFor($this->typed());
        } catch (LegalRedactionRefusedException $exception) {
            $this->refuse($exception, 'not_searched');
        }
    }

    public function cover(): void
    {
        $this->resetErrorBag();
        $marked = $this->marked();

        try {
            if ($this->found === null) {
                // Another datum has already forgotten the list
                throw LegalRedactionRefusedException::because(LegalRedactionRefusal::Changed);
            }

            if ($marked === []) {
                throw LegalRedactionRefusedException::because(LegalRedactionRefusal::NothingMarked);
            }

            if ($marked !== $this->summarised) {
                // Marked since the summary on the screen was drawn: it is drawn again and asks for the box again
                $this->confirmed = false;
                $this->addError('confirmed', __(self::TEXTS.'confirmation_again'));

                return;
            }

            if ($this->confirmed !== true) {
                $this->addError('confirmed', __(self::TEXTS.'confirmation_required'));

                return;
            }

            $chosen = [];

            foreach ($marked as $id) {
                $chosen = array_merge_recursive($chosen, $this->found['groups'][$id]['places']);
            }

            $datum = $this->found['datum'];
            $result = app(LegalVersionRedactionInterface::class)->cover((string) Auth::id(), $datum, $chosen);
        } catch (LegalRedactionRefusedException $exception) {
            if ($exception->reason === LegalRedactionRefusal::Changed) {
                $this->forget();
            }

            $this->refuse($exception, 'not_covered');

            return;
        }

        $this->forget();

        try {
            // What is left has moved: it is looked for again, with nothing marked
            $this->lookFor($datum);
            $left = trans_choice(self::TEXTS.'left', $this->placesLeft(), ['count' => $this->placesLeft()]);
        } catch (LegalRedactionRefusedException) {
            $left = (string) __(self::TEXTS.'left_unknown');
        }

        Notification::make()
            ->success()
            ->title(trans_choice(self::TEXTS.'covered', $result->places, ['count' => $result->places, 'versions' => trans_choice(self::TEXTS.'versions', $result->versions, ['count' => $result->versions])]))
            ->body(implode(' ', array_filter([$left, $this->stillInNow(), ...$this->policyTexts(), (string) __(self::TEXTS.'look_again')])))
            ->persistent()
            ->send();
    }

    public function rendering(): void
    {
        $this->summarised = $this->marked();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $groups = $this->found['groups'] ?? [];
        $pages = [];

        foreach ($groups as $id => $group) {
            $pages[$group['page']][match (true) {
                $group['latest'] => 'latest',
                $group['coverable'] => 'coverable',
                default => 'unsafe',
            }][$id] = $group;
        }

        $chosen = array_intersect_key($groups, array_flip($this->marked()));

        return [
            'pages' => $pages,
            'pageNames' => array_map(self::pageName(...), array_combine(array_keys(LegalPageService::LEGAL_PAGES), array_keys(LegalPageService::LEGAL_PAGES))),
            'policyTexts' => $this->policyTexts(),
            'policy' => PrivacyPolicyKeys::SLUG,
            'chosenPlaces' => array_sum(array_column($chosen, 'count')),
            'chosenVersions' => count(array_merge(...array_column($chosen, 'places'))),
        ];
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([
            Action::make('backToHistory')
                ->label(__(self::TEXTS.'back'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(LegalPageHistory::getUrl()),
            $this->knowledgeGuideAction('core.panel.legal-pages'),
        ]);
    }

    private function lookFor(#[\SensitiveParameter] string $datum): void
    {
        $search = app(LegalVersionRedactionInterface::class)->search((string) Auth::id(), $datum);
        $zone = app(TimezoneServiceInterface::class);
        $groups = [];

        foreach ($search->groups as $group) {
            $groups[$group->id] = [
                'page' => $group->page,
                'kind' => $group->kind->value,
                'before' => $group->before,
                'match' => $group->match,
                'after' => $group->after,
                'link_text' => $group->linkText,
                'as_written' => $group->asWritten,
                'only_in' => $group->onlyIn,
                'latest' => $group->latest,
                'coverable' => $group->canBeCovered(),
                'count' => $group->places(),
                'dates' => array_values(array_map(static fn (array $version): string => $zone->format($version['at'], 'd/m/Y H:i'), $group->versions)),
                'places' => $group->canBeCovered() ? array_map(static fn (array $version): array => $version['places'], $group->versions) : [],
            ];
        }

        $found = ['datum' => $datum, 'groups' => $groups, 'in_editor' => $search->inEditor, 'policy_texts' => $search->policyTexts, 'policy_assembled' => $search->policyIsAssembled];

        // It travels as text inside another text, so its quotes weigh twice
        if (strlen(json_encode(json_encode($found, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR)) > self::MAX_STATE_BYTES) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::TooManyPlaces);
        }

        $this->found = $found;
    }

    private function forget(): void
    {
        $this->found = null;
        $this->marked = [];
        $this->confirmed = false;
    }

    private function typed(): string
    {
        $datum = $this->data['datum'] ?? null;

        return is_string($datum) ? $datum : '';
    }

    /**
     * The marks that are groups found and can be covered: anything else a browser sends is nothing.
     *
     * @return list<string>
     */
    private function marked(): array
    {
        $coverable = array_filter($this->found['groups'] ?? [], static fn (array $group): bool => $group['coverable']);

        return array_values(array_filter(array_map(strval(...), array_keys($coverable)), fn (string $id): bool => in_array($id, $this->marked, true)));
    }

    private function placesLeft(): int
    {
        return array_sum(array_column(array_filter($this->found['groups'] ?? [], static fn (array $group): bool => ! $group['latest']), 'count'));
    }

    /**
     * Where the datum is still published or waiting in the editor, which only the editor changes.
     */
    private function stillInNow(): ?string
    {
        $latest = array_column(array_filter($this->found['groups'] ?? [], static fn (array $group): bool => $group['latest']), 'page');

        // No editor changes an assembled policy: `policyTexts()` says where the datum is
        if ($this->found['policy_assembled'] ?? false) {
            $latest = array_diff($latest, [PrivacyPolicyKeys::SLUG]);
        }

        $pages = array_unique([...$latest, ...($this->found['in_editor'] ?? [])]);

        return $pages === [] ? null : (string) __(self::TEXTS.'still_in', ['pages' => implode(', ', array_map(static fn (string $slug): string => '"'.self::pageName($slug).'"', $pages))]);
    }

    /**
     * Which of the texts kept of the privacy policy say the datum, and what to do about each one.
     *
     * @return list<string>
     */
    private function policyTexts(): array
    {
        $texts = $this->found['policy_texts'] ?? [];

        return array_map(static fn (string $text, bool $inUse): string => (string) __(self::TEXTS.'policy_texts.'.$text.($inUse ? '' : '_kept')), array_keys($texts), array_values($texts));
    }

    private static function pageName(string $slug): string
    {
        return (string) __('filament.pages.legal.history.pages.'.$slug);
    }

    private function refuse(LegalRedactionRefusedException $exception, string $title): void
    {
        Notification::make()->danger()->title(__(self::TEXTS.$title))->body($exception->userMessage())->persistent()->send();
    }
}
