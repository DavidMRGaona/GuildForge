<?php

declare(strict_types=1);

namespace Tests\Feature\SystemErrors;

use App\Application\SystemErrors\Services\SystemErrorNoticesInterface;
use App\Application\SystemErrors\Services\SystemErrorRecorderInterface;
use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Domain\SystemErrors\Enums\SystemErrorNotice;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Domain\SystemErrors\SystemErrorRules;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\SystemErrorModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\SystemErrors\ManySystemErrorsNotification;
use App\Notifications\SystemErrors\SystemErrorNotification;
use App\Notifications\SystemErrors\SystemErrorsSummaryNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\SystemErrors\InteractsWithSystemErrors;
use Tests\TestCase;

/**
 * Notices about server errors (core#955): sent by the sweep, once per new or returned error, with an
 * hourly limit, plus a daily summary of the open ones still happening. Never the error's message.
 */
final class SystemErrorNoticesTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use InteractsWithSystemErrors;
    use RefreshDatabase;

    private const string SECRET = 'secret@example.com';

    private UserModel $watcher;

    private UserModel $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearSystemErrors();
        Notification::fake();
        $this->watcher = $this->editorWithPermissions([SystemErrorsInterface::PERMISSION]);
        $this->other = UserModel::factory()->editor()->create();
    }

    public function test_a_new_error_is_told_once_and_its_repetitions_are_not(): void
    {
        $this->recorder()->reported($this->failure());
        $this->recorder()->reported($this->failure());

        $sweep = $this->notices()->sendPending();
        $this->notices()->sendPending();
        $this->recorder()->reported($this->failure());
        $this->notices()->sendPending();

        $this->assertSame(1, $sweep->told);
        $this->assertSame(3, $this->only()->occurrences);
        Notification::assertSentToTimes($this->watcher, SystemErrorNotification::class, 1);
        Notification::assertNotSentTo($this->other, SystemErrorNotification::class);
        Notification::assertSentTo($this->watcher, SystemErrorNotification::class, function (SystemErrorNotification $notice): bool {
            $mail = (string) json_encode($notice->toMail($this->watcher)->toArray(), JSON_UNESCAPED_UNICODE);
            $site = (string) json_encode($notice->toSiteNotification($this->watcher), JSON_UNESCAPED_SLASHES);

            return ! $notice->returned
                && $notice->error->exceptionClass === RuntimeException::class
                && $notice->error->module === 'core'
                && ! str_contains($mail.$site, 'secret')
                && str_contains($mail, 'SystemErrorNoticesTest')
                && str_contains($site, '/admin/errores')
                && $notice->mailCategory() === CoreMailCategories::SYSTEM_ERRORS;
        });
    }

    public function test_a_resolved_error_that_comes_back_is_told_again(): void
    {
        $this->recorder()->reported($this->failure());
        $this->notices()->sendPending();
        $this->assertTrue(app(SystemErrorsInterface::class)->markResolved($this->only()->id));

        $this->recorder()->reported($this->failure());
        $this->notices()->sendPending();

        Notification::assertSentToTimes($this->watcher, SystemErrorNotification::class, 2);
        Notification::assertSentTo($this->watcher, SystemErrorNotification::class, static fn (SystemErrorNotification $notice): bool => $notice->returned);
        $this->assertSame(SystemErrorStatus::Open, $this->only()->status);
    }

    public function test_past_the_hourly_limit_one_notice_covers_the_rest(): void
    {
        $this->pending(SystemErrorRules::NOTICES_PER_HOUR + 3);

        $sweep = $this->notices()->sendPending();

        $this->assertSame(SystemErrorRules::NOTICES_PER_HOUR, $sweep->told);
        $this->assertSame(3, $sweep->grouped);
        $this->assertTrue($sweep->groupedNotice);
        Notification::assertSentToTimes($this->watcher, SystemErrorNotification::class, SystemErrorRules::NOTICES_PER_HOUR);
        Notification::assertSentToTimes($this->watcher, ManySystemErrorsNotification::class, 1);
        Notification::assertSentTo($this->watcher, ManySystemErrorsNotification::class, function (ManySystemErrorsNotification $notice): bool {
            $mail = (string) json_encode($notice->toMail($this->watcher)->toArray(), JSON_UNESCAPED_UNICODE);

            return $notice->errors === 3
                && str_contains($mail, 'al menos 3 errores nuevos')
                && str_contains($mail, '\"Errores\"');
        });
        $this->assertSame(0, SystemErrorModel::query()->whereNotNull('pending_notice')->count());

        // More within the hour: no notice one by one, and no second «many» notice
        $this->pending(2);
        $later = $this->notices()->sendPending();

        $this->assertSame(0, $later->told);
        $this->assertSame(2, $later->grouped);
        $this->assertFalse($later->groupedNotice);
        Notification::assertSentToTimes($this->watcher, ManySystemErrorsNotification::class, 1);
    }

    public function test_errors_covered_only_by_the_grouped_notice_are_named_in_the_next_summary(): void
    {
        $this->pending(SystemErrorRules::NOTICES_PER_HOUR + 2);
        $this->notices()->sendPending();

        $this->assertSame(2, $this->notices()->sendSummary());
        Notification::assertSentTo($this->watcher, SystemErrorsSummaryNotification::class, static fn (SystemErrorsSummaryNotification $notice): bool => $notice->errors === 2
            && $notice->times === 2
            && $notice->listed[0]->times === 1);
        // Told: not again tomorrow unless they happen again
        $this->assertSame(0, $this->notices()->sendSummary());
    }

    public function test_the_hourly_limit_counts_only_the_last_hour(): void
    {
        $this->pending(SystemErrorRules::NOTICES_PER_HOUR);
        $this->notices()->sendPending();

        Carbon::setTestNow(Carbon::now()->addMinutes(61));
        try {
            $this->pending(1);
            $sweep = $this->notices()->sendPending();
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(1, $sweep->told);
        Notification::assertNotSentTo($this->watcher, ManySystemErrorsNotification::class);
    }

    public function test_an_error_resolved_before_the_sweep_is_not_told(): void
    {
        $this->recorder()->reported(new RuntimeException('failed'));
        app(SystemErrorsInterface::class)->markResolved($this->only()->id);

        $this->assertSame(0, $this->notices()->sendPending()->told);
        Notification::assertNothingSent();
    }

    public function test_the_notice_is_not_delivered_once_the_permission_is_gone(): void
    {
        $this->recorder()->reported(new RuntimeException('failed'));
        $this->notices()->sendPending();

        $notice = null;
        Notification::assertSentTo($this->watcher, SystemErrorNotification::class, static function (SystemErrorNotification $sent) use (&$notice): bool {
            $notice = $sent;

            return true;
        });
        $this->assertInstanceOf(SystemErrorNotification::class, $notice);
        $this->assertTrue($notice->shouldSend($this->watcher, 'mail'));
        $this->assertFalse($notice->shouldSend($this->other, 'mail'));
    }

    public function test_the_daily_summary_lists_open_errors_that_happened_again(): void
    {
        $this->recorder()->reported($this->failure('repeated'));
        $this->recorder()->reported(new \LogicException('once'));
        $this->notices()->sendPending();
        $this->recorder()->reported($this->failure('repeated'));
        $this->recorder()->reported($this->failure('repeated'));

        $this->assertSame(1, $this->notices()->sendSummary());
        // Nothing happened again since
        $this->assertSame(0, $this->notices()->sendSummary());

        Notification::assertSentToTimes($this->watcher, SystemErrorsSummaryNotification::class, 1);
        Notification::assertSentTo($this->watcher, SystemErrorsSummaryNotification::class, function (SystemErrorsSummaryNotification $notice): bool {
            $line = $notice->listed[0];
            $mail = (string) json_encode($notice->toMail($this->watcher)->toArray(), JSON_UNESCAPED_UNICODE);

            return $notice->errors === 1
                && $notice->times === 2
                && $line->exceptionClass === RuntimeException::class
                && $line->times === 2
                && $line->total === 3
                && ! str_contains($mail, 'repeated');
        });
    }

    public function test_ignored_and_resolved_errors_stay_out_of_the_summary(): void
    {
        $this->recorder()->reported($this->failure());
        app(SystemErrorsInterface::class)->ignore($this->only()->id);
        $this->recorder()->reported($this->failure());

        $this->assertSame(0, $this->notices()->sendSummary());
        Notification::assertNothingSent();
    }

    public function test_the_summary_lists_the_most_repeated_and_counts_the_rest(): void
    {
        $this->pending(SystemErrorRules::SUMMARY_LINES + 2, ['occurrences' => 3, 'summarized_occurrences' => 1, 'pending_notice' => null]);
        SystemErrorModel::query()->orderBy('id')->limit(1)->update(['occurrences' => 9]);

        $this->assertSame(SystemErrorRules::SUMMARY_LINES + 2, $this->notices()->sendSummary());

        Notification::assertSentTo($this->watcher, SystemErrorsSummaryNotification::class, function (SystemErrorsSummaryNotification $notice): bool {
            $mail = (string) json_encode($notice->toMail($this->watcher)->toArray(), JSON_UNESCAPED_UNICODE);

            return count($notice->listed) === SystemErrorRules::SUMMARY_LINES
                && $notice->errors === SystemErrorRules::SUMMARY_LINES + 2
                && $notice->listed[0]->times === 8
                && str_contains($mail, 'Y 2 errores más');
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function pending(int $count, array $attributes = []): void
    {
        $now = Carbon::now();
        for ($i = 0; $i < $count; $i++) {
            SystemErrorModel::query()->create([
                'fingerprint' => hash('sha256', Str::uuid7()->toString()),
                'exception_class' => RuntimeException::class,
                'file' => 'app/Example'.$i.'.php',
                'line' => 10 + $i,
                'module' => 'core',
                'occurrences' => 1,
                'summarized_occurrences' => 1,
                'status' => SystemErrorStatus::Open,
                'pending_notice' => SystemErrorNotice::New,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                ...$attributes,
            ]);
        }
    }

    /** A new exception each time, thrown from the same line: one fingerprint */
    private function failure(string $message = 'failed for '.self::SECRET): RuntimeException
    {
        return new RuntimeException($message);
    }

    private function only(): SystemErrorModel
    {
        return SystemErrorModel::query()->sole();
    }

    private function recorder(): SystemErrorRecorderInterface
    {
        return app(SystemErrorRecorderInterface::class);
    }

    private function notices(): SystemErrorNoticesInterface
    {
        return app(SystemErrorNoticesInterface::class);
    }
}
