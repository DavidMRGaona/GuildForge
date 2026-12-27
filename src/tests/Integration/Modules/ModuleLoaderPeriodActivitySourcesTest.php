<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\PeriodActivities\Services\PeriodActivitySourceRegistryInterface;
use App\Application\PeriodSources\Services\PeriodSourceRegistryInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Tests\Support\PeriodActivities\FakePeriodActivitySource;

/** core#1021 */
final class ModuleLoaderPeriodActivitySourcesTest extends ModuleLoaderPeriodSourcesTestCase
{
    protected function hook(): string
    {
        return 'registerPeriodActivitySources';
    }

    protected function fakeSource(): string
    {
        return FakePeriodActivitySource::class;
    }

    protected function registry(): PeriodSourceRegistryInterface
    {
        return $this->app->make(PeriodActivitySourceRegistryInterface::class);
    }

    protected function outcomeOf(string $type, ActivityPeriod $period): string
    {
        return $this->app->make(PeriodActivitiesInterface::class)->activities($period)->outcomeOf($type)->value;
    }

    protected function inactiveModules(ActivityPeriod $period): array
    {
        return $this->app->make(PeriodActivitiesInterface::class)->activities($period)->inactiveModules;
    }
}
