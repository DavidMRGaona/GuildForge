<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Privacy;

use App\Domain\Privacy\Enums\RetentionUnit;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RetentionPeriodTest extends TestCase
{
    public function test_days_count_back_and_forth_from_a_moment(): void
    {
        $period = new RetentionPeriod(90, RetentionUnit::Days);
        $moment = new DateTimeImmutable('2027-03-31 10:00:00+00:00');

        $this->assertSame('2026-12-31 10:00:00', $period->before($moment)->format('Y-m-d H:i:s'));
        $this->assertSame('2027-06-29 10:00:00', $period->after($moment)->format('Y-m-d H:i:s'));
    }

    public function test_years_follow_the_calendar(): void
    {
        $period = new RetentionPeriod(2, RetentionUnit::Years);
        $moment = new DateTimeImmutable('2028-02-28 08:30:00+00:00');

        $this->assertSame('2026-02-28 08:30:00', $period->before($moment)->format('Y-m-d H:i:s'));
        $this->assertSame('2030-02-28 08:30:00', $period->after($moment)->format('Y-m-d H:i:s'));
    }

    public function test_years_from_the_29th_of_february_never_spill_into_march(): void
    {
        $period = new RetentionPeriod(2, RetentionUnit::Years);
        $leapDay = new DateTimeImmutable('2028-02-29 23:15:00+00:00');

        // The last day of February, never the 1st of March: a day later would erase a day early
        $this->assertSame('2026-02-28 23:15:00', $period->before($leapDay)->format('Y-m-d H:i:s'));
        $this->assertSame('2030-02-28 23:15:00', $period->after($leapDay)->format('Y-m-d H:i:s'));
        $this->assertSame('2032-02-29 23:15:00', (new RetentionPeriod(4, RetentionUnit::Years))->after($leapDay)->format('Y-m-d H:i:s'));
    }

    public function test_the_moment_keeps_its_zone(): void
    {
        $moment = new DateTimeImmutable('2027-01-10 12:00:00', new \DateTimeZone('Europe/Madrid'));

        $this->assertSame('Europe/Madrid', (new RetentionPeriod(1, RetentionUnit::Days))->before($moment)->getTimezone()->getName());
    }

    public function test_a_period_is_at_least_one_unit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RetentionPeriod(0, RetentionUnit::Days);
    }

    public function test_two_periods_are_equal_by_amount_and_unit(): void
    {
        $period = new RetentionPeriod(14, RetentionUnit::Days);

        $this->assertTrue($period->equals(new RetentionPeriod(14, RetentionUnit::Days)));
        $this->assertFalse($period->equals(new RetentionPeriod(14, RetentionUnit::Years)));
        $this->assertFalse($period->equals(new RetentionPeriod(15, RetentionUnit::Days)));
    }
}
