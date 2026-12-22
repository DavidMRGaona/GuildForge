<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use App\Domain\AccountDeletion\Exceptions\AccountDeletionRefusedException;
use App\Domain\Events\UserDeactivated;
use App\Domain\Events\UserRestored;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\AccountDeletion\AccountDeletionRequestedNotification;
use App\Notifications\AccountDeletion\DeletionsBlockedNotification;
use App\Notifications\AccountDeletion\InactiveModulesNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\OffersPersonalDataSources;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/**
 * Accounts on their way out (core#1057): deactivated at once, back with the link until the day fixed
 * when it was asked for.
 */
final class AccountDeletionServiceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use OffersPersonalDataSources;

    protected function setUp(): void
    {
        parent::setUp();

        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        Carbon::setTestNow('2026-12-22 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_account_is_deactivated_and_its_day_fixed(): void
    {
        Notification::fake();
        $user = UserModel::factory()->create();

        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertSoftDeleted($user);
        $this->assertNull($user->refresh()->anonymized_at);
        $this->assertSame('2027-01-05 10:00:00', $deletion->dueAt->format('Y-m-d H:i:s'));
        $row = AccountDeletionModel::query()->sole();
        $this->assertSame($deletion->id, $row->id);
        $this->assertSame(AccountDeletionReason::OwnRequest, $row->reason);
        $this->assertTrue($row->due_at->equalTo($deletion->dueAt));
        $this->assertTrue($row->requested_at->equalTo(Carbon::now()));

        // The day was promised in the mail: a later change does not move it
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::DeletionGrace, 30));
        $this->app->forgetScopedInstances();
        $this->assertTrue($this->service()->cancellable($deletion->id)?->dueAt == $deletion->dueAt);
    }

    public function test_it_uses_the_period_in_force_when_asked_for(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::DeletionGrace, 7));

        $deletion = $this->service()->request((string) UserModel::factory()->create()->id, AccountDeletionReason::Inactivity);

        $this->assertSame('2026-12-29', $deletion->dueAt->format('Y-m-d'));
        $this->assertSame(AccountDeletionReason::Inactivity, $deletion->reason);
    }

    public function test_without_a_readable_period_nothing_happens(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $user = UserModel::factory()->create();

        $this->assertRefused(AccountDeletionRefusal::GracePeriodUnavailable, $user);
    }

    public function test_every_session_ends_and_the_remember_cookie_with_them(): void
    {
        config(['session.driver' => 'database']);
        $user = UserModel::factory()->create(['remember_token' => 'old-token']);
        $other = UserModel::factory()->create();
        foreach ([$user, $user, $other] as $owner) {
            DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        }

        $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['user_id' => $other->id]);
        $user->refresh();
        $this->assertNotSame('old-token', $user->remember_token);
        // Any other driver: no session holds the new seal, so none survives a cancellation either
        $this->assertNotNull($user->getAttribute('session_seal'));
    }

    public function test_its_owner_is_mailed_after_the_commit_and_the_deactivation_announced(): void
    {
        Notification::fake();
        Event::fake([UserDeactivated::class]);
        $user = UserModel::factory()->create();

        DB::transaction(function () use ($user): void {
            $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);
            Notification::assertNothingSent();
        });

        Notification::assertSentToTimes($user, AccountDeletionRequestedNotification::class, 1);
        Event::assertDispatched(UserDeactivated::class, static fn (UserDeactivated $event): bool => $event->userId === (string) $user->id);
    }

    public function test_a_mail_that_cannot_be_queued_does_not_undo_it(): void
    {
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('queue down'));
        $user = UserModel::factory()->create();

        $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertSoftDeleted($user);
        $this->assertDatabaseHas('account_deletions', ['user_id' => $user->id]);
    }

    public function test_the_log_says_who_and_why_with_ids_only(): void
    {
        Notification::fake();
        $log = Log::spy();
        $user = UserModel::factory()->create(['name' => 'Ana Prueba', 'email' => 'ana@example.org']);

        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);
        $this->service()->cancel($deletion->id);

        $log->shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $message === 'Account deletion requested'
            && $context === ['user_id' => (string) $user->id, 'reason' => 'self'])->once();
        $log->shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $message === 'Account deletion cancelled'
            && $context === ['user_id' => (string) $user->id, 'reason' => 'self'])->once();
    }

    public function test_accounts_that_are_not_there_are_refused(): void
    {
        $gone = UserModel::factory()->create();
        $gone->delete();

        foreach ([(string) $gone->id, (string) Str::uuid(), 'nobody'] as $id) {
            try {
                $this->service()->request($id, AccountDeletionReason::OwnRequest);
                $this->fail('Expected a refusal.');
            } catch (AccountDeletionRefusedException $refused) {
                $this->assertSame(AccountDeletionRefusal::UnknownAccount, $refused->reason);
            }
        }

        $this->assertDatabaseCount('account_deletions', 0);
    }

    public function test_the_only_administrator_cannot_leave(): void
    {
        $admin = UserModel::factory()->admin()->create();
        // Neither a deactivated nor an anonymized administrator can look after the site
        UserModel::factory()->admin()->create()->delete();
        UserModel::factory()->admin()->create(['anonymized_at' => now()]);

        $this->assertRefused(AccountDeletionRefusal::LastAdministrator, $admin);

        UserModel::factory()->admin()->create();
        $this->service()->request((string) $admin->id, AccountDeletionReason::OwnRequest);
        $this->assertSoftDeleted($admin);
    }

    public function test_it_is_refused_while_a_personal_data_source_fails(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('forum.posts', erase: static fn (): never => throw new RuntimeException('down')));

        $this->assertRefused(AccountDeletionRefusal::PersonalDataUnavailable, UserModel::factory()->create());
    }

    public function test_the_administration_learns_once_a_day_that_nobody_can_leave(): void
    {
        Notification::fake();
        $admin = UserModel::factory()->admin()->create();
        $user = UserModel::factory()->create();
        $this->offerPersonalData(new FakePersonalDataSource('forum.posts', erase: static fn (): never => throw new RuntimeException('down')));

        // The dialog, the confirmation and another person, all within the day
        $this->assertRefused(AccountDeletionRefusal::PersonalDataUnavailable, $user);
        $this->assertRefused(AccountDeletionRefusal::PersonalDataUnavailable, UserModel::factory()->create());

        Notification::assertSentToTimes($admin, DeletionsBlockedNotification::class, 1);
        Notification::assertSentTo($admin, DeletionsBlockedNotification::class, static fn (DeletionsBlockedNotification $notice): bool => $notice->sources === ['forum.posts']);
        Notification::assertNotSentTo($user, DeletionsBlockedNotification::class);

        // Another cause is told on its own, and the same one again the next day
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $this->assertRefused(AccountDeletionRefusal::GracePeriodUnavailable, $user);
        Notification::assertSentToTimes($admin, DeletionsBlockedNotification::class, 2);
        Carbon::setTestNow('2026-12-23 10:00:01');
        $this->assertRefused(AccountDeletionRefusal::GracePeriodUnavailable, $user);
        Notification::assertSentToTimes($admin, DeletionsBlockedNotification::class, 3);
    }

    public function test_refusals_that_only_concern_the_account_are_told_to_nobody_else(): void
    {
        Notification::fake();

        $this->assertRefused(AccountDeletionRefusal::LastAdministrator, UserModel::factory()->admin()->create());

        Notification::assertNothingSent();
    }

    public function test_an_administrator_whose_role_is_paused_still_counts(): void
    {
        $leaving = UserModel::factory()->admin()->create();
        RoleModel::query()->where('name', 'admin')->update(['requires_two_factor' => true]);
        // Without two-factor authentication its role is paused, but it only has to turn it on
        UserModel::factory()->admin()->create();

        $this->service()->request((string) $leaving->id, AccountDeletionReason::OwnRequest);

        $this->assertSoftDeleted($leaving);
    }

    public function test_the_only_administrator_cannot_leave_for_lack_of_use_either(): void
    {
        $admin = UserModel::factory()->admin()->create();

        $this->expectExceptionObject(AccountDeletionRefusedException::because(AccountDeletionRefusal::LastAdministrator));

        $this->service()->request((string) $admin->id, AccountDeletionReason::Inactivity);
    }

    public function test_the_preview_says_what_stays_and_changes_nothing(): void
    {
        $this->offerPersonalData(
            new FakePersonalDataSource('members.register', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(now()->addYears(6), 'La ley obliga'), label: 'Libro de socios'),
            new FakePersonalDataSource('forum.posts'),
        );
        $this->withInactiveModules(['surveys']);
        $user = UserModel::factory()->create();

        $preview = $this->service()->preview((string) $user->id);

        $this->assertSame('2027-01-05', $preview->dueAt->format('Y-m-d'));
        $this->assertSame(['Libro de socios'], array_map(static fn ($source): string => $source->label, $preview->retainedByLaw));
        $this->assertSame(['surveys'], $preview->inactiveModules);
        $this->assertNotSoftDeleted($user);
        $this->assertDatabaseCount('account_deletions', 0);
    }

    public function test_the_administration_is_told_of_modules_that_would_keep_their_data(): void
    {
        Notification::fake();
        $admin = UserModel::factory()->admin()->create();
        $member = UserModel::factory()->create();
        $this->withInactiveModules(['surveys']);

        $this->service()->request((string) $member->id, AccountDeletionReason::OwnRequest);

        Notification::assertSentTo($admin, InactiveModulesNotification::class, static fn (InactiveModulesNotification $notice): bool => $notice->modules === ['surveys'] && $notice->accounts === 1);
        Notification::assertNotSentTo($member, InactiveModulesNotification::class);
    }

    public function test_cancelling_brings_everything_back_once(): void
    {
        Notification::fake();
        Event::fake([UserRestored::class]);
        $user = UserModel::factory()->editor()->create(['name' => 'Ana Prueba']);
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertTrue($this->service()->cancel($deletion->id));

        $this->assertNotSoftDeleted($user);
        $this->assertSame(['editor'], $user->refresh()->roles()->pluck('name')->all());
        $this->assertSame('Ana Prueba', $user->name);
        $this->assertDatabaseCount('account_deletions', 0);
        Event::assertDispatchedTimes(UserRestored::class, 1);
        $this->assertFalse($this->service()->cancel($deletion->id), 'The link works once.');
        $this->assertNull($this->service()->cancellable($deletion->id));
    }

    public function test_a_role_that_filled_up_meanwhile_does_not_come_back(): void
    {
        $role = RoleModel::query()->create(['name' => 'treasurer', 'display_name' => 'Tesorería', 'max_holders' => 1]);
        $user = UserModel::factory()->create();
        $user->roles()->attach($role->id);
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);
        UserModel::factory()->create()->roles()->attach($role->id);

        $this->assertTrue($this->service()->cancel($deletion->id));

        $this->assertSame(0, $user->roles()->count());
    }

    public function test_it_cannot_be_cancelled_after_its_day(): void
    {
        $user = UserModel::factory()->create();
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        Carbon::setTestNow($deletion->dueAt);

        $this->assertNull($this->service()->cancellable($deletion->id));
        $this->assertFalse($this->service()->cancel($deletion->id));
        $this->assertSoftDeleted($user);
        $this->assertDatabaseHas('account_deletions', ['id' => $deletion->id]);
    }

    public function test_the_link_never_undoes_what_the_administration_did(): void
    {
        $user = UserModel::factory()->create();
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        // Restored from the panel, and later deactivated by the administration
        UserModel::query()->withTrashed()->findOrFail($user->id)->restore();
        $this->assertDatabaseCount('account_deletions', 0);
        UserModel::query()->findOrFail($user->id)->delete();

        $this->assertFalse($this->service()->cancel($deletion->id));
        $this->assertSoftDeleted($user);
        $this->assertFalse($this->service()->cancel((string) Str::uuid()));
        $this->assertFalse($this->service()->cancel('nonsense'));
    }

    public function test_an_earlier_link_does_not_cancel_a_later_deletion(): void
    {
        $user = UserModel::factory()->create();
        $first = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);
        $this->service()->cancel($first->id);
        $second = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertFalse($this->service()->cancel($first->id));
        $this->assertSoftDeleted($user);
        $this->assertTrue($this->service()->cancel($second->id));
    }

    public function test_anonymizing_from_the_panel_ends_it_too(): void
    {
        $user = UserModel::factory()->create();
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);

        $this->assertDatabaseCount('account_deletions', 0);
        $this->assertFalse($this->service()->cancel($deletion->id));
    }

    public function test_which_accounts_wait(): void
    {
        $waiting = UserModel::factory()->create();
        $deactivated = UserModel::factory()->create();
        $deactivated->delete();
        $this->service()->request((string) $waiting->id, AccountDeletionReason::OwnRequest);

        $pending = $this->service()->pendingAmong([(string) $waiting->id, (string) $deactivated->id]);

        $this->assertSame([(string) $waiting->id], array_keys($pending));
        $this->assertSame([], $this->service()->pendingAmong([]));
    }

    private function service(): AccountDeletionInterface
    {
        return $this->app->make(AccountDeletionInterface::class);
    }

    private function assertRefused(AccountDeletionRefusal $reason, UserModel $user): void
    {
        foreach (['preview', 'request'] as $method) {
            try {
                $method === 'preview'
                    ? $this->service()->preview((string) $user->id)
                    : $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);
                $this->fail('Expected a refusal.');
            } catch (AccountDeletionRefusedException $refused) {
                $this->assertSame($reason, $refused->reason);
            }
        }

        $this->assertNotSoftDeleted($user);
        $this->assertDatabaseCount('account_deletions', 0);
    }
}
