<?php

declare(strict_types=1);

namespace Tests\Feature\PeriodActivities;

use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Domain\PeriodActivities\PeriodActivityRule;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Infrastructure\PeriodActivities\Sources\EventPeriodActivitySource;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Time\StorageTimezoneResolver;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PeriodActivities\PeriodActivitySourceContractTests;
use Tests\Support\Time\UsesUtcStorage;
use Tests\TestCase;

final class EventPeriodActivitySourceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PeriodActivitySourceContractTests;
    use UsesUtcStorage;

    protected function periodActivitySource(): PeriodActivitySourceInterface
    {
        return $this->app->make(EventPeriodActivitySource::class);
    }

    protected function periodActivitySourceOwner(): string
    {
        return 'core';
    }

    protected function createPeriodActivity(DateTimeImmutable $startsAt): string
    {
        return (string) EventModel::factory()->published()->create(['start_date' => $startsAt, 'end_date' => $startsAt->modify('+4 hours')])->id;
    }

    protected function createUncountedPeriodActivity(DateTimeImmutable $startsAt): string
    {
        return (string) EventModel::factory()->draft()->create(['start_date' => $startsAt, 'end_date' => $startsAt->modify('+4 hours')])->id;
    }

    public function test_an_event_is_an_open_activity_whose_people_the_core_does_not_know(): void
    {
        $event = EventModel::factory()->published()->create([
            'title' => 'Jornadas de primavera',
            'start_date' => $this->at('2026-03-14 10:00'),
            'end_date' => $this->at('2026-03-14 20:00'),
            'location' => 'Centro cívico',
        ]);

        $activity = $this->only();

        $this->assertSame('core.event', $this->periodActivitySource()->type());
        $this->assertSame((string) $event->id, $activity->id);
        $this->assertSame(PeriodActivityKind::Event, $activity->kind);
        $this->assertSame('Jornadas de primavera', $activity->title);
        $this->assertSame('Centro cívico', $activity->place);
        $this->assertSame($this->at('2026-03-14 10:00')->getTimestamp(), $activity->startsAt->getTimestamp());
        $this->assertSame($this->at('2026-03-14 20:00')->getTimestamp(), $activity->endsAt?->getTimestamp());
        $this->assertSame(PeriodActivityAccess::Open, $activity->access);
        // Who attended is EventParticipantsInterface's answer, and nobody records who organized it
        $this->assertNull($activity->attendance->people);
        $this->assertNull($activity->volunteers);
        $this->assertNull($activity->eventId);
        $this->assertNull($activity->campaign);
        $this->assertNull($activity->gameSystem);
    }

    /**
     * Storage in Madrid keeps no offset: in the hour that is lived twice in October, 02:30 (summer) to
     * 02:15 (winter) is 45 minutes, and reads back as ending before it starts
     */
    public function test_an_event_stored_across_the_clock_change_has_an_unknown_end_and_costs_no_other_event(): void
    {
        $this->storeInMadrid();
        $night = $this->event(['start_date' => new DateTimeImmutable('2026-10-25 02:30 +02:00'), 'end_date' => new DateTimeImmutable('2026-10-25 02:15 +01:00')]);
        $other = $this->event([]);

        $result = $this->app->make(PeriodActivitiesInterface::class)->activities($this->year())->find('core.event');

        $this->assertTrue($result?->isRead());
        $this->assertSame([(string) $other->id, (string) $night->id], array_map(static fn (PeriodActivityDTO $activity): string => $activity->id, $result->activities));
        $this->assertNotNull($result->activities[0]->endsAt);
        $this->assertNull($result->activities[1]->endsAt);
    }

    public function test_an_event_that_cannot_be_reported_is_named(): void
    {
        $broken = $this->event([]);
        EventModel::query()->whereKey($broken->id)->toBase()->update(['title' => ' ']);

        try {
            $this->periodActivitySource()->activities($this->year());
            $this->fail('An activity needs a title.');
        } catch (InvalidPeriodActivityException $exception) {
            $this->assertSame((string) $broken->id, $exception->activityId);
            $this->assertSame(PeriodActivityRule::BlankTitle, $exception->rule);
        }
    }

    public function test_an_event_without_a_place_has_none(): void
    {
        $this->event(['location' => null]);

        $this->assertNull($this->only()->place);
    }

    /**
     * @return iterable<string, array{?string, ?string, ?int, ?int}>
     */
    public static function prices(): iterable
    {
        yield 'no price at all is free, as its page says' => [null, null, 0, 0];
        yield 'both prices' => ['5.00', '8.50', 500, 850];
        yield 'cents that a float does not hold exactly' => ['19.99', '1.15', 1999, 115];
        yield 'free for members' => ['0.00', '10.00', 0, 1000];
        yield 'only a price for the rest: members pay nothing' => [null, '10.00', 0, 1000];
        yield 'only a price for members: nobody says what the rest pay' => ['5.00', null, 500, null];
    }

    #[DataProvider('prices')]
    public function test_the_price_is_the_one_the_site_shows(?string $member, ?string $nonMember, ?int $memberCents, ?int $nonMemberCents): void
    {
        $this->event(['member_price' => $member, 'non_member_price' => $nonMember]);

        $price = $this->only()->price;

        $this->assertNotNull($price);
        $this->assertSame($memberCents, $price->memberCents);
        $this->assertSame($nonMemberCents, $price->nonMemberCents);
    }

    public function test_a_proposal_counts_only_once_approved(): void
    {
        $dates = ['start_date' => $this->at('2026-05-16 17:00'), 'end_date' => $this->at('2026-05-16 21:00')];
        EventModel::factory()->proposal(ProposalStatus::Draft)->create($dates);
        EventModel::factory()->proposal(ProposalStatus::PendingReview)->create($dates);
        EventModel::factory()->proposal(ProposalStatus::Rejected)->create($dates);
        $approved = EventModel::factory()->proposal(ProposalStatus::Approved)->create($dates);

        $this->assertSame((string) $approved->id, $this->only()->id);
    }

    public function test_events_come_in_the_order_they_start(): void
    {
        $second = $this->event(['start_date' => $this->at('2026-06-01 10:00'), 'end_date' => $this->at('2026-06-01 12:00')]);
        $first = $this->event(['start_date' => $this->at('2026-02-01 10:00'), 'end_date' => $this->at('2026-02-01 12:00')]);

        $this->assertSame(
            [(string) $first->id, (string) $second->id],
            array_map(static fn (PeriodActivityDTO $activity): string => $activity->id, $this->periodActivitySource()->activities($this->year())),
        );
    }

    /** An event that starts in the year belongs to it whole, even when it ends in the next one */
    public function test_a_new_year_party_belongs_to_the_year_it_starts_in_with_utc_storage(): void
    {
        $this->useUtcStorage();
        $party = $this->event(['start_date' => $this->at('2026-12-31 23:30'), 'end_date' => $this->at('2027-01-01 06:00')]);
        // 23:30 UTC of 31 December: already 2027 for people
        $this->event(['start_date' => $this->at('2027-01-01 00:30'), 'end_date' => $this->at('2027-01-01 02:00')]);
        // 23:15 UTC of 31 December 2025: the first quarter of an hour of 2026 for people
        $first = $this->event(['start_date' => $this->at('2026-01-01 00:15'), 'end_date' => $this->at('2026-01-01 02:00')]);

        $result = $this->app->make(PeriodActivitiesInterface::class)->activities($this->year())->find('core.event');

        $this->assertTrue($result?->isRead());
        $this->assertSame([(string) $first->id, (string) $party->id], array_map(static fn (PeriodActivityDTO $activity): string => $activity->id, $result->activities));
        $this->assertSame('UTC', $result->activities[0]->startsAt->getTimezone()->getName());
        $this->assertSame('2025-12-31 23:15', $result->activities[0]->startsAt->format('Y-m-d H:i'));
    }

    private function storeInMadrid(): void
    {
        $this->useUtcStorage();
        DB::table('settings')->where('key', StorageTimezoneResolver::SETTING_KEY)->update(['value' => 'Europe/Madrid']);
        (new StorageTimezoneResolver)->apply($this->app);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function event(array $attributes): EventModel
    {
        return EventModel::factory()->published()->create([
            'start_date' => $this->at('2026-05-16 17:00'),
            'end_date' => $this->at('2026-05-16 21:00'),
            ...$attributes,
        ]);
    }

    private function only(): PeriodActivityDTO
    {
        $activities = $this->periodActivitySource()->activities($this->year());
        $this->assertCount(1, $activities);

        return $activities[0];
    }

    private function year(): ActivityPeriod
    {
        return new ActivityPeriod($this->at('2026-01-01 00:00'), $this->at('2027-01-01 00:00'));
    }

    private function at(string $wallTime): DateTimeImmutable
    {
        return $this->app->make(TimezoneServiceInterface::class)->fromDisplayWallTime($wallTime);
    }
}
