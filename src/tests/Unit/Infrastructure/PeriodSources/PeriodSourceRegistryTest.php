<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PeriodSources;

use App\Application\PeriodSources\DTOs\PeriodSourceRegistrationDTO;
use App\Infrastructure\PeriodTotals\PeriodTotalsSourceRegistry;
use PHPUnit\Framework\TestCase;

/** What every period registry does, tried with one of them */
final class PeriodSourceRegistryTest extends TestCase
{
    /** So what is asked and logged does not depend on the order modules boot in */
    public function test_sources_and_unreadable_modules_come_sorted_whatever_the_order_they_came_in(): void
    {
        $registry = new PeriodTotalsSourceRegistry;
        $registry->registerMany(['b.source', 'a.source'], 'surveys');
        $registry->register('b.source', 'forum');
        $registry->register('a.source', 'surveys');
        $registry->markUnreadable('tournaments');
        $registry->markUnreadable('contacts');

        $this->assertSame(
            [['a.source', 'surveys'], ['b.source', 'forum'], ['b.source', 'surveys']],
            array_map(static fn (PeriodSourceRegistrationDTO $source): array => [$source->class, $source->module], $registry->all()),
        );
        $this->assertSame(['contacts', 'tournaments'], $registry->unreadableModules());
    }
}
