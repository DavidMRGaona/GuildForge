<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Authorization\ValueObjects;

use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MembershipPeriodTest extends TestCase
{
    public function test_it_holds_both_its_days_and_opens_with_the_day_before(): void
    {
        $period = $this->period('2026-01-01', '2026-12-31');

        $this->assertSame('2025-12-31', $period->dayBefore()->value);
        $this->assertSame('2026-01-01', $period->firstDay->value);
        $this->assertSame('2026-12-31', $period->lastDay->value);
    }

    public function test_one_day_is_a_period(): void
    {
        $this->assertSame('2026-01-01', $this->period('2026-01-01', '2026-01-01')->lastDay->value);
    }

    public function test_it_never_ends_before_it_starts(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->period('2026-01-02', '2026-01-01');
    }

    public function test_it_is_cut_at_a_day_only_when_it_goes_past_it(): void
    {
        $period = $this->period('2026-01-01', '2026-12-31');

        $this->assertSame('2026-06-30', $period->cutAt(MembershipDay::fromString('2026-06-30'))->lastDay->value);
        $this->assertSame($period, $period->cutAt(MembershipDay::fromString('2027-06-30')));
    }

    private function period(string $first, string $last): MembershipPeriod
    {
        return new MembershipPeriod(MembershipDay::fromString($first), MembershipDay::fromString($last));
    }
}
