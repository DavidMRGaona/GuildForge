<?php

declare(strict_types=1);

namespace App\Filament\Analytics;

use App\Application\Analytics\Services\PanelUsagePublisherInterface;
use App\Domain\Analytics\UsageEventRule;
use App\Infrastructure\Analytics\ClassModuleOwner;
use App\Infrastructure\Analytics\Usage\UsagePagePath;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Pages\BasePage;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Livewire;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The panel's automatic usage events (core#943), for every resource and page of the core and the
 * modules without any work of theirs: `panel.<resource>.created|updated|deleted|restored` for
 * records, `panel.<resource>.action` for any other named action (header, row or bulk), with
 * `module`, `resource` and `action`. Never the record, its id or its data.
 *
 * Heard from Filament's own events: ActionCalled once an action has run (an action that halts,
 * fails validation or is refused while only looking never gets there), RecordCreated and
 * RecordUpdated from the create and edit pages' forms. One event per completed action, never per
 * render; the publisher holds it until the action's transaction commits.
 */
final readonly class PanelUsageRecorder
{
    /** Action names that change a record, and the verb they are counted under */
    public const array RECORD_VERBS = [
        'create' => 'created',
        'edit' => 'updated',
        'save' => 'updated',
        'delete' => 'deleted',
        'forceDelete' => 'deleted',
        'restore' => 'restored',
    ];

    /** The longest resource name that keeps `panel.<resource>.restored` within Umami's 50 characters */
    private const int MAX_RESOURCE_LENGTH = UsageEventRule::MAX_NAME_LENGTH - 15;

    public function __construct(
        private PanelUsagePublisherInterface $publisher,
        private ClassModuleOwner $owners,
        private UsagePagePath $paths,
        private Request $request,
        private Auth $auth,
        private LoggerInterface $logger,
    ) {}

    public function actionCalled(Action $action): void
    {
        try {
            $name = $action->getName();
            if (! is_string($name) || $name === '' || $this->isFieldsOwnAction($action, $name)) {
                return;
            }

            $this->record($action->getLivewire(), self::RECORD_VERBS[$name] ?? 'action', $name);
        } catch (Throwable $e) {
            $this->logger->warning('A panel action could not be counted', ['exception' => $e::class]);
        }
    }

    public function recordCreated(object $page): void
    {
        $this->record($page, 'created', 'create');
    }

    public function recordUpdated(object $page): void
    {
        $this->record($page, 'updated', 'save');
    }

    /**
     * A stable name for what a panel class shows: `EventResource` → `event`,
     * `PhotosRelationManager` → `photos`, `SiteSettings` → `site-settings`, `ModulesPage` → `modules`.
     */
    public static function resourceName(string $class): string
    {
        $short = class_basename($class);
        $bare = (string) preg_replace('/(RelationManager|Resource|Page|Widget)$/', '', $short);
        $name = Str::kebab($bare === '' ? $short : $bare);
        $name = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $name));

        return trim(substr(trim($name, '-'), 0, self::MAX_RESOURCE_LENGTH), '-');
    }

    /**
     * A code word for an action's name: `resetTwoFactor` → `reset-two-factor`.
     */
    public static function actionName(string $name): string
    {
        $word = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', Str::kebab($name)));

        return trim(substr(trim($word, '-'), 0, UsageEventRule::MAX_VALUE_LENGTH), '-');
    }

    private function record(mixed $component, string $verb, string $action): void
    {
        try {
            if (! $this->auth->guard()->check() || ! $component instanceof Component || ! $this->isPanelComponent($component)) {
                return;
            }

            $subject = $component instanceof ResourcePage ? $component::getResource() : $component::class;
            $resource = self::resourceName($subject);
            if ($resource === '') {
                return;
            }

            $this->publisher->recordPanel(
                $resource,
                $verb,
                self::actionName($action),
                $this->owners->moduleOf($subject),
                $this->addressOf($component),
            );
        } catch (Throwable $e) {
            $this->logger->warning('A panel action could not be counted', ['exception' => $e::class]);
        }
    }

    /**
     * The panel page's address as its route writes it; for a relation manager or a widget, the
     * page it was used on.
     */
    private function addressOf(Component $component): string
    {
        if ($component instanceof Page) {
            try {
                $address = $this->paths->panelRoute($component::getRouteName());
                if ($address !== null) {
                    return $address;
                }
            } catch (Throwable) {
                // A page outside the panel's routes: the page it was used on
            }
        }

        $path = Livewire::isLivewireRequest() ? (string) Livewire::originalPath() : $this->request->path();

        return $this->paths->panel(UsagePagePath::normalise($path) ?? '/');
    }

    /**
     * An action a form field brings with it (a repeater's or a builder's add, delete or move, the
     * rich editor's toolbar, a select's «create option»): it changes nothing until the form is
     * saved, which counts. Actions placed on a field by the page (hint, prefix and suffix actions)
     * and those of any other component (`Actions::make()`, a section's header) count.
     */
    private function isFieldsOwnAction(Action $action, string $name): bool
    {
        $component = $action->getSchemaComponent();
        if (! $component instanceof Field) {
            return false;
        }

        foreach (['getHintActions', 'getPrefixActions', 'getSuffixActions'] as $placed) {
            if (! method_exists($component, $placed)) {
                continue;
            }

            foreach ((array) $component->{$placed}() as $candidate) {
                if ($candidate instanceof Action && $candidate->getName() === $name) {
                    return false;
                }
            }
        }

        return true;
    }

    private function isPanelComponent(Component $component): bool
    {
        return $component instanceof BasePage || $component instanceof RelationManager || $component instanceof Widget;
    }
}
