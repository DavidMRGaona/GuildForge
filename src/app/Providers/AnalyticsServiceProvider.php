<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsPseudonymInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Analytics\Services\AnalyticsVisitorInterface;
use App\Infrastructure\Analytics\AnalyticsSettingsService;
use App\Infrastructure\Analytics\ConfiguredAnalytics;
use App\Infrastructure\Analytics\HmacAnalyticsPseudonym;
use App\Infrastructure\Analytics\SessionAnalyticsVisitor;
use Illuminate\Support\Facades\Log;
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
        $this->app->bind(AnalyticsConfigurationInterface::class, ConfiguredAnalytics::class);
        $this->app->bind(AnalyticsSettingsServiceInterface::class, AnalyticsSettingsService::class);
        $this->app->singleton(AnalyticsPseudonymInterface::class, static fn (): HmacAnalyticsPseudonym => new HmacAnalyticsPseudonym(
            (string) config('app.key'),
        ));
        $this->app->bind(AnalyticsVisitorInterface::class, SessionAnalyticsVisitor::class);
    }

    public function boot(AnalyticsConfigurationInterface $configuration): void
    {
        // Reported by console processes only (each worker start, each command), never on a web request
        if ($this->app->runningInConsole() && $configuration->isIncomplete()) {
            Log::warning('A UMAMI_* setting is missing or invalid; usage analytics is off.');
        }
    }
}
