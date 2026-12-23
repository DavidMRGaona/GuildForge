<?php

declare(strict_types=1);

namespace Tests\Feature\EventChanges;

use App\Application\Calendar\DTOs\CalendarEntryDTO;
use App\Application\EventChanges\Services\EventScheduleNoticesInterface;
use App\Application\EventParticipants\DTOs\EventParticipantsResultDTO;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Domain\EventChanges\EventChangeNoticeRules;
use App\Domain\EventChanges\EventScheduleField;
use App\Infrastructure\Calendar\Sources\EventCalendarSource;
use App\Infrastructure\EventChanges\EventMailSubject;
use App\Infrastructure\EventChanges\Jobs\NotifyEventScheduleChangeJob;
use App\Infrastructure\EventChanges\Models\EventChangeNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\EventScheduleChangedNotification;
use DateTimeInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * Who goes to an event hears when its date, time or place change (core#1027): once, a few minutes
 * after the last edit, with what it was and what it is now.
 */
final class EventScheduleNoticesTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var list<string> */
    private array $participants = [];

    private bool $participantsFail = false;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-02 10:00:00');
        Queue::fake([NotifyEventScheduleChangeJob::class]);
        Notification::fake();

        $this->app->instance(EventParticipantsInterface::class, new readonly class($this) implements EventParticipantsInterface
        {
            public function __construct(private EventScheduleNoticesTest $test) {}

            public function participantsOf(string $eventId): EventParticipantsResultDTO
            {
                return $this->test->participantsResult();
            }
        });
    }

    public function participantsResult(): EventParticipantsResultDTO
    {
        return $this->participantsFail ? EventParticipantsResultDTO::failed() : EventParticipantsResultDTO::read($this->participants, []);
    }

    #[Test]
    public function a_change_of_title_or_description_announces_nothing(): void
    {
        $event = $this->event();

        $event->update(['title' => 'Otro título', 'description' => '<p>Otra descripción</p>']);

        Queue::assertNothingPushed();
        $this->assertSame(0, EventChangeNoticeModel::query()->count());
        $this->assertSame(0, $event->fresh()?->schedule_sequence);
    }

    #[Test]
    public function a_new_date_queues_one_notice_after_the_wait_and_raises_the_sequence(): void
    {
        $event = $this->event();

        $event->update(['start_date' => '2027-01-16 18:00:00', 'end_date' => '2027-01-16 22:00:00']);

        $this->assertSame(1, $event->fresh()?->schedule_sequence);
        Queue::assertPushed(NotifyEventScheduleChangeJob::class, fn (NotifyEventScheduleChangeJob $job): bool => $job->eventId === $event->id
            && $job->delay instanceof DateTimeInterface
            && Carbon::instance($job->delay)->equalTo(now()->addMinutes(EventChangeNoticeRules::WAIT_MINUTES)));

        $notice = EventChangeNoticeModel::query()->findOrFail($event->id);
        $this->assertTrue($notice->notified_start_date->equalTo(Carbon::parse('2027-01-09 18:00:00')));
        $this->assertSame('Local de la asociación', $notice->notified_location);
    }

    #[Test]
    public function a_draft_raises_the_sequence_but_announces_nothing(): void
    {
        $event = $this->event(['is_published' => false]);

        $event->update(['location' => 'Otro local']);

        $this->assertSame(1, $event->fresh()?->schedule_sequence);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function the_people_who_go_hear_what_it_was_and_what_it_is_now(): void
    {
        [$ana, $bea] = UserModel::factory()->count(2)->create()->all();
        $outsider = UserModel::factory()->create();
        $this->participants = [$ana->id, $bea->id];
        $event = $this->event();

        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();

        Notification::assertSentTo([$ana, $bea], EventScheduleChangedNotification::class, fn (EventScheduleChangedNotification $notice): bool => $notice->eventId === $event->id
            && $notice->before->location === 'Local de la asociación'
            && $notice->after->location === 'Otro local'
            && $notice->after->changesFrom($notice->before) === [EventScheduleField::Location]);
        Notification::assertNotSentTo($outsider, EventScheduleChangedNotification::class);

        $notice = EventChangeNoticeModel::query()->findOrFail($event->id);
        $this->assertNull($notice->due_at);
        $this->assertSame('Otro local', $notice->notified_location);
    }

    #[Test]
    public function several_edits_in_a_row_give_a_single_notice_from_the_first_state_to_the_last(): void
    {
        $ana = UserModel::factory()->create();
        $this->participants = [$ana->id];
        $event = $this->event();

        $event->update(['location' => 'Local provisional']);
        Carbon::setTestNow(now()->addMinutes(3));
        $event->update(['location' => 'Local definitivo']);
        Queue::assertPushed(NotifyEventScheduleChangeJob::class, 2);

        // The first job's time comes while the wait started again: it leaves it to the second one
        Carbon::setTestNow(now()->addMinutes(EventChangeNoticeRules::WAIT_MINUTES - 3));
        $this->runJobsDueBy();
        Notification::assertNothingSent();

        Carbon::setTestNow(now()->addMinutes(3));
        $this->runJobsDueBy();

        Notification::assertSentToTimes($ana, EventScheduleChangedNotification::class, 1);
        Notification::assertSentTo($ana, EventScheduleChangedNotification::class, fn (EventScheduleChangedNotification $notice): bool => $notice->before->location === 'Local de la asociación'
            && $notice->after->location === 'Local definitivo');
    }

    #[Test]
    public function a_job_run_twice_sends_once(): void
    {
        $ana = UserModel::factory()->create();
        $this->participants = [$ana->id];
        $event = $this->event();

        $event->update(['location' => 'Otro local']);
        $job = $this->pushedJobs()[0];
        Carbon::setTestNow(now()->addMinutes(EventChangeNoticeRules::WAIT_MINUTES));
        $this->app->call($job->handle(...));
        $this->app->call($job->handle(...));

        Notification::assertSentToTimes($ana, EventScheduleChangedNotification::class, 1);
    }

    #[Test]
    public function edits_that_end_where_they_started_announce_nothing(): void
    {
        $this->participants = [UserModel::factory()->create()->id];
        $event = $this->event();

        $event->update(['location' => 'Otro local']);
        $event->update(['location' => 'Local de la asociación']);
        $this->runDueJobs();

        Notification::assertNothingSent();
    }

    #[Test]
    public function a_quiet_save_announces_nothing_and_later_notices_start_from_it(): void
    {
        $ana = UserModel::factory()->create();
        $this->participants = [$ana->id];
        $event = $this->event();

        app(EventScheduleNoticesInterface::class)->quietly($event->id, fn () => $event->update(['end_date' => '2027-01-09 22:05:00']));

        Queue::assertNothingPushed();
        $this->assertSame(1, $event->fresh()?->schedule_sequence);

        // Only the next save was quiet
        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();

        Notification::assertSentTo($ana, EventScheduleChangedNotification::class, fn (EventScheduleChangedNotification $notice): bool => $notice->after->changesFrom($notice->before) === [EventScheduleField::Location]);
    }

    #[Test]
    public function a_quiet_save_never_holds_back_a_notice_already_waiting(): void
    {
        $ana = UserModel::factory()->create();
        $this->participants = [$ana->id];
        $event = $this->event();

        $event->update(['location' => 'Otro local']);
        app(EventScheduleNoticesInterface::class)->quietly($event->id, fn () => $event->update(['end_date' => '2027-01-09 22:05:00']));
        Queue::assertPushed(NotifyEventScheduleChangeJob::class, 1);

        $this->runDueJobs();

        // What is announced is true now, the quiet change included
        Notification::assertSentTo($ana, EventScheduleChangedNotification::class, fn (EventScheduleChangedNotification $notice): bool => $notice->after->changesFrom($notice->before) === [EventScheduleField::End, EventScheduleField::Location]);
    }

    #[Test]
    public function a_quiet_save_is_logged_without_the_values(): void
    {
        $actor = UserModel::factory()->create();
        $this->actingAs($actor);
        $event = $this->event();
        $log = Log::spy();

        app(EventScheduleNoticesInterface::class)->quietly($event->id, fn () => $event->update(['location' => 'Otro local']));

        $log->shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context === ['actor_id' => $actor->id, 'event_id' => $event->id]);
    }

    #[Test]
    public function nobody_hears_about_an_event_that_has_ended_or_was_unpublished_meanwhile(): void
    {
        $this->participants = [UserModel::factory()->create()->id];
        $ended = $this->event();
        $unpublished = $this->event();

        $ended->update(['location' => 'Otro local']);
        $unpublished->update(['location' => 'Otro local']);
        $unpublished->update(['is_published' => false]);
        Carbon::setTestNow('2027-01-10 10:00:00');
        $this->runDueJobs();

        Notification::assertNothingSent();
    }

    #[Test]
    public function an_event_that_already_ended_announces_nothing(): void
    {
        $event = $this->event(['start_date' => '2026-12-01 18:00:00', 'end_date' => '2026-12-01 22:00:00']);

        $event->update(['location' => 'Otro local']);

        Queue::assertNothingPushed();
    }

    #[Test]
    public function when_the_participants_cannot_be_read_the_notice_is_tried_again_until_they_can(): void
    {
        $ana = UserModel::factory()->create();
        $this->participants = [$ana->id];
        $this->participantsFail = true;
        $event = $this->event();

        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();
        $this->runNextRetry($event);

        Notification::assertNothingSent();
        $this->assertCount(3, $this->pushedJobs());

        $this->participantsFail = false;
        $this->runNextRetry($event);

        Notification::assertSentToTimes($ana, EventScheduleChangedNotification::class, 1);
        Notification::assertSentTo($ana, EventScheduleChangedNotification::class, fn (EventScheduleChangedNotification $notice): bool => $notice->before->location === 'Local de la asociación'
            && $notice->after->location === 'Otro local');
        $this->assertNull(EventChangeNoticeModel::query()->findOrFail($event->id)->due_at);

        // Neither the tries already run nor a later one says it again
        Carbon::setTestNow(now()->addDay());
        $this->runJobsDueBy();
        Notification::assertSentToTimes($ana, EventScheduleChangedNotification::class, 1);
        $this->assertCount(3, $this->pushedJobs());
    }

    #[Test]
    public function a_retry_is_queued_for_when_it_is_due_with_its_number(): void
    {
        $this->participantsFail = true;
        $event = $this->event();
        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();

        $retry = $this->pushedJobs()[1];
        $dueAt = now()->addMinutes(EventChangeNoticeRules::RETRY_MINUTES[0]);

        $this->assertSame(1, $retry->retry);
        $this->assertInstanceOf(DateTimeInterface::class, $retry->delay);
        $this->assertTrue(Carbon::instance($retry->delay)->equalTo($dueAt));
        $this->assertTrue(EventChangeNoticeModel::query()->findOrFail($event->id)->due_at?->equalTo($dueAt));
    }

    #[Test]
    public function a_change_made_while_a_retry_waits_goes_with_it_in_one_notice(): void
    {
        $ana = UserModel::factory()->create();
        $this->participants = [$ana->id];
        $this->participantsFail = true;
        $event = $this->event();
        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();

        $this->participantsFail = false;
        Carbon::setTestNow(now()->addMinutes(EventChangeNoticeRules::RETRY_MINUTES[0] - 1));
        $event->update(['start_date' => '2027-01-09 17:00:00']);
        // The retry's time comes, but the edit started the wait again
        Carbon::setTestNow(now()->addMinute());
        $this->runJobsDueBy();
        Notification::assertNothingSent();

        $this->runDueJobs();

        Notification::assertSentToTimes($ana, EventScheduleChangedNotification::class, 1);
        Notification::assertSentTo($ana, EventScheduleChangedNotification::class, fn (EventScheduleChangedNotification $notice): bool => $notice->before->location === 'Local de la asociación'
            && $notice->after->changesFrom($notice->before) === [EventScheduleField::Start, EventScheduleField::Location]);
    }

    #[Test]
    public function a_change_starts_the_count_of_retries_again(): void
    {
        $this->participantsFail = true;
        $event = $this->event();
        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();
        $this->runNextRetry($event);

        $event->update(['location' => 'Un tercer local']);
        $this->runDueJobs();

        $this->assertSame([0, 1, 2, 0, 1], array_map(static fn (NotifyEventScheduleChangeJob $job): int => $job->retry, $this->pushedJobs()));
    }

    #[Test]
    public function a_quiet_save_while_a_retry_waits_never_drops_the_change(): void
    {
        $ana = UserModel::factory()->create();
        $this->participants = [$ana->id];
        $this->participantsFail = true;
        $event = $this->event();
        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();

        $this->participantsFail = false;
        app(EventScheduleNoticesInterface::class)->quietly($event->id, fn () => $event->update(['end_date' => '2027-01-09 22:05:00']));
        $this->runNextRetry($event);

        Notification::assertSentToTimes($ana, EventScheduleChangedNotification::class, 1);
    }

    #[Test]
    public function an_event_put_back_as_it_was_while_a_retry_waits_announces_nothing(): void
    {
        $this->participants = [UserModel::factory()->create()->id];
        $this->participantsFail = true;
        $event = $this->event();
        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();

        $this->participantsFail = false;
        $event->update(['location' => 'Local de la asociación']);
        $this->runDueJobs();

        Notification::assertNothingSent();
        $this->assertNull(EventChangeNoticeModel::query()->findOrFail($event->id)->due_at);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function eventsNobodyHearsAbout(): array
    {
        return [
            'ended' => [['end_date' => '2027-01-02 10:12:00'], 'event_ended'],
            'unpublished' => [['is_published' => false], 'event_unpublished'],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[Test]
    #[DataProvider('eventsNobodyHearsAbout')]
    public function a_retry_gives_up_on_an_event_nobody_should_hear_about_any_more(array $change, string $reason): void
    {
        $this->participants = [UserModel::factory()->create()->id];
        $this->participantsFail = true;
        $event = $this->event();
        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();
        EventModel::query()->whereKey($event->id)->toBase()->update($change);
        $this->participantsFail = false;
        $log = Log::spy();

        $this->runNextRetry($event);

        Notification::assertNothingSent();
        $this->assertCount(2, $this->pushedJobs());
        $this->assertNull(EventChangeNoticeModel::query()->findOrFail($event->id)->due_at);
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['event_id' => $event->id, 'reason' => $reason]);
    }

    #[Test]
    public function a_retry_of_a_deleted_event_does_nothing(): void
    {
        $this->participantsFail = true;
        $event = $this->event();
        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();
        $event->delete();
        $this->participantsFail = false;

        Carbon::setTestNow(now()->addMinutes(EventChangeNoticeRules::RETRY_MINUTES[0]));
        $this->runJobsDueBy();

        Notification::assertNothingSent();
        $this->assertCount(2, $this->pushedJobs());
    }

    #[Test]
    public function a_module_broken_for_good_is_tried_for_about_a_week_and_logged_once_a_day(): void
    {
        $ana = UserModel::factory()->create();
        $this->participants = [$ana->id];
        $this->participantsFail = true;
        $event = $this->event(['start_date' => '2027-03-01 18:00:00', 'end_date' => '2027-03-01 22:00:00']);
        $started = now();
        $reasons = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $line) use (&$reasons): void {
            $reasons[] = (string) ($line->context['reason'] ?? '');
        });
        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();

        for ($retry = 1; $retry <= EventChangeNoticeRules::MAX_RETRIES; $retry++) {
            $this->assertNotNull(EventChangeNoticeModel::query()->findOrFail($event->id)->due_at, "Retry {$retry} is waiting.");
            $this->runNextRetry($event);
        }

        $this->assertNull(EventChangeNoticeModel::query()->findOrFail($event->id)->due_at);
        $this->assertCount(1 + EventChangeNoticeRules::MAX_RETRIES, $this->pushedJobs());
        $days = $started->diffInDays(now());
        $this->assertGreaterThan(6, $days);
        $this->assertLessThan(8, $days);
        Notification::assertNothingSent();

        $reasons = array_count_values($reasons);
        $this->assertSame(1, $reasons['retries_exhausted']);
        $this->assertGreaterThan(5, $reasons['participants_unreadable']);
        $this->assertLessThan(9, $reasons['participants_unreadable']);

        // As before, a later change still carries the one nobody heard about
        $this->participantsFail = false;
        $event->update(['start_date' => '2027-03-01 17:00:00']);
        $this->runDueJobs();
        Notification::assertSentTo($ana, EventScheduleChangedNotification::class, fn (EventScheduleChangedNotification $notice): bool => $notice->before->location === 'Local de la asociación'
            && $notice->after->changesFrom($notice->before) === [EventScheduleField::Start, EventScheduleField::Location]);
    }

    /** Queued by the version before the retries, read by this one */
    #[Test]
    public function a_job_queued_before_there_were_retries_still_runs(): void
    {
        $job = new NotifyEventScheduleChangeJob('01a24f6f-e672-7824-b992-333342ea5d39', '2027-01-02T10:10:00+00:00');
        $values = $job->__serialize();
        unset($values['retry']);

        $old = (new ReflectionClass(NotifyEventScheduleChangeJob::class))->newInstanceWithoutConstructor();
        $old->__unserialize($values);

        $this->assertSame(0, $old->retry);
    }

    #[Test]
    public function nothing_is_announced_while_impersonating(): void
    {
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->allows('isActive')->andReturnTrue();
        $this->app->instance(ImpersonationContextInterface::class, $context);
        $event = $this->event();

        $event->update(['location' => 'Otro local']);

        Queue::assertNothingPushed();
        $this->assertSame(0, EventChangeNoticeModel::query()->count());
    }

    #[Test]
    public function deleting_an_event_forgets_who_muted_it(): void
    {
        $event = $this->event();
        $mutes = Mockery::spy(MailSubjectMuteServiceInterface::class);
        $this->app->instance(MailSubjectMuteServiceInterface::class, $mutes);

        $event->delete();

        $mutes->shouldHaveReceived('forgetSubject')->with(EventMailSubject::TYPE, $event->id)->once();
    }

    #[Test]
    public function the_calendar_entry_carries_the_sequence_and_the_last_change(): void
    {
        $event = $this->event();
        Carbon::setTestNow('2027-01-03 12:00:00');
        $event->update(['location' => 'Otro local']);

        $entry = app(EventCalendarSource::class)->findEntry($event->id);

        $this->assertInstanceOf(CalendarEntryDTO::class, $entry);
        $this->assertSame(1, $entry->sequence);
        $this->assertNotNull($entry->lastModified);
        $this->assertTrue(Carbon::instance($entry->lastModified)->equalTo(Carbon::parse('2027-01-03 12:00:00')));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function event(array $attributes = []): EventModel
    {
        return EventModel::factory()->create([
            'title' => 'Partida de presentación',
            'is_published' => true,
            'start_date' => '2027-01-09 18:00:00',
            'end_date' => '2027-01-09 22:00:00',
            'location' => 'Local de la asociación',
            ...$attributes,
        ]);
    }

    /**
     * @return list<NotifyEventScheduleChangeJob>
     */
    private function pushedJobs(): array
    {
        /** @var list<NotifyEventScheduleChangeJob> $jobs */
        $jobs = Queue::pushed(NotifyEventScheduleChangeJob::class)->values()->all();

        return $jobs;
    }

    /** Lets the wait pass and runs every queued notice job whose time has come. */
    private function runDueJobs(): void
    {
        Carbon::setTestNow(now()->addMinutes(EventChangeNoticeRules::WAIT_MINUTES));
        $this->runJobsDueBy();
    }

    /** Moves on to when the event's next try is due and runs it. */
    private function runNextRetry(EventModel $event): void
    {
        $dueAt = EventChangeNoticeModel::query()->findOrFail($event->id)->due_at;
        $this->assertInstanceOf(Carbon::class, $dueAt);
        Carbon::setTestNow($dueAt);
        $this->runJobsDueBy();
    }

    /** Runs every queued notice job whose time has come by now, as the worker would; a job may run again. */
    private function runJobsDueBy(): void
    {
        foreach ($this->pushedJobs() as $job) {
            if (! $job->delay instanceof DateTimeInterface || ! now()->lessThan($job->delay)) {
                $this->app->call($job->handle(...));
            }
        }
    }
}
