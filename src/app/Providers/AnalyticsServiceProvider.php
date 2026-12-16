<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsPseudonymInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Analytics\Services\AnalyticsVisitorInterface;
use App\Application\Analytics\Services\UsageFilterRegistryInterface;
use App\Infrastructure\Analytics\AnalyticsSettingsService;
use App\Infrastructure\Analytics\ConfiguredAnalytics;
use App\Infrastructure\Analytics\CoreUsageFilters;
use App\Infrastructure\Analytics\HmacAnalyticsPseudonym;
use App\Infrastructure\Analytics\SessionAnalyticsVisitor;
use App\Infrastructure\Analytics\UsageFilterRegistry;
use App\Infrastructure\Support\DailyWarnings;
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
    }

    public function boot(AnalyticsConfigurationInterface $configuration): void
    {
        // Reported by console processes only, never on a web request, and once a day: every pass of
        // the scheduler is a console process
        if ($this->app->runningInConsole() && $configuration->isIncomplete()) {
            (new DailyWarnings(ConfiguredAnalytics::WARNING_PREFIX, static fn () => Cache::store()))
                ->warn('incomplete', 'A UMAMI_* setting is missing or invalid; usage analytics is off.');
        }
    }
}
