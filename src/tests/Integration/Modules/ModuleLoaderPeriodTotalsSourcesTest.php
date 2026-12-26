<?php

declare(strict_types=1);

namespace Tests\Integration\Modules;

use App\Application\PeriodSources\Services\PeriodSourceRegistryInterface;
use App\Application\PeriodTotals\Services\PeriodTotalsInterface;
use App\Application\PeriodTotals\Services\PeriodTotalsSourceRegistryInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Tests\Support\PeriodTotals\FakePeriodTotalsSource;

/** core#1333 */
final class ModuleLoaderPeriodTotalsSourcesTest extends ModuleLoaderPeriodSourcesTestCase
{
    protected function hook(): string
    {
        return 'registerPeriodTotalsSources';
    }

    protected function fakeSource(): string
    {
        return FakePeriodTotalsSource::class;
    }

    protected function registry(): PeriodSourceRegistryInterface
    {
        return $this->app->make(PeriodTotalsSourceRegistryInterface::class);
    }

    protected function outcomeOf(string $type, ActivityPeriod $period): string
    {
        return $this->app->make(PeriodTotalsInterface::class)->totals($period)->outcomeOf($type)->value;
    }

    protected function inactiveModules(ActivityPeriod $period): array
    {
        return $this->app->make(PeriodTotalsInterface::class)->totals($period)->inactiveModules;
    }
}
