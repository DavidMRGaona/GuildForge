<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Application\PeriodTotals\Services\PeriodTotalsSourceRegistryInterface;
use App\Infrastructure\PeriodTotals\PeriodTotalsReader;
use App\Infrastructure\PeriodTotals\PeriodTotalsSourceRegistry;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

/**
 * How much there was of what the modules count in a period (core#1333). The core offers no source of
 * its own. The registry is a singleton the modules fill while they boot; the reader is scoped, so
 * the warnings it remembers in memory last one request or job (the cache keeps them for a day).
 */
final class PeriodTotalsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PeriodTotalsSourceRegistryInterface::class, PeriodTotalsSourceRegistry::class);
        $this->app->scoped(PeriodTotalsInterface::class, static fn ($app): PeriodTotalsReader => new PeriodTotalsReader(
            $app->make(PeriodTotalsSourceRegistryInterface::class),
            $app,
            new DailyWarnings(PeriodTotalsReader::WARNING_PREFIX, static fn () => Cache::store()),
            $app->make(InactiveModulesInterface::class),
        ));
    }
}
