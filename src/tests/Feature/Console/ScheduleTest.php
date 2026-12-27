<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Infrastructure\Updates\Jobs\CheckModuleUpdatesJob;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

final class ScheduleTest extends TestCase
{
    public function test_module_update_check_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(
            fn (Event $event): bool => $event->description === CheckModuleUpdatesJob::class
                && $event->expression === '0 4 * * *'
        ));
    }

    public function test_failed_jobs_are_pruned_daily_after_14_days(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(
            fn (Event $event): bool => str_contains($event->command ?? '', 'queue:prune-failed --hours=336')
                && $event->expression === '0 0 * * *'
        ));
    }

    public function test_daily_mail_digests_are_asked_for_every_hour(): void
    {
        $events = collect(app(Schedule::class)->events());

        // Hourly, so the digest hour of the display zone is honoured whatever the scheduler zone
        $this->assertTrue($events->contains(
            fn (Event $event): bool => str_contains($event->command ?? '', 'mail:send-digests')
                && $event->expression === '5 * * * *'
        ));
    }

    public function test_old_rejected_proposals_are_purged_daily(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(
            fn (Event $event): bool => str_contains($event->command ?? '', 'proposals:purge-rejected')
                && $event->expression === '0 0 * * *'
        ));
    }

    public function test_server_error_notices_are_swept_every_five_minutes(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(
            fn (Event $event): bool => str_contains($event->command ?? '', 'system-errors:notify')
                && $event->expression === '*/5 * * * *'
                && $event->withoutOverlapping
        ));
    }

    public function test_the_server_errors_summary_goes_daily_at_the_display_zones_hour(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(
            fn (Event $event): bool => str_contains($event->command ?? '', 'system-errors:summarize')
                && $event->expression === '0 9 * * *'
                && $event->timezone === config('app.display_timezone')
        ));
    }

    public function test_old_server_errors_are_pruned_daily(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(
            fn (Event $event): bool => str_contains($event->command ?? '', 'system-errors:prune')
                && $event->expression === '0 0 * * *'
        ));
    }

    public function test_expired_links_to_reset_a_password_are_cleared_daily(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(
            fn (Event $event): bool => str_contains($event->command ?? '', 'auth:clear-resets')
                && $event->expression === '0 0 * * *'
        ));
    }

    public function test_what_expired_in_the_cache_is_deleted_daily(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(
            fn (Event $event): bool => str_contains($event->command ?? '', 'cache:prune-expired')
                && $event->expression === '0 0 * * *'
        ));
    }
}
