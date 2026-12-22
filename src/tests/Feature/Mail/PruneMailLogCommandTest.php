<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Console\Commands\Mail\PruneMailLogCommand;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/**
 * The log of mails sent keeps them as long as «Privacidad» says (core#1140).
 */
final class PruneMailLogCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_deletes_the_mails_past_the_period_whatever_became_of_them(): void
    {
        $this->travelTo('2027-01-15 12:00:00');
        EmailLogModel::factory()->create(['subject' => 'old', 'created_at' => now()->subDays(91)]);
        EmailLogModel::factory()->failed()->create(['subject' => 'old failed', 'created_at' => now()->subYear()]);
        EmailLogModel::factory()->create(['subject' => 'just inside', 'created_at' => now()->subDays(90)->addMinute()]);

        $this->prune();

        $this->assertSame(['just inside'], EmailLogModel::query()->pluck('subject')->all());
    }

    public function test_it_follows_the_period_of_the_site(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::EmailLog, 31));
        EmailLogModel::factory()->create(['created_at' => now()->subDays(32)]);
        EmailLogModel::factory()->create(['subject' => 'kept', 'created_at' => now()->subDays(30)]);

        $this->prune();

        $this->assertSame(['kept'], EmailLogModel::query()->pluck('subject')->all());
    }

    public function test_it_deletes_nothing_while_the_period_cannot_be_read(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        EmailLogModel::factory()->create(['created_at' => now()->subYears(5)]);

        $this->prune();

        $this->assertSame(1, EmailLogModel::query()->count());
    }

    public function test_it_goes_in_batches_and_logs_only_how_many(): void
    {
        $many = PruneMailLogCommand::BATCH + 1;
        $row = EmailLogModel::factory()->make(['created_at' => now()->subYear()])->getAttributes();
        EmailLogModel::query()->insert(array_map(static fn (int $n): array => [...$row, 'id' => sprintf('00000000-0000-7000-8000-%012d', $n)], range(1, $many)));
        $log = Log::spy();

        $this->prune();

        $this->assertSame(0, EmailLogModel::query()->count());
        $log->shouldHaveReceived('info')->once()->with('Mail log pruned', ['deleted' => $many]);
    }

    /** The provider may tell about a mail long after it left */
    public function test_a_notice_about_a_mail_already_deleted_changes_nothing(): void
    {
        EmailLogModel::factory()->create(['message_id' => 'gone', 'created_at' => now()->subYear()]);
        $this->prune();

        app(EmailLogRepositoryInterface::class)->updateStatusByMessageId('gone', EmailStatus::Bounced, ['ana@example.org'], 'late');

        $this->assertSame(0, EmailLogModel::query()->count());
    }

    /** The shortest period allowed never reaches into the month the quota and the statistics count */
    public function test_the_shortest_period_keeps_the_whole_current_month(): void
    {
        // The 31st of a month an hour longer (the clocks went back), at the run of that night
        $this->travelTo('2027-10-31 00:00:00');
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::EmailLog, RetentionPeriodKey::EmailLog->minimum()));
        EmailLogModel::factory()->create(['created_at' => '2027-09-30 22:00:00']);

        $this->prune();

        $this->assertSame(1, EmailLogModel::query()->count());
    }

    public function test_it_runs_every_day(): void
    {
        $event = collect(app(Schedule::class)->events())->first(static fn (Event $event): bool => str_contains((string) $event->command, 'mail:prune-log'));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('0 0 * * *', $event->expression);
    }

    private function prune(): void
    {
        $this->assertSame(0, Artisan::call('mail:prune-log'));
    }
}
