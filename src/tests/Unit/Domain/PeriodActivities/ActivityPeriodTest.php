<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\PeriodActivities;

use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActivityPeriodTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function instants(): iterable
    {
        yield 'a second before the start' => ['2025-12-31 23:59:59', false];
        yield 'the start itself' => ['2026-01-01 00:00:00', true];
        yield 'inside' => ['2026-06-15 18:00:00', true];
        yield 'a second before the end' => ['2026-12-31 23:59:59', true];
        yield 'the end itself' => ['2027-01-01 00:00:00', false];
    }

    #[DataProvider('instants')]
    public function test_it_holds_from_its_start_up_to_its_end_without_it(string $instant, bool $contained): void
    {
        $period = new ActivityPeriod(new DateTimeImmutable('2026-01-01 00:00:00'), new DateTimeImmutable('2027-01-01 00:00:00'));

        $this->assertSame($contained, $period->contains(new DateTimeImmutable($instant)));
    }

    public function test_instants_are_compared_whatever_their_zone(): void
    {
        $madrid = new DateTimeZone('Europe/Madrid');
        $period = new ActivityPeriod(new DateTimeImmutable('2026-01-01 00:00:00', $madrid), new DateTimeImmutable('2027-01-01 00:00:00', $madrid));

        $this->assertTrue($period->contains(new DateTimeImmutable('2025-12-31 23:00:00', new DateTimeZone('UTC'))));
        $this->assertFalse($period->contains(new DateTimeImmutable('2026-12-31 23:00:00', new DateTimeZone('UTC'))));
    }

    public function test_it_keeps_its_ends_in_the_storage_zone(): void
    {
        $start = new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('Pacific/Auckland'));

        $period = new ActivityPeriod($start, $start->modify('+1 year'));

        $this->assertSame(date_default_timezone_get(), $period->start->getTimezone()->getName());
        $this->assertSame(date_default_timezone_get(), $period->end->getTimezone()->getName());
        $this->assertSame($start->getTimestamp(), $period->start->getTimestamp());
    }

    /** Columns keep whole seconds: a fraction would make the query and the check disagree */
    public function test_its_ends_are_whole_seconds(): void
    {
        $period = new ActivityPeriod(new DateTimeImmutable('2026-01-01 10:00:00.750'), new DateTimeImmutable('2026-01-01 11:00:00.250'));

        $this->assertTrue($period->contains(new DateTimeImmutable('2026-01-01 10:00:00')));
        $this->assertFalse($period->contains(new DateTimeImmutable('2026-01-01 11:00:00')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function endsNotAfterTheStart(): iterable
    {
        yield 'before' => ['2025-12-31 23:59:59'];
        yield 'the same instant' => ['2026-01-01 00:00:00'];
        yield 'within the same second' => ['2026-01-01 00:00:00.500'];
    }

    #[DataProvider('endsNotAfterTheStart')]
    public function test_it_ends_after_it_starts(string $end): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ActivityPeriod(new DateTimeImmutable('2026-01-01 00:00:00'), new DateTimeImmutable($end));
    }
}
