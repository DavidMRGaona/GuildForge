<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\AccountDeletion;

use App\Domain\AccountDeletion\AccountDeletionRules;
use App\Domain\AccountDeletion\ValueObjects\InactivityNotice;
use App\Domain\AccountDeletion\ValueObjects\InactivityPeriods;
use App\Domain\Privacy\Enums\RetentionUnit;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** When an account nobody uses is warned and when it may go (core#1060) */
final class InactivityPeriodsTest extends TestCase
{
    public function test_it_is_warned_as_long_before_the_end_as_the_notice_says(): void
    {
        $periods = $this->periods(years: 2, notice: 30);
        $lastUse = new DateTimeImmutable('2026-03-10 09:00:00');

        $this->assertFalse($periods->toBeWarned($lastUse, new DateTimeImmutable('2028-02-09 08:59:59')));
        $this->assertTrue($periods->toBeWarned($lastUse, new DateTimeImmutable('2028-02-09 09:00:00')));
    }

    public function test_the_end_counts_from_the_last_use_and_never_from_the_notice(): void
    {
        $lastUse = new DateTimeImmutable('2026-03-10 09:00:00');

        // Whatever the notice, longer or shorter, it does not move the day of somebody warned in time
        foreach ([90 => '2027-12-11', 30 => '2028-02-09', 7 => '2028-03-03'] as $days => $warned) {
            $periods = $this->periods(years: 2, notice: $days);
            $this->assertSame('2028-03-10 09:00:00', $periods->leavesAt($lastUse, new DateTimeImmutable($warned.' 09:00:00'))->format('Y-m-d H:i:s'));
        }
    }

    public function test_whoever_is_warned_late_still_gets_the_whole_notice(): void
    {
        $periods = $this->periods(years: 1, notice: 30);
        $now = new DateTimeImmutable('2030-01-01 09:30:00');

        $leavesAt = $periods->leavesAt(new DateTimeImmutable('2026-03-10 09:00:00'), $now);

        $this->assertSame('2030-01-31 09:30:00', $leavesAt->format('Y-m-d H:i:s'));
        $notice = new InactivityNotice($now, $leavesAt);
        $lastUse = new DateTimeImmutable('2026-03-10 09:00:00');
        $this->assertFalse($periods->mayLeave($lastUse, $notice, new DateTimeImmutable('2030-01-31 09:29:59')));
        $this->assertTrue($periods->mayLeave($lastUse, $notice, new DateTimeImmutable('2030-01-31 09:30:00')));
    }

    public function test_a_shorter_notice_does_not_bring_forward_the_day_already_told(): void
    {
        $lastUse = new DateTimeImmutable('2020-01-01');
        $sentAt = new DateTimeImmutable('2030-01-01');
        $notice = new InactivityNotice($sentAt, $this->periods(years: 2, notice: 30)->leavesAt($lastUse, $sentAt));

        $shorter = $this->periods(years: 1, notice: 7);

        $this->assertFalse($shorter->mayLeave($lastUse, $notice, new DateTimeImmutable('2030-01-30')));
        $this->assertTrue($shorter->mayLeave($lastUse, $notice, new DateTimeImmutable('2030-01-31')));
    }

    public function test_a_longer_notice_is_owed_to_whoever_was_already_warned(): void
    {
        $lastUse = new DateTimeImmutable('2020-01-01');
        $notice = new InactivityNotice(new DateTimeImmutable('2030-01-01'), new DateTimeImmutable('2030-01-08'));

        $this->assertFalse($this->periods(years: 2, notice: 30)->mayLeave($lastUse, $notice, new DateTimeImmutable('2030-01-30')));
        $this->assertTrue($this->periods(years: 2, notice: 30)->mayLeave($lastUse, $notice, new DateTimeImmutable('2030-01-31')));
    }

    /**
     * @param  array{years?: int, lastUse?: string, now?: string, undelivered?: bool}  $case
     */
    #[DataProvider('noticesThatNoLongerCount')]
    public function test_a_notice_stops_counting(array $case): void
    {
        $periods = $this->periods(years: $case['years'] ?? 2, notice: 30);
        $sentAt = new DateTimeImmutable('2028-02-09');
        $notice = new InactivityNotice($sentAt, new DateTimeImmutable('2028-03-10'));

        $this->assertFalse($periods->mayLeave(new DateTimeImmutable($case['lastUse'] ?? '2026-03-10'), $notice, new DateTimeImmutable($case['now'] ?? '2028-03-10')));
        $this->assertFalse($periods->stands(new DateTimeImmutable($case['lastUse'] ?? '2026-03-10'), $notice, new DateTimeImmutable($case['now'] ?? '2028-03-10')));
    }

    /**
     * @return iterable<string, array{array{years?: int, lastUse?: string, now?: string}}>
     */
    public static function noticesThatNoLongerCount(): iterable
    {
        yield 'used after it' => [['lastUse' => '2028-02-20']];
        yield 'used the moment it was sent' => [['lastUse' => '2028-02-09']];
        yield 'the period is longer now' => [['years' => 3]];
        yield 'the day told passed too long ago' => [['now' => '2028-04-10']];
    }

    public function test_one_that_did_not_arrive_is_no_notice_until_it_is_time_to_try_again(): void
    {
        $periods = $this->periods(years: 2, notice: 30);
        $lastUse = new DateTimeImmutable('2026-03-10');
        $leavesAt = new DateTimeImmutable('2028-03-10');
        $notice = new InactivityNotice(new DateTimeImmutable('2028-02-09'), $leavesAt, undelivered: true);

        $this->assertFalse($periods->mayLeave($lastUse, $notice, $leavesAt));
        $this->assertTrue($periods->stands($lastUse, $notice, $leavesAt));
        $this->assertFalse($periods->stands($lastUse, $notice, $leavesAt->modify('+'.(AccountDeletionRules::INACTIVITY_NOTICE_COUNTS_FOR_DAYS + 1).' days')));
    }

    public function test_the_earliest_end_is_the_day_told_unless_the_notice_no_longer_counts(): void
    {
        $periods = $this->periods(years: 2, notice: 30);
        $from = new DateTimeImmutable('2026-03-10');
        $now = new DateTimeImmutable('2028-03-01');
        $told = new InactivityNotice(new DateTimeImmutable('2028-02-20'), new DateTimeImmutable('2028-03-21'));
        $end = static fn (InactivityPeriods $periods, DateTimeImmutable $from, ?InactivityNotice $notice): string => $periods->earliestEnd($from, $notice, $now)->format('Y-m-d');

        $this->assertSame('2028-03-21', $end($periods, $from, $told));
        // A longer notice is owed in full, counted from when it was given
        $this->assertSame('2028-04-05', $end($this->periods(years: 2, notice: 45), $from, $told));
        // None, bounced, or older than the day it counts from: one given now
        $this->assertSame('2028-03-31', $end($periods, $from, null));
        $this->assertSame('2028-03-31', $end($periods, $from, new InactivityNotice($told->sentAt, $told->leavesAt, undelivered: true)));
        $this->assertSame('2030-02-25', $end($periods, new DateTimeImmutable('2028-02-25'), $told));
    }

    public function test_whoever_the_query_finds_is_always_to_be_warned(): void
    {
        $periods = $this->periods(years: 2, notice: 30);

        // Around the 29th of February, where years do not come back to the same day
        for ($now = new DateTimeImmutable('2028-01-15'); $now < new DateTimeImmutable('2030-04-15'); $now = $now->modify('+1 day')) {
            $this->assertTrue($periods->toBeWarned($periods->warnsWhoeverStoppedBy($now), $now), $now->format('Y-m-d'));
        }
    }

    private function periods(int $years, int $notice): InactivityPeriods
    {
        return new InactivityPeriods(new RetentionPeriod($years, RetentionUnit::Years), new RetentionPeriod($notice, RetentionUnit::Days));
    }
}
