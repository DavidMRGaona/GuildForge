<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsPseudonymInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Analytics\Services\AnalyticsVisitorInterface;
use App\Application\Analytics\Services\PanelUsagePublisherInterface;
use App\Application\Analytics\Services\PublicMiddlewareRegistryInterface;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Analytics\Services\UsageEventSenderInterface;
use App\Application\Analytics\Services\UsageFilterRegistryInterface;
use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Filament\Analytics\PanelUsageRecorder;
use App\Infrastructure\Analytics\AnalyticsSettingsService;
use App\Infrastructure\Analytics\ConfiguredAnalytics;
use App\Infrastructure\Analytics\CoreUsageFilters;
use App\Infrastructure\Analytics\HmacAnalyticsPseudonym;
use App\Infrastructure\Analytics\PublicMiddlewareRegistry;
use App\Infrastructure\Analytics\RouteFilesFingerprint;
use App\Infrastructure\Analytics\SessionAnalyticsVisitor;
use App\Infrastructure\Analytics\Usage\CoreUsageEvents;
use App\Infrastructure\Analytics\Usage\QueuedUsagePublisher;
use App\Infrastructure\Analytics\Usage\UmamiUsageSender;
use App\Infrastructure\Analytics\Usage\UsageActorSeal;
use App\Infrastructure\Analytics\Usage\UsageEventBuffer;
use App\Infrastructure\Analytics\Usage\UsageEventCatalog;
use App\Infrastructure\Analytics\UsageFilterRegistry;
use App\Infrastructure\Support\DailyWarnings;
use Filament\Actions\Action;
use Filament\Actions\Events\ActionCalled;
use Filament\Resources\Events\RecordCreated;
use Filament\Resources\Events\RecordUpdated;
use Filament\Resources\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

/**
 * Usage analytics with Umami (core#942), optional per installation: without every `UMAMI_*` value
 * valid, or with the panel's switch off, no script loads, nothing is sent and the security policy
 * does not change.
 */
final class AnalyticsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: the settings are read once per request or job (queue workers forget both between jobs)
        $this->app->singleton(RouteFilesFingerprint::class, static fn (): RouteFilesFingerprint => RouteFilesFingerprint::forApplication());
        $this->app->scoped(AnalyticsConfigurationInterface::class, ConfiguredAnalytics::class);
        $this->app->scoped(AnalyticsSettingsServiceInterface::class, AnalyticsSettingsService::class);
        $this->app->singleton(AnalyticsPseudonymInterface::class, static fn (): HmacAnalyticsPseudonym => new HmacAnalyticsPseudonym(
            (string) config('app.key'),
        ));
        $this->app->bind(AnalyticsVisitorInterface::class, SessionAnalyticsVisitor::class);
        // Singleton: the modules add their filters as they load. The cache is only asked for when warning
        $this->app->singleton(UsageFilterRegistryInterface::class, static function (): UsageFilterRegistry {
            $registry = new UsageFilterRegistry(
                new DailyWarnings(UsageFilterRegistry::WARNING_PREFIX, static fn () => Cache::store()),
                static fn () => Cache::store(),
            );
            $registry->registerMany(CoreUsageFilters::all());

            return $registry;
        });

        // Usage events (core#943): the catalogue keeps plain definitions, filled at boot by the
        // core and by every enabled module (ModuleLoader)
        $this->app->singleton(UsageEventCatalogInterface::class, static function (): UsageEventCatalog {
            $catalog = new UsageEventCatalog;
            $catalog->registerMany(CoreUsageEvents::definitions());

            return $catalog;
        });
        // Middleware modules declare as never refusing guests (core#998), filled by ModuleLoader
        $this->app->singleton(PublicMiddlewareRegistryInterface::class, static fn (): PublicMiddlewareRegistry => new PublicMiddlewareRegistry(
            new DailyWarnings(PublicMiddlewareRegistry::WARNING_PREFIX, static fn () => Cache::store()),
        ));
        $this->app->scoped(UsageEventBuffer::class);
        $this->app->singleton(UsageActorSeal::class, static fn (): UsageActorSeal => new UsageActorSeal((string) config('app.key')));
        $this->app->bind(UsagePublisherInterface::class, QueuedUsagePublisher::class);
        $this->app->bind(PanelUsagePublisherInterface::class, QueuedUsagePublisher::class);
        $this->app->bind(UsageEventSenderInterface::class, UmamiUsageSender::class);
    }

    public function boot(AnalyticsConfigurationInterface $configuration): void
    {
        $this->listenForUsageEvents($this->app->make(Dispatcher::class));

        // Reported by console processes only, never on a web request, and once a day: every pass of
        // the scheduler is a console process
        if ($this->app->runningInConsole() && $configuration->isIncomplete()) {
            (new DailyWarnings(ConfiguredAnalytics::WARNING_PREFIX, static fn () => Cache::store()))
                ->warn('incomplete', 'A UMAMI_* setting is missing or invalid; usage analytics is off.');
        }
    }

    private function listenForUsageEvents(Dispatcher $events): void
    {
        // Usage events committed by a request, a command or a queued job leave together once it ends
        $this->app->terminating(fn () => $this->releaseUsageEvents());
        $events->listen(JobAttempted::class, fn () => $this->releaseUsageEvents());

        // The panel's automatic usage events: Filament announces completed actions and the create
        // and edit pages' saves (it passes the event's arguments, not an event object)
        $events->listen(ActionCalled::class, function (mixed ...$arguments): void {
            $action = $arguments[0] ?? null;
            $action = $action instanceof ActionCalled ? $action->getAction() : $action;
            if ($action instanceof Action) {
                $this->app->make(PanelUsageRecorder::class)->actionCalled($action);
            }
        });
        $events->listen(RecordCreated::class, function (mixed ...$arguments): void {
            $page = $this->pageOf($arguments);
            if ($page instanceof Page) {
                $this->app->make(PanelUsageRecorder::class)->recordCreated($page);
            }
        });
        $events->listen(RecordUpdated::class, function (mixed ...$arguments): void {
            $page = $this->pageOf($arguments);
            if ($page instanceof Page) {
                $this->app->make(PanelUsageRecorder::class)->recordUpdated($page);
            }
        });
    }

    /**
     * The page of a RecordCreated or RecordUpdated, however Filament passed it.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    private function pageOf(array $arguments): ?ResourcePage
    {
        $first = $arguments[0] ?? null;
        if ($first instanceof RecordCreated || $first instanceof RecordUpdated) {
            return $first->getPage();
        }

        $page = $arguments[2] ?? null;

        return $page instanceof ResourcePage ? $page : null;
    }

    private function releaseUsageEvents(): void
    {
        if ($this->app->resolved(UsageEventBuffer::class)) {
            $this->app->make(UsageEventBuffer::class)->release();
        }
    }
}
