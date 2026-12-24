<?php

declare(strict_types=1);

namespace Tests\Feature\Privacy;

use App\Application\Authorization\Services\RoleAuditLoggerInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\AccountDeletion\InactiveAccountRule;
use App\Infrastructure\AccountDeletion\InactiveAccountStanding;
use App\Infrastructure\Impersonation\ImpersonationLogPruner;
use App\Infrastructure\Persistence\Eloquent\Models\ImpersonationLogEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Authorization\FakesAssociationMemberCountProvider;
use Tests\Support\Authorization\FakesAssociationMemberHistoryProvider;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/**
 * The role history and the impersonations keep each entry as long as «Privacidad» says (core#1266).
 */
final class PruneInternalLogsCommandTest extends TestCase
{
    use FakesAssociationMemberCountProvider;
    use FakesAssociationMemberHistoryProvider;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-15 12:00:00');
        DB::table('role_audit_log')->delete();
    }

    public function test_an_impersonation_goes_by_the_day_it_ended(): void
    {
        $this->impersonation('ended long ago', now()->subYears(3)->subDays(2), now()->subYears(3)->subDay());
        $this->impersonation('ended inside', now()->subYears(3)->subDay(), now()->subYears(3)->addMinute());
        $this->impersonation('under way', now()->subHours(3), null);
        $this->impersonation('left open last year', now()->subYear(), null);
        $this->impersonation('session expired long ago', now()->subYears(4), null);

        $this->prune();

        $this->assertEqualsCanonicalizing(['ended inside', 'under way', 'left open last year'], ImpersonationLogEntryModel::query()->pluck('user_agent')->all());
        $this->assertDatabaseHas('impersonation_log', ['user_agent' => 'under way', 'ended_at' => null, 'ip' => '203.0.113.7']);
    }

    public function test_it_follows_the_period_of_the_site(): void
    {
        $this->policy(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::InternalLogs, 1));
        $this->impersonation('old', now()->subYears(2), now()->subYears(2));
        $this->roleEntry(now()->subYears(2));
        $this->roleEntry(now()->subMonths(11));

        $this->prune();

        $this->assertDatabaseCount('impersonation_log', 0);
        $this->assertDatabaseCount('role_audit_log', 1);
    }

    public function test_it_deletes_nothing_while_the_period_is_off_or_cannot_be_read(): void
    {
        $this->impersonation('old', now()->subYears(9), now()->subYears(9));
        $this->roleEntry(now()->subYears(9));

        foreach ([FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::InternalLogs), FakeRetentionPolicy::failing()] as $policy) {
            $this->policy($policy);
            $this->prune();

            $this->assertDatabaseCount('impersonation_log', 1);
            $this->assertDatabaseCount('role_audit_log', 1);
        }
    }

    public function test_it_goes_in_batches_and_logs_only_how_many(): void
    {
        $many = ImpersonationLogPruner::BATCH + 1;
        $row = $this->impersonationRow('old', now()->subYears(4), now()->subYears(4));
        DB::table('impersonation_log')->insert(array_map(static fn (int $n): array => [...$row, 'id' => sprintf('00000000-0000-7000-8000-%012d', $n)], range(1, $many)));
        $this->roleEntry(now()->subYears(4));
        $log = Log::spy();

        $this->prune();
        $this->prune();

        $this->assertDatabaseCount('impersonation_log', 0);
        $log->shouldHaveReceived('info')->once()->with('Internal logs pruned', ['impersonations' => $many, 'role_entries' => 1]);
    }

    /** The rule of the accounts nobody uses (core#1060) asks who is a member today, from the same history */
    public function test_a_member_is_never_taken_for_an_unused_account_afterwards(): void
    {
        $this->withoutAssociationMemberCountProvider();
        $this->withoutAssociationMemberHistoryProvider();
        $role = RoleModel::query()->firstOrCreate(['name' => 'socio'], ['display_name' => 'Socio']);
        $member = UserModel::factory()->create();
        $former = UserModel::factory()->create();
        $audit = $this->app->make(RoleAuditLoggerInterface::class);

        $this->travelTo('2022-01-15 12:00:00');
        foreach ([$member, $former] as $user) {
            $user->roles()->attach($role->id);
            $audit->roleAssigned($user, 'socio');
        }
        $this->travelTo('2022-06-15 12:00:00');
        $former->roles()->detach($role->id);
        $audit->roleRemoved($former, 'socio');
        $this->travelTo('2027-01-15 12:00:00');

        $standings = fn (): array => array_map(fn (UserModel $user): InactiveAccountStanding => $this->app->make(InactiveAccountRule::class)->standingOf($user->refresh()), [$member, $former]);
        $before = $standings();
        $this->prune();

        $this->assertDatabaseCount('role_audit_log', 1);
        $this->assertSame([InactiveAccountStanding::Kept, InactiveAccountStanding::MayLeave], $before);
        $this->assertSame($before, $standings());
    }

    public function test_it_runs_every_day(): void
    {
        $event = collect(app(Schedule::class)->events())->first(static fn (Event $event): bool => str_contains((string) $event->command, 'internal-logs:prune'));

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('0 0 * * *', $event->expression);
    }

    private function prune(): void
    {
        $this->assertSame(0, Artisan::call('internal-logs:prune'));
    }

    private function policy(FakeRetentionPolicy $policy): void
    {
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }

    private function roleEntry(DateTimeInterface $at): void
    {
        DB::table('role_audit_log')->insert(['id' => (string) Str::uuid7(), 'role_name' => 'editor', 'event' => 'role_updated', 'source' => 'panel', 'created_at' => $at]);
    }

    private function impersonation(string $browser, DateTimeInterface $startedAt, ?DateTimeInterface $endedAt): void
    {
        DB::table('impersonation_log')->insert($this->impersonationRow($browser, $startedAt, $endedAt));
    }

    /**
     * @return array<string, mixed>
     */
    private function impersonationRow(string $browser, DateTimeInterface $startedAt, ?DateTimeInterface $endedAt): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'impersonator_id' => (string) Str::uuid7(),
            'target_id' => (string) Str::uuid7(),
            'mode' => 'read_only',
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'ended_reason' => $endedAt instanceof DateTimeInterface ? 'stopped' : null,
            'ip' => '203.0.113.7',
            'user_agent' => $browser,
        ];
    }
}
