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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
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
    public function when_the_participants_cannot_be_read_nobody_hears_and_the_change_waits_for_the_next_notice(): void
    {
        $ana = UserModel::factory()->create();
        $this->participants = [$ana->id];
        $this->participantsFail = true;
        $event = $this->event();
        $log = Log::spy();

        $event->update(['location' => 'Otro local']);
        $this->runDueJobs();

        Notification::assertNothingSent();
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['event_id' => $event->id]);

        // The next notice still says where it was before the unannounced change
        $this->participantsFail = false;
        $event->update(['start_date' => '2027-01-09 17:00:00']);
        $this->runDueJobs();
        Notification::assertSentTo($ana, EventScheduleChangedNotification::class, fn (EventScheduleChangedNotification $notice): bool => $notice->before->location === 'Local de la asociación'
            && $notice->after->changesFrom($notice->before) === [EventScheduleField::Start, EventScheduleField::Location]);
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
