<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Authorization;

use App\Application\Authorization\Services\AssociationMemberCountInterface;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\RoleAuditLoggerInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Authorization\FakesAssociationMemberCountProvider;
use Tests\Support\Authorization\FakesAssociationMemberHistoryProvider;
use Tests\Support\Time\UsesUtcStorage;
use Tests\TestCase;

/**
 * The association member history (core#1022) without a members register: the configured association
 * member role and what the role history tells of it, and «unknown» for what it does not.
 *
 * Wall times are the display zone's; the role history starts on 1 March 2026.
 */
final class AssociationMemberHistoryRoleTest extends TestCase
{
    use FakesAssociationMemberCountProvider;
    use FakesAssociationMemberHistoryProvider;
    use LazilyRefreshDatabase;
    use UsesUtcStorage;

    private const string HISTORY_START = '2026-03-01 10:00';

    private RoleModel $role;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.display_timezone' => 'Europe/Madrid']);
        $this->useUtcStorage();
        $this->withoutAssociationMemberCountProvider();
        $this->withoutAssociationMemberHistoryProvider();

        $this->at('2025-06-01 09:00');
        RoleModel::query()->where('name', 'socio')->delete();
        $this->role = RoleModel::query()->create(['name' => 'socio', 'display_name' => 'Socio']);
        $this->at(self::HISTORY_START);
        // The first entry of the whole role history, about another role
        $this->log(UserModel::factory()->create(), 'assigned', RoleModel::query()->firstOrCreate(['name' => 'member'], ['display_name' => 'Miembro']));
        $this->at('2026-12-22 12:00');
    }

    public function test_the_role_history_tells_who_held_the_role_as_each_day_ended(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');
        $this->take($user, '2026-06-20 09:00');

        $this->assertNotMember($user, '2026-04-09');
        $this->assertMember($user, '2026-04-10');
        $this->assertMember($user, '2026-06-19');
        $this->assertNotMember($user, '2026-06-20');
        $this->assertNotMember($user, '2026-12-22');
    }

    public function test_the_answer_says_it_comes_from_the_role_and_is_exact_only_today(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');

        $past = $this->history()->membersOn($this->day('2026-05-01'), [$user->id]);
        $today = $this->history()->membersOn($this->day('2026-12-22'), [$user->id]);

        $this->assertSame(AssociationMemberCountSource::Role, $past->source);
        $this->assertTrue($past->approximate);
        $this->assertFalse($today->approximate);
    }

    public function test_before_the_first_entry_of_the_history_nothing_is_known(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');

        $answer = $this->history()->membersOn($this->day('2026-02-28'), [$user->id]);

        $this->assertSame(MemberHistoryGap::BeforeHistory, $answer->gap);
        $this->assertSame(AssociationMembershipStatus::Unknown, $answer->statusOf($user->id));
        // The day the history starts is known: it says how that day ended
        $this->assertNotMember($user, '2026-03-01');
    }

    public function test_without_any_history_only_today_is_known(): void
    {
        RoleAuditEntryModel::query()->delete();
        $user = $this->account();
        $this->hold($user, '2025-07-01 10:00');

        $this->assertSame(MemberHistoryGap::BeforeHistory, $this->history()->membersOn($this->day('2026-12-21'), [$user->id])->gap);
        $this->assertMember($user, '2026-12-22');
    }

    public function test_who_held_the_role_before_the_history_is_a_member_since_it_starts(): void
    {
        $still = $this->account();
        $this->hold($still, '2025-07-01 10:00');
        $left = $this->account();
        $this->log($left, 'removed', at: '2026-05-05 10:00');

        $this->assertMember($still, '2026-03-01');
        $this->assertMember($still, '2026-12-22');
        $this->assertMember($left, '2026-03-01');
        $this->assertMember($left, '2026-05-04');
        $this->assertNotMember($left, '2026-05-05');
    }

    public function test_a_role_given_without_an_entry_counts_from_the_day_it_was_given(): void
    {
        $seeded = $this->account();
        $this->hold($seeded, '2026-05-05 10:00');
        $again = $this->account();
        $this->give($again, '2026-04-01 10:00');
        $this->take($again, '2026-04-20 10:00');
        $this->hold($again, '2026-08-01 10:00');

        $this->assertNotMember($seeded, '2026-05-04');
        $this->assertMember($seeded, '2026-05-05');
        $this->assertNotMember($again, '2026-07-31');
        $this->assertMember($again, '2026-08-01');
    }

    public function test_a_role_held_with_no_trace_of_since_when_is_unknown_until_today(): void
    {
        $user = $this->account();
        $this->hold($user, null);

        $this->assertStatus(AssociationMembershipStatus::Unknown, $user, '2026-12-21');
        $this->assertMember($user, '2026-12-22');

        $movement = $this->history()->movement($this->period('2026-04-01', '2026-11-30'));
        $this->assertFalse($movement->isClosingKnown());
        $this->assertSame(MemberHistoryGap::UntraceableAccounts, $movement->gap);
    }

    public function test_a_role_taken_by_hand_leaves_the_days_since_its_last_entry_unknown(): void
    {
        $user = $this->account();
        $this->log($user, 'assigned', at: '2026-05-05 10:00');

        $this->assertNotMember($user, '2026-05-04');
        $this->assertStatus(AssociationMembershipStatus::Unknown, $user, '2026-05-05');
        $this->assertStatus(AssociationMembershipStatus::Unknown, $user, '2026-12-21');
        $this->assertNotMember($user, '2026-12-22');

        // The close of April is known, today's too, and nothing in between
        $this->assertSame(0, $this->history()->movement($this->period('2026-04-01', '2026-04-30'))->closing);
        $year = $this->history()->movement($this->period('2026-04-01', '2026-12-31'));
        $this->assertFalse($year->isMovementKnown());
        $this->assertSame(0, $year->closing);
        $this->assertSame(MemberHistoryGap::UntraceableAccounts, $year->gap);
    }

    public function test_two_entries_alike_in_a_row_leave_the_days_between_them_unknown(): void
    {
        // Taken twice: it was given in between, and nobody knows when
        $takenTwice = $this->account();
        $this->log($takenTwice, 'removed', at: '2026-04-10 10:00');
        $this->log($takenTwice, 'removed', at: '2026-04-30 10:00');
        // Given twice: it was taken in between
        $givenTwice = $this->account();
        $this->log($givenTwice, 'assigned', at: '2026-04-10 10:00');
        $this->log($givenTwice, 'assigned', at: '2026-04-30 10:00');
        $this->log($givenTwice, 'removed', at: '2026-05-10 10:00');

        $this->assertMember($takenTwice, '2026-04-09');
        $this->assertNotMember($givenTwice, '2026-04-09');

        foreach (['2026-04-10', '2026-04-29'] as $day) {
            $this->assertStatus(AssociationMembershipStatus::Unknown, $takenTwice, $day);
            $this->assertStatus(AssociationMembershipStatus::Unknown, $givenTwice, $day);
        }

        $this->assertNotMember($takenTwice, '2026-04-30');
        $this->assertMember($givenTwice, '2026-04-30');
        $this->assertMember($givenTwice, '2026-05-09');
        $this->assertNotMember($givenTwice, '2026-05-10');
    }

    public function test_a_role_held_since_after_its_last_entry_was_lost_in_between(): void
    {
        $user = $this->account();
        $this->log($user, 'assigned', at: '2026-04-10 10:00');
        $this->hold($user, '2026-06-01 10:00');

        $this->assertNotMember($user, '2026-04-09');
        $this->assertStatus(AssociationMembershipStatus::Unknown, $user, '2026-04-10');
        $this->assertStatus(AssociationMembershipStatus::Unknown, $user, '2026-05-31');
        $this->assertMember($user, '2026-06-01');
        $this->assertSame(MemberHistoryGap::UntraceableAccounts, $this->history()->movement($this->period('2026-05-01', '2026-05-31'))->gap);
    }

    public function test_nobody_was_a_member_before_their_account_existed(): void
    {
        $user = $this->account('2026-04-20 10:00');
        $this->log($user, 'removed', at: '2026-05-05 10:00');
        $untraced = $this->account('2026-04-20 10:00');
        $this->hold($untraced, null);

        $this->assertNotMember($user, '2026-04-19');
        $this->assertMember($user, '2026-04-20');
        $this->assertMember($user, '2026-05-04');
        $this->assertNotMember($untraced, '2026-04-19');
        $this->assertStatus(AssociationMembershipStatus::Unknown, $untraced, '2026-04-20');
    }

    public function test_the_movement_adds_up_and_counts_each_person_once(): void
    {
        $before = $this->account();
        $this->hold($before, '2025-07-01 10:00');
        $leaver = $this->account();
        $this->log($leaver, 'removed', at: '2026-05-05 10:00');
        $joiner = $this->account();
        $this->give($joiner, '2026-05-06 10:00');
        $passing = $this->account();
        $this->give($passing, '2026-05-06 10:00');
        $this->take($passing, '2026-06-06 10:00');
        $lateRenewal = $this->account();
        $this->give($lateRenewal, '2026-03-10 10:00');
        $this->take($lateRenewal, '2026-05-06 10:00');
        $this->give($lateRenewal, '2026-06-06 10:00');
        $mistake = $this->account();
        $this->give($mistake, '2026-07-07 10:00');
        $this->take($mistake, '2026-07-07 10:05');

        $movement = $this->history()->movement($this->period('2026-04-01', '2026-11-30'));

        // At the start: before, leaver, lateRenewal. Joined: joiner, passing. Left: leaver, passing.
        $this->assertSame([3, 2, 2, 3], [$movement->opening, $movement->joined, $movement->left, $movement->closing]);
        $this->assertSame(AssociationMemberCountSource::Role, $movement->source);
        $this->assertTrue($movement->approximate);
        $this->assertNull($movement->gap);
    }

    public function test_the_movement_opens_with_the_day_before_the_period(): void
    {
        $eve = $this->account();
        $this->give($eve, '2026-03-31 23:59');
        $first = $this->account();
        $this->give($first, '2026-04-01 00:00');

        $movement = $this->history()->movement($this->period('2026-04-01', '2026-04-30'));

        $this->assertSame([1, 1, 0, 2], [$movement->opening, $movement->joined, $movement->left, $movement->closing]);
    }

    public function test_a_period_that_starts_before_the_history_has_a_close_only(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');

        $movement = $this->history()->movement($this->period('2026-01-01', '2026-11-30'));

        $this->assertFalse($movement->isMovementKnown());
        $this->assertNull($movement->opening);
        $this->assertSame(1, $movement->closing);
        $this->assertSame(MemberHistoryGap::BeforeHistory, $movement->gap);
        $this->assertNull($this->history()->movement($this->period('2025-01-01', '2025-12-31'))->closing);
    }

    public function test_the_close_of_today_is_the_count_of_today(): void
    {
        $this->give($this->account(), '2026-04-10 18:00');
        $this->hold($this->account(), '2025-07-01 10:00');
        $this->hold($this->account(), null);
        $gone = $this->account();
        $this->give($gone, '2026-04-10 18:00');
        $this->at('2026-10-01 10:00');
        $gone->delete();
        $this->at('2026-12-22 12:00');
        $bot = $this->account();
        $this->hold($bot, '2026-04-10 18:00');
        $bot->forceFill(['bot_key' => 'forum.publisher'])->saveQuietly();
        $this->give($this->account(), '2026-12-22 11:59');

        $movement = $this->history()->movement($this->period('2026-01-01', '2026-12-31'));

        $this->assertSame($this->app->make(AssociationMemberCountInterface::class)->current()->count, $movement->closing);
        $this->assertSame(4, $movement->closing);
        $this->assertSame('2026-12-22', $movement->closingDay?->value);
        $this->assertFalse($movement->approximate);
    }

    public function test_a_deactivated_account_was_a_member_until_that_day(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');
        $this->at('2026-06-15 10:00');
        $user->delete();
        $this->at('2026-12-22 12:00');

        $this->assertMember($user, '2026-06-14');
        $this->assertNotMember($user, '2026-06-15');

        $movement = $this->history()->movement($this->period('2026-06-01', '2026-06-30'));
        $this->assertSame([1, 0, 1, 0], [$movement->opening, $movement->joined, $movement->left, $movement->closing]);
    }

    public function test_an_anonymized_account_stays_in_the_figures_and_is_never_told_about(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');
        $this->take($user, '2026-06-15 10:00');
        $user->forceFill(['anonymized_at' => $this->instant('2026-06-15 10:00')])->saveQuietly();

        $this->assertStatus(AssociationMembershipStatus::Unknown, $user, '2026-05-01');
        $movement = $this->history()->movement($this->period('2026-06-01', '2026-06-30'));
        $this->assertSame([1, 0, 1, 0], [$movement->opening, $movement->joined, $movement->left, $movement->closing]);
    }

    public function test_a_bot_is_never_a_member(): void
    {
        $bot = $this->account();
        $this->give($bot, '2026-04-10 18:00');
        $bot->forceFill(['bot_key' => 'forum.publisher'])->saveQuietly();

        $this->assertNotMember($bot, '2026-05-01');
        $this->assertSame(0, $this->history()->movement($this->period('2026-05-01', '2026-05-31'))->opening);
    }

    public function test_an_account_deleted_by_hand_is_unknown_and_left_out_of_the_figures(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');
        DB::table('user_role')->where('user_id', $user->id)->delete();
        $id = $user->id;
        $user->forceDelete();

        $this->assertSame(AssociationMembershipStatus::Unknown, $this->history()->membersOn($this->day('2026-05-01'), [$id])->statusOf($id));
        $this->assertSame(0, $this->history()->movement($this->period('2026-05-01', '2026-05-31'))->closing);
    }

    public function test_renaming_the_role_cuts_its_history_where_the_setting_follows_it(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');
        $this->role->update(['name' => 'asociado']);
        // The setting names the role, so it has to change too, and nothing says it is the same role
        $this->configure('asociado', '2026-06-01 10:00');

        $this->assertSame(MemberHistoryGap::BeforeHistory, $this->history()->membersOn($this->day('2026-05-31'), [$user->id])->gap);
        $this->assertMember($user, '2026-06-01');
    }

    public function test_another_role_chosen_nobody_knows_when_leaves_only_today_known(): void
    {
        $user = $this->account();
        $this->role->update(['name' => 'asociado']);
        $this->give($user, '2026-04-10 18:00');
        $this->configure('asociado', '2025-07-01 10:00');
        DB::table('settings')->where('key', AssociationMembershipServiceInterface::SETTING_KEY)->update(['created_at' => null, 'updated_at' => null]);

        $this->assertSame(MemberHistoryGap::BeforeHistory, $this->history()->membersOn($this->day('2026-12-21'), [$user->id])->gap);
        $this->assertMember($user, '2026-12-22');
    }

    public function test_before_another_role_was_chosen_nothing_is_known(): void
    {
        $user = $this->account();
        $this->configure('otro', '2025-07-01 10:00');
        $this->configure('socio', '2026-06-01 10:00');
        $this->give($user, '2026-04-10 18:00');

        $this->assertSame(MemberHistoryGap::BeforeHistory, $this->history()->membersOn($this->day('2026-05-31'), [$user->id])->gap);
        $this->assertMember($user, '2026-06-01');
    }

    public function test_saving_the_default_role_again_changes_nothing(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');
        $this->configure('socio', '2026-06-01 10:00');
        $this->configure('socio', '2026-07-01 10:00');

        $this->assertMember($user, '2026-05-31');
    }

    public function test_a_role_created_again_knows_nothing_from_before(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');
        $this->role->delete();
        $this->at('2026-06-01 10:00');
        $this->role = RoleModel::query()->create(['name' => 'socio', 'display_name' => 'Socio']);
        $this->at('2026-12-22 12:00');

        $this->assertSame(MemberHistoryGap::BeforeHistory, $this->history()->membersOn($this->day('2026-05-31'), [$user->id])->gap);
        $this->assertNotMember($user, '2026-06-01');
    }

    public function test_without_a_usable_role_nothing_is_known_not_even_today(): void
    {
        $user = $this->account();
        $this->give($user, '2026-04-10 18:00');

        foreach (['member', 'inexistente'] as $roleName) {
            $this->configure($roleName, '2025-07-01 10:00');

            $this->assertSame(MemberHistoryGap::NotConfigured, $this->history()->membersOn($this->day('2026-12-22'), [$user->id])->gap);
            $movement = $this->history()->movement($this->period('2026-04-01', '2026-12-22'));
            $this->assertSame(MemberHistoryGap::NotConfigured, $movement->gap);
            $this->assertNull($movement->source);
        }
    }

    public function test_the_role_has_no_age_bands(): void
    {
        $this->give($this->account(), '2026-04-10 18:00');

        $this->assertNull($this->history()->movement($this->period('2026-05-01', '2026-05-31'), AgeBands::startingAt(0, 18))->closingByAge);
    }

    public function test_a_role_that_requires_two_factor_fails_closed(): void
    {
        $user = $this->account();
        $this->role->forceFill(['requires_two_factor' => true])->saveQuietly();
        $log = Log::spy();

        $this->assertUnavailable(fn () => $this->history()->membersOn($this->day('2026-05-01'), [$user->id]));
        $this->assertUnavailable(fn () => $this->history()->movement($this->period('2026-05-01', '2026-05-31')));
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === ['reason' => 'role_requires_two_factor'],
        );
    }

    public function test_a_history_that_cannot_be_read_fails_closed_without_the_message(): void
    {
        $user = $this->account();
        RoleAuditEntryModel::addGlobalScope('unreadable', static fn ($query) => $query->whereRaw('no_such_column = 1'));
        $log = Log::spy();

        try {
            $this->assertUnavailable(fn () => $this->history()->membersOn($this->day('2026-05-01'), [$user->id]));
        } finally {
            RoleAuditEntryModel::clearBootedModels();
        }

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'history_unreadable'
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'no_such_column'),
        );
    }

    public function test_days_end_at_midnight_of_the_display_zone_on_both_sides_of_a_clock_change(): void
    {
        // Madrid goes from +1 to +2 on 29 March and back on 25 October
        foreach (['2026-03-28', '2026-03-29', '2026-10-24', '2026-10-25'] as $day) {
            $late = $this->account();
            $this->give($late, $day.' 23:59');
            $next = $this->account();
            $this->give($next, CarbonImmutable::parse($day)->addDay()->format('Y-m-d').' 00:00');

            $this->assertMember($late, $day);
            $this->assertNotMember($next, $day);
        }
    }

    public function test_the_number_of_queries_does_not_grow_with_the_accounts(): void
    {
        $one = [$this->account()->id];
        $many = [];
        for ($i = 0; $i < 6; $i++) {
            $user = $this->account();
            $this->give($user, '2026-04-10 18:00');
            $many[] = $user->id;
        }
        $this->history()->membersOn($this->day('2026-05-01'), $one);

        $forOne = $this->queries(fn () => $this->history()->membersOn($this->day('2026-05-01'), $one));

        $this->assertSame($forOne, $this->queries(fn () => $this->history()->membersOn($this->day('2026-05-01'), $many)));
        $this->assertLessThanOrEqual(5, $forOne);
        $this->assertLessThanOrEqual(5, $this->queries(fn () => $this->history()->movement($this->period('2026-05-01', '2026-05-31'))));
    }

    public function test_the_entries_the_core_writes_are_read(): void
    {
        $user = $this->account();
        $this->at('2026-04-10 18:00');
        $user->roles()->attach($this->role->id);
        $this->app->make(RoleAuditLoggerInterface::class)->roleAssigned($user, 'socio');
        $this->at('2026-12-22 12:00');

        $this->assertNotMember($user, '2026-04-09');
        $this->assertMember($user, '2026-04-10');
    }

    private function queries(callable $ask): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $ask();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function history(): AssociationMemberHistoryInterface
    {
        return $this->app->make(AssociationMemberHistoryInterface::class);
    }

    private function assertMember(UserModel $user, string $day): void
    {
        $this->assertStatus(AssociationMembershipStatus::Member, $user, $day);
    }

    private function assertNotMember(UserModel $user, string $day): void
    {
        $this->assertStatus(AssociationMembershipStatus::NotMember, $user, $day);
    }

    private function assertStatus(AssociationMembershipStatus $status, UserModel $user, string $day): void
    {
        $this->assertSame($status, $this->history()->membersOn($this->day($day), [$user->id])->statusOf($user->id), "On {$day}.");
    }

    /**
     * @param  callable(): mixed  $ask
     */
    private function assertUnavailable(callable $ask): void
    {
        try {
            $ask();
        } catch (AssociationMemberHistoryUnavailableException $exception) {
            $this->assertNull($exception->getPrevious());

            return;
        }

        $this->fail('The history should have been unavailable.');
    }

    /** An account created long before the history, unless told otherwise */
    private function account(string $createdAt = '2025-06-01 09:00'): UserModel
    {
        return UserModel::factory()->create(['created_at' => $this->instant($createdAt)]);
    }

    /** The role given as the core gives it: held, with its entry */
    private function give(UserModel $user, string $at): void
    {
        $this->hold($user, $at);
        $this->log($user, 'assigned', at: $at);
    }

    private function take(UserModel $user, string $at): void
    {
        DB::table('user_role')->where('user_id', $user->id)->where('role_id', $this->role->id)->delete();
        $this->log($user, 'removed', at: $at);
    }

    /** The role held, with no entry of when it was given */
    private function hold(UserModel $user, ?string $since): void
    {
        $since = $since === null ? null : $this->instant($since)->format('Y-m-d H:i:s');

        DB::table('user_role')->insert(['user_id' => $user->id, 'role_id' => $this->role->id, 'created_at' => $since, 'updated_at' => $since]);
    }

    private function log(UserModel $user, string $event, ?RoleModel $role = null, ?string $at = null): void
    {
        $role ??= $this->role;
        $entry = new RoleAuditEntryModel(['user_id' => $user->id, 'role_id' => $role->id, 'role_name' => $role->name, 'event' => $event, 'source' => 'panel']);
        $entry->created_at = $at === null ? now() : $this->instant($at);
        $entry->save();
    }

    private function configure(string $roleName, string $at): void
    {
        $this->at($at);
        $this->app->make(SettingsServiceInterface::class)->set(AssociationMembershipServiceInterface::SETTING_KEY, $roleName);
        $this->at('2026-12-22 12:00');
    }

    private function at(string $wallTime): void
    {
        $this->travelTo($this->instant($wallTime));
    }

    /** An instant told in the display zone, carried in the storage zone */
    private function instant(string $wallTime): Carbon
    {
        return Carbon::parse($wallTime, 'Europe/Madrid')->setTimezone(date_default_timezone_get());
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
