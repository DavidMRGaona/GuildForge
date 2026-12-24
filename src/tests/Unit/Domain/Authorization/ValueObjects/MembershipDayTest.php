<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Authorization\ValueObjects;

use App\Domain\Authorization\ValueObjects\MembershipDay;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MembershipDayTest extends TestCase
{
    public function test_it_is_a_calendar_day(): void
    {
        $day = MembershipDay::fromString('2026-03-01');

        $this->assertSame('2026-03-01', $day->value);
        $this->assertSame('2026-02-28', $day->previous()->value);
    }

    public function test_the_day_of_a_date_is_the_one_its_own_clock_shows(): void
    {
        // 23:30 in UTC is already the next day in Madrid: whoever asks turns the instant first
        $instant = new DateTimeImmutable('2026-07-10 23:30:00', new DateTimeZone('UTC'));

        $this->assertSame('2026-07-10', MembershipDay::of($instant)->value);
        $this->assertSame('2026-07-11', MembershipDay::of($instant->setTimezone(new DateTimeZone('Europe/Madrid')))->value);
    }

    public function test_days_are_compared(): void
    {
        $day = MembershipDay::fromString('2026-03-01');

        $this->assertTrue($day->isAfter($day->previous()));
        $this->assertFalse($day->isAfter($day));
        $this->assertFalse($day->previous()->isAfter($day));
        $this->assertTrue($day->equals(MembershipDay::fromString('2026-03-01')));
        $this->assertFalse($day->equals($day->previous()));
    }

    #[DataProvider('notDays')]
    public function test_anything_else_is_refused(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        MembershipDay::fromString($value);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notDays(): array
    {
        return [
            'empty' => [''],
            'another format' => ['01/03/2026'],
            'a day that does not exist' => ['2026-02-30'],
            'with a time' => ['2026-03-01 10:00'],
            'with a line break' => ["2026-03-01\n"],
            'without zeros' => ['2026-3-1'],
        ];
    }
}
