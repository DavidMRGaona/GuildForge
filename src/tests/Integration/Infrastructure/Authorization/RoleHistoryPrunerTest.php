<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Authorization;

use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use App\Infrastructure\Authorization\Services\RoleHistoryPruner;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Authorization\FakesAssociationMemberCountProvider;
use Tests\Support\Authorization\FakesAssociationMemberHistoryProvider;
use Tests\Support\Time\UsesUtcStorage;
use Tests\TestCase;

/**
 * Old entries leave the role history (core#1266), and what it tells of who was a member in the past may
 * only go from an answer to «unknown»: never to another answer.
 *
 * Wall times are the display zone's; the role history starts on 10 January 2022 and today is 22 December 2026.
 */
final class RoleHistoryPrunerTest extends TestCase
{
    use FakesAssociationMemberCountProvider;
    use FakesAssociationMemberHistoryProvider;
    use LazilyRefreshDatabase;
    use UsesUtcStorage;

    private const string TODAY = '2026-12-22 12:00';

    private const string CUTOFF = '2023-12-22 12:00';

    private RoleModel $role;

    private RoleModel $other;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.display_timezone' => 'Europe/Madrid']);
        $this->useUtcStorage();
        $this->withoutAssociationMemberCountProvider();
        $this->withoutAssociationMemberHistoryProvider();

