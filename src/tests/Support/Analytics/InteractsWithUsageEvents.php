<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Infrastructure\Analytics\Usage\UsageEventCatalog;
use App\Modules\ModuleServiceProvider;
use PHPUnit\Framework\Assert;

/**
 * For module suites (core#943): checks a module's usage event declarations against the core's
 * rules, and records events in memory instead of queueing them.
 *
 *     $this->assertUsageEventsAreValid(new ForumServiceProvider($this->app));
 *
 *     $usage = $this->fakeUsageEvents();
 *     // … the code that records forum.thread.created …
 *     $usage->assertRecorded('forum.thread.created', ['kind' => 'free']);
 */
trait InteractsWithUsageEvents
{
    /**
     * Every definition the provider returns is valid, the module's own and declared once.
     */
    protected function assertUsageEventsAreValid(ModuleServiceProvider $provider): void
    {
        $module = $provider->moduleName();
        $catalog = new UsageEventCatalog;
        $names = [];

        foreach ($provider->registerUsageEvents() as $definition) {
            $reason = $catalog->refusal($definition, $module);
            Assert::assertNull($reason, "Usage event [{$definition->name}] of [{$module}] would be left out: {$reason}.");
            Assert::assertNotContains($definition->name, $names, "Usage event [{$definition->name}] of [{$module}] is declared twice.");
            $names[] = $definition->name;
        }

    }

    /**
     * Records usage events in memory; the module's declarations must already be in the catalogue
     * (they are once the module is enabled).
     */
    protected function fakeUsageEvents(): FakeUsagePublisher
    {
        $fake = new FakeUsagePublisher(app(UsageEventCatalogInterface::class));
        app()->instance(UsagePublisherInterface::class, $fake);

        return $fake;
    }
}
