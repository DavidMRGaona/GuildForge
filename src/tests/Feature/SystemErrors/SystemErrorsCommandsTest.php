<?php

declare(strict_types=1);

namespace Tests\Feature\SystemErrors;

use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Domain\SystemErrors\Enums\SystemErrorNotice;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Domain\SystemErrors\SystemErrorRules;
use App\Infrastructure\Persistence\Eloquent\Models\SystemErrorModel;
use App\Notifications\SystemErrors\SystemErrorNotification;
use App\Notifications\SystemErrors\SystemErrorsSummaryNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\SystemErrors\InteractsWithSystemErrors;
use Tests\TestCase;

/**
 * The scheduled commands of the server errors (core#955): notify, summarize and prune.
 */
final class SystemErrorsCommandsTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use InteractsWithSystemErrors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearSystemErrors();
        Notification::fake();
    }

    public function test_notify_sends_the_pending_notices(): void
    {
        $watcher = $this->editorWithPermissions([SystemErrorsInterface::PERMISSION]);
        $this->error(['pending_notice' => SystemErrorNotice::New]);

        $this->artisanCommand('system-errors:notify')->expectsOutputToContain('Told: 1')->assertSuccessful();

        Notification::assertSentTo($watcher, SystemErrorNotification::class);
    }

    public function test_summarize_sends_the_daily_summary(): void
    {
        $watcher = $this->editorWithPermissions([SystemErrorsInterface::PERMISSION]);
        $this->error(['occurrences' => 4, 'summarized_occurrences' => 1]);

        $this->artisanCommand('system-errors:summarize')->expectsOutputToContain('Errors in the summary: 1')->assertSuccessful();

        Notification::assertSentTo($watcher, SystemErrorsSummaryNotification::class);
    }

    public function test_prune_deletes_only_resolved_or_ignored_errors_not_seen_for_90_days(): void
    {
        $old = Carbon::now()->subDays(SystemErrorRules::PRUNE_AFTER_DAYS + 1);
        $recent = Carbon::now()->subDays(SystemErrorRules::PRUNE_AFTER_DAYS - 1);
        $oldResolved = $this->error(['status' => SystemErrorStatus::Resolved, 'last_seen_at' => $old]);
        $oldIgnored = $this->error(['status' => SystemErrorStatus::Ignored, 'last_seen_at' => $old]);
        $oldOpen = $this->error(['last_seen_at' => $old]);
        $recentResolved = $this->error(['status' => SystemErrorStatus::Resolved, 'last_seen_at' => $recent]);

        $this->artisanCommand('system-errors:prune')->expectsOutputToContain('Pruned: 2')->assertSuccessful();

        $this->assertModelMissing($oldResolved);
        $this->assertModelMissing($oldIgnored);
        $this->assertModelExists($oldOpen);
        $this->assertModelExists($recentResolved);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function error(array $attributes = []): SystemErrorModel
    {
        $now = Carbon::now();

        return SystemErrorModel::query()->create([
            'fingerprint' => hash('sha256', uniqid('', true)),
            'exception_class' => RuntimeException::class,
            'file' => 'app/Example.php',
            'line' => 42,
            'module' => 'core',
            'occurrences' => 1,
            'summarized_occurrences' => 1,
            'status' => SystemErrorStatus::Open,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            ...$attributes,
        ]);
    }
}
