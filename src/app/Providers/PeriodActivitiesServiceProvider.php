<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\PeriodActivities\Services\PeriodActivitySourceRegistryInterface;
use App\Infrastructure\PeriodActivities\PeriodActivitiesReader;
use App\Infrastructure\PeriodActivities\PeriodActivitySourceRegistry;
use App\Infrastructure\PeriodActivities\Sources\EventPeriodActivitySource;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

/**
 * The activities the association held in a period (core#1021): the core reports its events, the
 * modules theirs, and consumers read them all through one reader. The registry is a singleton the
 * modules fill while they boot; the reader is scoped, so the warnings it remembers in memory last
 * one request or job (the cache keeps them apart for a day).
 */
final class PeriodActivitiesServiceProvider extends ServiceProvider
{
    /** @var list<class-string<PeriodActivitySourceInterface>> */
    public const array CORE_SOURCES = [
        EventPeriodActivitySource::class,
    ];

    public function register(): void
    {
        $this->app->singleton(PeriodActivitySourceRegistryInterface::class, static function (): PeriodActivitySourceRegistry {
            $registry = new PeriodActivitySourceRegistry;
            $registry->registerMany(self::CORE_SOURCES);

            return $registry;
        });
        $this->app->scoped(PeriodActivitiesInterface::class, static fn ($app): PeriodActivitiesReader => new PeriodActivitiesReader(
            $app->make(PeriodActivitySourceRegistryInterface::class),
            $app,
            new DailyWarnings(PeriodActivitiesReader::WARNING_PREFIX, static fn () => Cache::store()),
            $app->make(InactiveModulesInterface::class),
        ));
    }
}
