<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PeriodActivities;

use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\Services\PeriodActivitySourceRegistryInterface;
use App\Domain\PeriodActivities\PeriodActivityKind;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\PeriodActivities\FakePeriodActivitySource;
use Tests\Support\PeriodActivities\PeriodActivitySourceContractTests;
use Tests\TestCase;

/** The contract checks module sources run, against a source that keeps it */
final class FakePeriodActivitySourceContractTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PeriodActivitySourceContractTests;

    private FakePeriodActivitySource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = new FakePeriodActivitySource('example-module.thing');
        $this->app->instance(FakePeriodActivitySource::class, $this->source);
        $this->app->make(PeriodActivitySourceRegistryInterface::class)->register(FakePeriodActivitySource::class, 'example-module');
    }

    protected function periodActivitySource(): PeriodActivitySourceInterface
    {
        return $this->source;
    }

    protected function periodActivitySourceOwner(): string
    {
        return 'example-module';
    }

    protected function createPeriodActivity(DateTimeImmutable $startsAt): string
    {
        $id = (string) Str::uuid7();
        $this->source->add(new PeriodActivityDTO(
            id: $id,
            kind: PeriodActivityKind::GameSession,
            title: 'Partida de prueba',
            startsAt: $startsAt,
            endsAt: $startsAt->modify('+4 hours'),
            attendance: ActivityAttendanceDTO::actual(new ActivityPeopleDTO([(string) Str::uuid7()], guests: 1)),
            volunteers: new ActivityPeopleDTO([(string) Str::uuid7()]),
        ));

        return $id;
    }

    protected function createUncountedPeriodActivity(DateTimeImmutable $startsAt): string
    {
        // Something the source knows it must not report
        return (string) Str::uuid7();
    }
}
