<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PeriodTotals;

use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\PeriodTotals\DTOs\PeriodTotalsSourceResultDTO;
use App\Application\PeriodTotals\Enums\PeriodTotalsOutcome;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Closure;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\PeriodTotals\FakePeriodTotals;

/** The double consumers test with answers as the core's reader does */
final class FakePeriodTotalsTest extends TestCase
{
    public function test_it_answers_what_each_source_was_given(): void
    {
        $posts = new PeriodTotalDTO('posts', 'Mensajes', 412);
        $fake = (new FakePeriodTotals)
            ->failed('surveys.survey', 'Encuestas')
            ->read('forum.activity', 'Foro', [$posts])
            ->unavailable('tournaments')
            ->inactive('venue-bookings')
            ->uninstalled('Logros');
        $period = $this->year();

        $result = $fake->totals($period);

        $this->assertSame([$period], $fake->asked);
        $this->assertSame(['forum.activity', 'surveys.survey'], array_map(static fn (PeriodTotalsSourceResultDTO $source): string => $source->type, $result->sources));
        $this->assertSame([$posts], $result->find('forum.activity')?->totals);
        $this->assertSame(PeriodTotalsOutcome::Failed, $result->outcomeOf('surveys.survey'));
        $this->assertSame(PeriodTotalsOutcome::Failed, $result->outcomeOf('tournaments.thing'));
        $this->assertSame(PeriodTotalsOutcome::Missing, $result->outcomeOf('venue-bookings.booking'));
        $this->assertSame(['venue-bookings'], $result->inactiveModules);
        $this->assertSame(['Logros'], $result->uninstalledModules);
        $this->assertFalse($result->isComplete());
    }

    public function test_it_can_stand_for_modules_that_cannot_be_read(): void
    {
        $result = (new FakePeriodTotals)->modulesUnreadable()->totals($this->year());

        $this->assertFalse($result->isComplete());
        $this->assertSame(PeriodTotalsOutcome::Failed, $result->outcomeOf('forum.activity'));
    }

    /**
     * @return iterable<string, array{Closure(FakePeriodTotals): mixed}>
     */
    public static function answersTheCoreNeverGives(): iterable
    {
        $posts = new PeriodTotalDTO('posts', 'Mensajes', 412);

        // @phpstan-ignore argument.type (what a consumer's test may get wrong)
        yield 'no totals' => [static fn (FakePeriodTotals $fake): FakePeriodTotals => $fake->read('forum.activity', 'Foro', [])];
        yield 'a key twice' => [static fn (FakePeriodTotals $fake): FakePeriodTotals => $fake->read('forum.activity', 'Foro', [$posts, $posts])];
        yield 'a type that is not one' => [static fn (FakePeriodTotals $fake): FakePeriodTotals => $fake->read('Foro', 'Foro', [$posts])];
        yield 'a blank name' => [static fn (FakePeriodTotals $fake): FakePeriodTotals => $fake->read('forum.activity', "\u{200B}", [$posts])];
        yield 'a failed type that is not one' => [static fn (FakePeriodTotals $fake): FakePeriodTotals => $fake->failed('Foro', 'Foro')];
        yield 'a failed blank name' => [static fn (FakePeriodTotals $fake): FakePeriodTotals => $fake->failed('forum.activity', '')];
    }

    /**
     * @param  Closure(FakePeriodTotals): mixed  $say
     */
    #[DataProvider('answersTheCoreNeverGives')]
    public function test_it_refuses_what_the_core_never_answers(Closure $say): void
    {
        $this->expectException(LogicException::class);

        $say(new FakePeriodTotals);
    }

    private function year(): ActivityPeriod
    {
        return new ActivityPeriod(new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01'));
    }
}