        $this->at('2021-06-01 09:00');
        RoleModel::query()->whereIn('name', ['socio', 'junta'])->delete();
        $this->role = RoleModel::query()->create(['name' => 'socio', 'display_name' => 'Socio']);
        $this->other = RoleModel::query()->create(['name' => 'junta', 'display_name' => 'Junta']);
        $this->at(self::TODAY);
        $this->log($this->account(), 'removed', '2022-01-10 10:00', $this->other);
    }

    public function test_it_deletes_by_the_date_of_each_entry_and_keeps_what_explains_a_role_still_held(): void
    {
        $still = $this->account();
        $this->give($still, '2022-02-01 10:00');
        $this->take($still, '2022-03-01 10:00');
        $this->give($still, '2022-04-01 10:00');
        $left = $this->account();
        $this->give($left, '2022-02-01 10:00');
        $this->take($left, '2024-02-01 10:00');
        $this->log(null, 'role_updated', '2022-05-01 10:00');
        $this->log(null, 'role_updated', '2024-05-01 10:00');

        $this->assertSame(5, $this->prune());

        $this->assertSame(
            [[$still->id, 'assigned', '2022-04-01'], [$left->id, 'removed', '2024-02-01'], [null, 'role_updated', '2024-05-01']],
            RoleAuditEntryModel::query()->orderBy('created_at')->get()
                ->map(static fn (RoleAuditEntryModel $entry): array => [$entry->user_id, $entry->event, $entry->created_at->format('Y-m-d')])->all(),
        );
        $this->assertSame(0, $this->prune(), 'The one kept is not looked at again.');
    }

    public function test_the_entry_kept_goes_once_the_role_is_lost_or_explained_by_a_later_one(): void
    {
        $lost = $this->account();
        $this->give($lost, '2022-02-01 10:00');
        $again = $this->account();
        $this->give($again, '2022-02-01 10:00');
        $deactivated = $this->account();
        $this->give($deactivated, '2022-02-01 10:00');
        $deactivated->delete();
        $this->prune();
        $this->assertSame(3, $this->about($lost) + $this->about($again) + $this->about($deactivated));

        $this->take($lost, '2026-12-01 10:00');
        $this->log($again, 'assigned', '2026-12-01 10:00');
        $this->prune();

        $this->assertSame([1, 1, 1], [$this->about($lost), $this->about($again), $this->about($deactivated)]);
        $this->assertDatabaseMissing('role_audit_log', ['user_id' => $lost->id, 'event' => 'assigned']);
    }

    /** What makes the kept entries dangerous: they are older than what the history can tell */
    public function test_a_kept_entry_does_not_make_the_days_around_it_known(): void
    {
        $still = $this->account();
        $this->give($still, '2022-02-01 10:00');
        $left = $this->account();
        $this->give($left, '2022-02-01 10:00');
        $this->take($left, '2023-06-01 10:00');
        $this->assertStatus(AssociationMembershipStatus::Member, $left, '2023-05-31');

        $this->prune();

        $this->assertStatus(AssociationMembershipStatus::Unknown, $left, '2023-05-31');
        $this->assertStatus(AssociationMembershipStatus::Unknown, $still, '2023-05-31');
        $this->assertSame(MemberHistoryGap::BeforeHistory, $this->history()->membersOn($this->day('2023-05-31'), [$left->id])->gap);
        // From the last thing deleted on, everything is told as it was
        $this->assertStatus(AssociationMembershipStatus::NotMember, $left, '2023-06-01');
        $this->assertStatus(AssociationMembershipStatus::Member, $still, '2023-06-01');

        $year = $this->history()->movement($this->period('2023-01-01', '2023-12-31'));
        $this->assertNull($year->opening);
        $this->assertSame([1, MemberHistoryGap::BeforeHistory], [$year->closing, $year->gap]);
        $next = $this->history()->movement($this->period('2024-01-01', '2024-12-31'));
        $this->assertSame([1, 0, 0, 1], [$next->opening, $next->joined, $next->left, $next->closing]);
    }

    /** Without its entry nothing would tell that the role was ever held */
    public function test_a_role_taken_by_hand_is_unknown_until_the_day_its_entry_was_deleted(): void
    {
        $user = $this->account();
        $this->log($user, 'assigned', '2022-02-01 10:00');
        $this->assertStatus(AssociationMembershipStatus::Unknown, $user, '2026-12-21');

        $this->prune();
        $this->at('2027-03-01 12:00');

        $this->assertStatus(AssociationMembershipStatus::Unknown, $user, '2026-12-21');
        $this->assertStatus(AssociationMembershipStatus::NotMember, $user, '2026-12-22');
        $this->assertStatus(AssociationMembershipStatus::NotMember, $user, '2027-02-28');
    }

    /** What is said of the past may not turn on what happens after the cleaning */
    public function test_a_role_given_by_hand_and_taken_after_the_cleaning_leaves_the_past_unknown(): void
    {
        $user = $this->account();
        $this->give($user, '2022-02-01 10:00');
        $this->take($user, '2022-06-01 10:00');
        $this->hold($user, '2024-03-01 10:00');
        $this->assertStatus(AssociationMembershipStatus::NotMember, $user, '2023-01-15');

        $this->prune();
        $this->at('2027-06-01 12:00');
        $this->take($user, '2027-05-01 10:00');

        $this->assertStatus(AssociationMembershipStatus::Unknown, $user, '2023-01-15');
        $this->assertStatus(AssociationMembershipStatus::NotMember, $user, '2027-05-01');
        $year = $this->history()->movement($this->period('2023-01-01', '2023-12-31'));
        $this->assertSame([null, null, MemberHistoryGap::UntraceableAccounts], [$year->opening, $year->closing, $year->gap]);
    }

    /** While an account is deactivated nothing it held counts; restored, all of it does again */
    public function test_an_account_restored_after_the_cleaning_is_not_told_apart_from_before(): void
    {
        $user = $this->account();
        $user->forceFill(['deleted_at' => $this->instant('2022-03-01 10:00')])->saveQuietly();
        $this->give($user, '2022-05-01 10:00');
        $this->take($user, '2023-06-01 10:00');
        $inside = $this->account();
        $inside->forceFill(['deleted_at' => $this->instant('2022-03-01 10:00')])->saveQuietly();
        $this->give($inside, '2022-05-01 10:00');
        $this->take($inside, '2025-06-01 10:00');

        $this->prune();
        UserModel::query()->withTrashed()->whereKey([$user->id, $inside->id])->update(['deleted_at' => null]);

        foreach ([$user, $inside] as $restored) {
            $this->assertStatus(AssociationMembershipStatus::Unknown, $restored, '2022-04-15');
            $this->assertStatus(AssociationMembershipStatus::Unknown, $restored, '2023-05-31');
        }
        $this->assertStatus(AssociationMembershipStatus::NotMember, $user, '2023-06-01');
        $this->assertStatus(AssociationMembershipStatus::Member, $inside, '2023-06-01');
    }

    public function test_only_what_it_deleted_itself_is_counted(): void
    {
        $this->give($this->account(), '2024-02-01 10:00');
        $cut = false;
        DB::listen(function (object $query) use (&$cut): void {
            // Another run gets there first, between reading the batch and deleting it
            if (! $cut && str_starts_with((string) $query->sql, 'update "roles"')) {
                $cut = true;
                DB::table('role_audit_log')->where('created_at', '<', '2023-01-01')->delete();
            }
        });

        $this->assertSame(0, $this->prune());
        $this->assertTrue($cut);
        $this->assertDatabaseCount('role_audit_log', 1);
    }

    public function test_a_longer_period_afterwards_does_not_bring_back_what_was_deleted(): void
    {
        $left = $this->account();
        $this->give($left, '2022-02-01 10:00');
        $this->take($left, '2025-06-01 10:00');

        $this->prune('2025-12-22 12:00');
        $this->prune('2020-12-22 12:00');

        $this->assertStatus(AssociationMembershipStatus::Unknown, $left, '2025-05-31');
        $this->assertStatus(AssociationMembershipStatus::NotMember, $left, '2025-06-01');
    }

    public function test_the_history_still_starts_where_it_did_for_a_role_that_lost_nothing(): void
    {
        $seeded = $this->account();
        $this->hold($seeded, '2023-02-01 10:00');

        $this->assertSame(1, $this->prune());
        $this->assertDatabaseCount('role_audit_log', 0);

        $this->assertStatus(AssociationMembershipStatus::NotMember, $seeded, '2022-01-10');
        $this->assertStatus(AssociationMembershipStatus::Member, $seeded, '2023-02-01');
        $this->assertStatus(AssociationMembershipStatus::Unknown, $seeded, '2022-01-09');
    }

    public function test_nothing_is_written_down_when_nothing_is_deleted(): void
    {
        $this->assertSame(0, $this->prune('2021-12-22 12:00'));

        $this->assertNull($this->role->refresh()->history_known_since);
    }

    public function test_it_goes_in_batches(): void
    {
        $user = $this->account();
        $row = ['user_id' => $user->id, 'role_id' => $this->other->id, 'role_name' => 'junta', 'event' => 'removed', 'source' => 'panel', 'created_at' => '2022-03-01 10:00:00'];
        RoleAuditEntryModel::query()->insert(array_map(
            static fn (int $n): array => [...$row, 'id' => sprintf('00000000-0000-7000-8000-%012d', $n)],
            range(1, RoleHistoryPruner::BATCH + 1),
        ));

        $this->assertSame(RoleHistoryPruner::BATCH + 2, $this->prune());
        $this->assertDatabaseCount('role_audit_log', 0);
    }

    /** An entry deleted without what it said written down would turn into a wrong figure */
    public function test_a_batch_that_fails_deletes_nothing_and_writes_nothing_down(): void
    {
        $user = $this->account();
        $this->give($user, '2022-02-01 10:00');
        $this->take($user, '2023-06-01 10:00');
        DB::listen(static function (object $query): void {
            if (str_starts_with((string) $query->sql, 'delete from')) {
                throw new RuntimeException('cut');
            }
        });

        try {
            $this->prune();
            $this->fail('It should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('cut', $exception->getMessage());
        }

        $this->assertDatabaseCount('role_audit_log', 3);
        $this->assertNull($this->role->refresh()->history_known_since);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function histories(): iterable
    {
        foreach (range(1, 6) as $seed) {
            yield "with changes by hand, {$seed}" => [$seed, true];
        }

        foreach (range(7, 9) as $seed) {
            yield "every change with its entry, {$seed}" => [$seed, false];
        }
    }

    /**
     * Made up histories, asked the same before and after deleting: three years kept, then one. Fixed seeds, so
     * a failure is always the same.
     */
    #[DataProvider('histories')]
    public function test_every_answer_stays_or_becomes_unknown(int $seed, bool $byHand): void
    {
        $ids = $this->makeUpHistory($seed, $byHand);
        $before = $this->everythingTold($ids);

        foreach ([self::CUTOFF, '2025-12-22 12:00'] as $cutoff) {
            $this->assertGreaterThan(0, $this->prune($cutoff));
            $after = $this->everythingTold($ids);

            foreach ($before['days'] as $day => $statuses) {
                foreach ($statuses as $id => $status) {
                    $now = $after['days'][$day][$id];
                    $this->assertContains($now, [$status, AssociationMembershipStatus::Unknown], "{$day}: was {$status->value}, now {$now->value}.");

                    // Changes that left their entry leave nothing unknown from the cutoff on, nor today ever
                    if ($day === '2026-12-22' || (! $byHand && $day >= substr($cutoff, 0, 10))) {
                        $this->assertSame($status, $now, "{$day} is still known.");
                    }
                }
            }

            foreach ($before['movements'] as $period => $movement) {
                $now = $after['movements'][$period];
                foreach (['opening', 'joined', 'left', 'closing'] as $figure) {
                    $this->assertTrue($now->{$figure} === null || $now->{$figure} === $movement->{$figure}, "{$period}, {$figure}: was {$this->shown($movement->{$figure})}, now {$this->shown($now->{$figure})}.");
                }

                if (! $byHand && $period > substr($cutoff, 0, 10)) {
                    $this->assertSame($movement->closing, $now->closing);
                    $this->assertSame($movement->opening, $now->opening);
                }
            }
        }

        $this->assertNotContains(AssociationMembershipStatus::NotMember, $after['days']['2022-01-31'], 'What was deleted is unknown, never a no.');
    }

    /**
     * The same histories, cleaned once and lived in for a year and a half: roles given and taken, with their
     * entry or by hand, accounts deactivated and restored. Compared with the answers of a site that never
     * deleted anything.
     *
     * Left out: a role given by hand to an account the cleaning left without entries, and taken with one. Of
     * such an account there was never more to know (association-member-history.md).
     */
    #[DataProvider('histories')]
    public function test_every_answer_stays_or_becomes_unknown_whatever_comes_later(int $seed, bool $byHand): void
    {
        $ids = $this->makeUpHistory($seed, $byHand);
        $log = DB::table('role_audit_log')->get()->map(static fn (object $entry): array => (array) $entry)->all();
        $this->assertGreaterThan(0, $this->prune());

        $this->at('2028-06-30 12:00');
        foreach (UserModel::query()->withTrashed()->whereKey($ids)->orderBy('id')->get() as $user) {
            $day = CarbonImmutable::parse('2026-12-23')->addDays(mt_rand(1, 60));
            $noEntries = $this->about($user) === 0;

            while ($day->format('Y-m-d') < '2028-06-01') {
                $at = $day->format('Y-m-d').' 10:00';
                $hand = $byHand && mt_rand(1, 3) === 1;

                match (true) {
                    mt_rand(1, 4) === 1 => $user->forceFill(['deleted_at' => $user->deleted_at === null ? $this->instant($at) : null])->saveQuietly(),
                    $this->holds($user) => $hand ? $this->release($user) : $this->take($user, $at),
                    $hand && ! $noEntries => $this->hold($user, $at),
                    default => $this->give($user, $at),
                };
                $day = $day->addDays(mt_rand(10, 200));
            }
        }

        $cleaned = $this->everythingTold($ids);
        $left = DB::table('role_audit_log')->pluck('id')->all();
        DB::table('role_audit_log')->insert(array_values(array_filter($log, static fn (array $entry): bool => ! in_array($entry['id'], $left, true))));
        DB::table('roles')->update(['history_known_since' => null]);
        $whole = $this->everythingTold($ids);

        foreach ($whole['days'] as $day => $statuses) {
            foreach ($statuses as $id => $status) {
                $now = $cleaned['days'][$day][$id];
                // A role taken by hand before: that it was not held was seen the day of the cleaning
                $seen = $status === AssociationMembershipStatus::Unknown && $day >= '2026-12-22' ? AssociationMembershipStatus::NotMember : $status;
                $this->assertContains($now, [$status, $seen, AssociationMembershipStatus::Unknown], "{$day}: whole {$status->value}, cleaned {$now->value}.");
            }
        }

        foreach ($whole['movements'] as $period => $movement) {
            $now = $cleaned['movements'][$period];
            foreach (['opening', 'joined', 'left', 'closing'] as $figure) {
                if ($period >= '2026-07-01' && $movement->{$figure} === null) {
                    continue;
                }
                $this->assertTrue($now->{$figure} === null || $now->{$figure} === $movement->{$figure}, "{$period}, {$figure}: whole {$this->shown($movement->{$figure})}, cleaned {$this->shown($now->{$figure})}.");
            }
        }
    }

    /**
     * @return list<string> the accounts
     */
    private function makeUpHistory(int $seed, bool $byHand): array
    {
        mt_srand($seed);
        $ids = [];

        for ($i = 0; $i < 10; $i++) {
            $user = $this->account();
            $ids[] = $user->id;
            $held = false;
            $day = CarbonImmutable::parse('2022-01-05')->addDays(mt_rand(0, 300));

            while ($day->format('Y-m-d') < '2026-12-01') {
                $at = $day->format('Y-m-d').' 10:00';
                $hand = $byHand && mt_rand(1, 4) === 1;

                match (true) {
                    $held && $hand => $this->release($user),
                    $held => $this->take($user, $at),
                    // Before the history starts nothing left an entry
                    $hand || $at < '2022-01-10 10:00' => $this->hold($user, mt_rand(1, 3) === 1 && $byHand ? null : $at),
                    default => $this->give($user, $at),
                };
                $held = ! $held;
                $day = $day->addDays(mt_rand(20, 700));
            }

            $end = mt_rand(1, 5);
            if ($end === 1) {
                $user->forceFill(['deleted_at' => $this->instant('2024-0'.mt_rand(1, 9).'-15 10:00')])->saveQuietly();
            } elseif ($end === 2) {
                $this->release($user);
                $user->forceFill(['anonymized_at' => $this->instant('2023-0'.mt_rand(1, 9).'-15 10:00')])->saveQuietly();
            }
        }

        return $ids;
    }

    /**
     * @param  list<string>  $ids
     * @return array{days: array<string, array<string, AssociationMembershipStatus>>, movements: array<string, MemberMovementDTO>}
     */
    private function everythingTold(array $ids): array
    {
        $today = now()->format('Y-m-d');
        $days = ['2026-12-22' => [], $today => []];
        for ($day = CarbonImmutable::parse('2022-01-10'); $day->format('Y-m-d') < $today; $day = $day->addDays(21)) {
            $days[$day->format('Y-m-d')] = [];
        }
        $days['2022-01-31'] = [];

        foreach (array_keys($days) as $day) {
            $answer = $this->history()->membersOn($this->day($day), $ids);
            foreach ($ids as $id) {
                $days[$day][$id] = $answer->statusOf($id);
            }
        }

        $movements = [];
        foreach (range(2022, (int) now()->format('Y')) as $year) {
            foreach ([['01-01', '06-30'], ['07-01', '12-31']] as [$first, $last]) {
                $movements["{$year}-{$first}"] = $this->history()->movement($this->period("{$year}-{$first}", "{$year}-{$last}"));
            }
        }

        return ['days' => $days, 'movements' => $movements];
    }

    private function shown(?int $figure): string
    {
        return $figure === null ? 'unknown' : (string) $figure;
    }

    private function prune(string $before = self::CUTOFF): int
    {
        return $this->app->make(RoleHistoryPruner::class)->prune($this->instant($before));
    }

    private function about(UserModel $user): int
    {
        return RoleAuditEntryModel::query()->where('user_id', $user->id)->count();
    }

    private function holds(UserModel $user): bool
    {
        return DB::table('user_role')->where('user_id', $user->id)->where('role_id', $this->role->id)->exists();
    }

    private function history(): AssociationMemberHistoryInterface
    {
        return $this->app->make(AssociationMemberHistoryInterface::class);
    }

    private function assertStatus(AssociationMembershipStatus $status, UserModel $user, string $day): void
    {
        $this->assertSame($status, $this->history()->membersOn($this->day($day), [$user->id])->statusOf($user->id), "On {$day}.");
    }

    private function account(): UserModel
    {
        return UserModel::factory()->create(['created_at' => $this->instant('2021-06-01 09:00')]);
    }

    /** The role given as the core gives it: held, with its entry */
    private function give(UserModel $user, string $at): void
    {
        $this->hold($user, $at);
        $this->log($user, 'assigned', $at);
    }

    private function take(UserModel $user, string $at): void
    {
        $this->release($user);
        $this->log($user, 'removed', $at);
    }

    /** Held with no entry of when it was given */
    private function hold(UserModel $user, ?string $since): void
    {
        $since = $since === null ? null : $this->instant($since)->format('Y-m-d H:i:s');

        DB::table('user_role')->insert(['user_id' => $user->id, 'role_id' => $this->role->id, 'created_at' => $since, 'updated_at' => $since]);
    }

    /** Taken with no entry */
    private function release(UserModel $user): void
    {
        DB::table('user_role')->where('user_id', $user->id)->where('role_id', $this->role->id)->delete();
    }

    private function log(?UserModel $user, string $event, string $at, ?RoleModel $role = null): void
    {
        $role ??= $this->role;
        $entry = new RoleAuditEntryModel(['user_id' => $user?->id, 'role_id' => $role->id, 'role_name' => $role->name, 'event' => $event, 'source' => 'panel']);
        $entry->created_at = Carbon::instance($this->instant($at));
        $entry->save();
    }

    private function at(string $wallTime): void
    {
        $this->travelTo($this->instant($wallTime));
    }

    /** An instant told in the display zone, carried in the storage zone */
    private function instant(string $wallTime): CarbonImmutable
    {
        return CarbonImmutable::parse($wallTime, 'Europe/Madrid')->setTimezone(date_default_timezone_get());
    }

    private function day(string $day): MembershipDay
    {
        return MembershipDay::fromString($day);
    }

    private function period(string $first, string $last): MembershipPeriod
    {
        return new MembershipPeriod($this->day($first), $this->day($last));
    }
}
