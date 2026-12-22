<?php

declare(strict_types=1);

namespace Tests\Unit\Application\PeriodActivities;

use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityCampaignDTO;
use App\Application\PeriodActivities\DTOs\ActivityGameSystemDTO;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\ActivityPriceDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Domain\PeriodActivities\PeriodActivityRule;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PeriodActivityDTOsTest extends TestCase
{
    private const string ANA = '01a24f6f-e672-7824-b992-333342ea5d39';

    private const string LUIS = '01a24f6f-e672-7824-b992-333342ea5d40';

    public function test_people_are_accounts_once_each_in_lower_case_plus_guests_and_unidentified_people(): void
    {
        $people = new ActivityPeopleDTO([self::ANA, strtoupper(self::ANA), self::LUIS], guests: 3, unidentified: 2);

        $this->assertSame([self::ANA, self::LUIS], $people->userIds);
        $this->assertSame(3, $people->guests);
        $this->assertSame(2, $people->unidentified);
        $this->assertSame(7, $people->count());
    }

    public function test_nobody_is_a_known_zero(): void
    {
        $attendance = ActivityAttendanceDTO::actual(new ActivityPeopleDTO);

        $this->assertTrue($attendance->isKnown());
        $this->assertSame(0, $attendance->people->count());
    }

    public function test_unknown_attendance_has_no_figure_at_all(): void
    {
        $attendance = ActivityAttendanceDTO::unknown();

        $this->assertFalse($attendance->isKnown());
        $this->assertSame(AttendanceBasis::Unknown, $attendance->basis);
        $this->assertNull($attendance->people);
    }

    public function test_attendance_says_how_it_was_counted(): void
    {
        $people = new ActivityPeopleDTO([self::ANA]);

        $this->assertSame(AttendanceBasis::Actual, ActivityAttendanceDTO::actual($people)->basis);
        $this->assertSame(AttendanceBasis::ConfirmedRegistrations, ActivityAttendanceDTO::confirmedRegistrations($people)->basis);
        $this->assertSame($people, ActivityAttendanceDTO::confirmedRegistrations($people)->people);
    }

    public function test_an_activity_is_free_only_when_both_prices_are_known_to_be_zero(): void
    {
        $this->assertTrue(ActivityPriceDTO::free()->isFree());
        $this->assertTrue((new ActivityPriceDTO(0, 0))->isFree());
        $this->assertFalse((new ActivityPriceDTO(0, 1000))->isFree());
        $this->assertFalse((new ActivityPriceDTO(0, null))->isFree());
        $this->assertFalse((new ActivityPriceDTO(null, 0))->isFree());
    }

    public function test_a_price_keeps_which_side_is_unknown(): void
    {
        $price = new ActivityPriceDTO(memberCents: 500, nonMemberCents: null);

        $this->assertSame(500, $price->memberCents);
        $this->assertNull($price->nonMemberCents);
    }

    public function test_an_activity_keeps_what_it_is_given(): void
    {
        $activity = $this->activity([
            'eventId' => strtoupper(self::LUIS),
            'place' => '  Local social ',
            'campaign' => new ActivityCampaignDTO('c-1', 'La Marca del Este'),
            'gameSystem' => new ActivityGameSystemDTO('pf2', 'Pathfinder 2'),
            'price' => ActivityPriceDTO::free(),
            'access' => PeriodActivityAccess::MembersOnly,
        ]);

        $this->assertSame(self::ANA, $activity->id);
        $this->assertSame('Sesión 3', $activity->title);
        $this->assertSame('Local social', $activity->place);
        $this->assertSame(self::LUIS, $activity->eventId);
        $this->assertSame('La Marca del Este', $activity->campaign?->title);
        $this->assertSame('Pathfinder 2', $activity->gameSystem?->name);
        $this->assertSame(PeriodActivityAccess::MembersOnly, $activity->access);
    }

    public function test_an_activity_keeps_its_instants_in_the_storage_zone(): void
    {
        $start = new DateTimeImmutable('2026-03-14 10:00', new DateTimeZone('Pacific/Auckland'));

        $activity = $this->activity(['startsAt' => $start, 'endsAt' => $start]);

        $this->assertSame(date_default_timezone_get(), $activity->startsAt->getTimezone()->getName());
        $this->assertSame(date_default_timezone_get(), $activity->endsAt?->getTimezone()->getName());
        $this->assertSame($start->getTimestamp(), $activity->startsAt->getTimestamp());
    }

    public function test_what_the_source_does_not_know_is_null(): void
    {
        $activity = $this->activity(['volunteers' => null, 'place' => ' ']);

        $this->assertNull($activity->volunteers);
        $this->assertNull($activity->place);
        $this->assertNull($activity->price);
        $this->assertNull($activity->access);
        $this->assertNull($activity->gameSystem);
        $this->assertNull($activity->campaign);
        $this->assertNull($activity->eventId);
    }

    /**
     * @return iterable<string, array{Closure(): mixed, PeriodActivityRule}>
     */
    public static function brokenValues(): iterable
    {
        yield 'an account that is not a UUID' => [static fn (): mixed => new ActivityPeopleDTO(['ana@example.test']), PeriodActivityRule::InvalidAccountId];
        yield 'negative guests' => [static fn (): mixed => new ActivityPeopleDTO(guests: -1), PeriodActivityRule::NegativePeople];
        yield 'negative unidentified people' => [static fn (): mixed => new ActivityPeopleDTO(unidentified: -1), PeriodActivityRule::NegativePeople];
        yield 'a negative price for members' => [static fn (): mixed => new ActivityPriceDTO(-1, 0), PeriodActivityRule::NegativePrice];
        yield 'a negative price for the rest' => [static fn (): mixed => new ActivityPriceDTO(0, -1), PeriodActivityRule::NegativePrice];
        yield 'a price nobody knows' => [static fn (): mixed => new ActivityPriceDTO(null, null), PeriodActivityRule::NoKnownPrice];
        yield 'a campaign without a title' => [static fn (): mixed => new ActivityCampaignDTO('c-1', ' '), PeriodActivityRule::BlankCampaignTitle];
        yield 'a campaign without a stable id' => [static fn (): mixed => new ActivityCampaignDTO('La Marca del Este', 'La Marca del Este'), PeriodActivityRule::UnstableCampaignId];
        yield 'a game system without a name' => [static fn (): mixed => new ActivityGameSystemDTO('pf2', ''), PeriodActivityRule::BlankGameSystemName];
        yield 'a game system without a stable id' => [static fn (): mixed => new ActivityGameSystemDTO('', 'Pathfinder 2'), PeriodActivityRule::UnstableGameSystemId];
        yield 'an activity without a stable id' => [static fn (): mixed => self::activity(['id' => 'Sesión 3']), PeriodActivityRule::UnstableId];
        yield 'an activity without a title' => [static fn (): mixed => self::activity(['title' => "\n "]), PeriodActivityRule::BlankTitle];
        yield 'an activity that ends before it starts' => [static fn (): mixed => self::activity(['endsAt' => new DateTimeImmutable('2026-03-14 09:59')]), PeriodActivityRule::EndsBeforeStart];
        yield 'an activity of something that is not an event' => [static fn (): mixed => self::activity(['eventId' => 'rol-navideno']), PeriodActivityRule::InvalidEventId];
        yield 'an event inside an event' => [static fn (): mixed => self::activity(['kind' => PeriodActivityKind::Event, 'eventId' => self::LUIS]), PeriodActivityRule::EventInsideEvent];
    }

    /**
     * @param  Closure(): mixed  $build
     */
    #[DataProvider('brokenValues')]
    public function test_a_value_that_breaks_the_contract_is_refused_naming_the_rule(Closure $build, PeriodActivityRule $rule): void
    {
        try {
            $build();
            $this->fail('It breaks the contract.');
        } catch (InvalidPeriodActivityException $exception) {
            $this->assertSame($rule, $exception->rule);
        }
    }

    /** A price or some people do not know which activity they are for: locate() tells */
    public function test_a_broken_value_is_located_in_its_activity(): void
    {
        try {
            PeriodActivityDTO::locate(strtoupper(self::ANA), static fn (): PeriodActivityDTO => self::activity(['price' => new ActivityPriceDTO(-1, 0)]));
            $this->fail('It breaks the contract.');
        } catch (InvalidPeriodActivityException $exception) {
            $this->assertSame(self::ANA, $exception->activityId);
            $this->assertSame(PeriodActivityRule::NegativePrice, $exception->rule);
            $this->assertNull($exception->causedBy);
        }
    }

    public function test_anything_else_that_fails_while_building_an_activity_is_located_too(): void
    {
        try {
            PeriodActivityDTO::locate(self::ANA, static fn (): PeriodActivityDTO => throw new RuntimeException('ana@example.test'));
            $this->fail('It throws.');
        } catch (InvalidPeriodActivityException $exception) {
            $this->assertSame(self::ANA, $exception->activityId);
            $this->assertNull($exception->rule);
            $this->assertSame(RuntimeException::class, $exception->causedBy);
            $this->assertStringNotContainsString('ana@example.test', $exception->getMessage());
        }
    }

    /** An id that is not stable may be a title: it never goes on */
    public function test_an_unstable_id_is_not_repeated(): void
    {
        try {
            PeriodActivityDTO::locate('Cena con Ana', static fn (): PeriodActivityDTO => self::activity(['id' => 'Cena con Ana']));
            $this->fail('It breaks the contract.');
        } catch (InvalidPeriodActivityException $exception) {
            $this->assertNull($exception->activityId);
            $this->assertStringNotContainsString('Ana', $exception->getMessage());
        }
    }

    public function test_locate_gives_the_activity_built(): void
    {
        $activity = self::activity();

        $this->assertSame($activity, PeriodActivityDTO::locate(self::ANA, static fn (): PeriodActivityDTO => $activity));
    }

    public function test_an_activity_may_have_an_unknown_end(): void
    {
        $activity = self::activity(['endsAt' => null]);

        $this->assertNull($activity->endsAt);
        $this->assertNull($activity->withPeople($activity->attendance, null)->endsAt);
    }

    public function test_dumping_people_never_shows_their_ids(): void
    {
        $people = new ActivityPeopleDTO([self::ANA, self::LUIS], guests: 3);

        $this->assertStringNotContainsString(self::ANA, print_r($people, true));
        $this->assertStringNotContainsString(self::ANA, print_r(self::activity(['id' => '1', 'volunteers' => $people]), true));
        $this->assertSame(['userIds' => '[2 hidden]', 'guests' => 3, 'unidentified' => 0], $people->__debugInfo());
    }

    /**
     * @return iterable<string, array{Closure(mixed): mixed}>
     */
    public static function waysToStoreThem(): iterable
    {
        yield 'serialize, as a queue or the cache does' => [serialize(...)];
        yield 'JSON, as a log or a column does' => [static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR)];
    }

    /**
     * @param  Closure(mixed): mixed  $store
     */
    #[DataProvider('waysToStoreThem')]
    public function test_people_refuse_to_be_stored_even_inside_an_activity(Closure $store): void
    {
        foreach ([new ActivityPeopleDTO([self::ANA]), self::activity(['volunteers' => new ActivityPeopleDTO([self::ANA])])] as $value) {
            try {
                $store($value);
                $this->fail('Only totals are stored.');
            } catch (LogicException $exception) {
                $this->assertStringNotContainsString(self::ANA, $exception->getMessage());
            }
        }
    }

    /**
     * An exception may end up in a trace or a log: it never repeats the account given
     */
    public function test_a_refused_account_is_not_repeated_in_the_message(): void
    {
        try {
            new ActivityPeopleDTO(['ana@example.test']);
            $this->fail('An email is not an account id.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString('ana@example.test', $exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private static function activity(array $changes = []): PeriodActivityDTO
    {
        return new PeriodActivityDTO(...[
            'id' => self::ANA,
            'kind' => PeriodActivityKind::CampaignSession,
            'title' => ' Sesión 3 ',
            'startsAt' => new DateTimeImmutable('2026-03-14 10:00'),
            'endsAt' => new DateTimeImmutable('2026-03-14 14:00'),
            'attendance' => ActivityAttendanceDTO::unknown(),
            'volunteers' => new ActivityPeopleDTO,
            ...$changes,
        ]);
    }
}
