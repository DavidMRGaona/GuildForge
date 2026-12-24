<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use App\Domain\AccountDeletion\Exceptions\AccountDeletionRefusedException;
use App\Domain\Events\UserDeactivated;
use App\Domain\Events\UserRestored;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\AccountDeletion\AccountUse;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\AccountInactivityNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\AccountDeletion\AccountDeletionRequestedNotification;
use App\Notifications\AccountDeletion\DeletionsBlockedNotification;
use App\Notifications\AccountDeletion\ModulesToBeLeftOutNotification;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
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

        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;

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

        $deletion = $this->service()->request((string) $this->unusedAndWarned()->id, AccountDeletionReason::Inactivity)->deletion;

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

        $requested = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertTrue($requested->mailFailed, 'Whoever asked has to be told how to come back.');
        $this->assertSoftDeleted($user);
        $this->assertDatabaseHas('account_deletions', ['user_id' => $user->id]);
    }

    public function test_a_mail_the_settings_would_stop_is_not_said_to_be_sent(): void
    {
        Notification::fake();
        $this->app->make(SettingsServiceInterface::class)->set('mail_enabled', '0');
        $user = UserModel::factory()->create();

        $requested = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertTrue($requested->mailFailed);
        $this->assertSoftDeleted($user);
    }

    public function test_a_listener_that_fails_neither_stops_the_mail_nor_says_it_failed(): void
    {
        Notification::fake();
        Event::listen(UserDeactivated::class, static fn (): never => throw new RuntimeException('listener down'));
        $user = UserModel::factory()->create();

        $requested = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertFalse($requested->mailFailed);
        $this->assertSoftDeleted($user);
        Notification::assertSentToTimes($user, AccountDeletionRequestedNotification::class, 1);
    }

    public function test_what_fails_after_the_commit_neither_stops_the_mail_nor_says_it_failed(): void
    {
        Notification::fake();
        $log = Log::spy();
        UserModel::deleted(static function (): void {
            DB::afterCommit(static fn (): never => throw new RuntimeException('follow-up down'));
        });
        $user = UserModel::factory()->create();

        $requested = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertFalse($requested->mailFailed);
        $this->assertSoftDeleted($user);
        Notification::assertSentToTimes($user, AccountDeletionRequestedNotification::class, 1);
        $log->shouldHaveReceived('error')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'something that follows it failed')
            && $context === ['user_id' => (string) $user->id, 'exception' => RuntimeException::class])->once();
        $this->assertTrue($this->service()->cancel($requested->deletion->id));
    }

    public function test_what_fails_before_the_commit_is_not_hidden(): void
    {
        Notification::fake();
        UserModel::deleted(static fn (): never => throw new RuntimeException('observer down'));
        $user = UserModel::factory()->create();

        try {
            $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);
            $this->fail('Nothing was saved, so it cannot answer that it was.');
        } catch (RuntimeException $exception) {
            $this->assertSame('observer down', $exception->getMessage());
        }

        $this->assertNotSoftDeleted($user);
        $this->assertDatabaseCount('account_deletions', 0);
        Notification::assertNothingSent();
    }

    public function test_the_picture_survives_a_change_of_mind(): void
    {
        Storage::fake('images');
        Storage::disk('images')->put('avatars/ana.jpg', 'image');
        $user = UserModel::factory()->create(['avatar_public_id' => 'avatars/ana.jpg']);

        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;
        Storage::disk('images')->assertExists('avatars/ana.jpg');
        $this->assertTrue($this->service()->cancel($deletion->id));

        $this->assertSame('avatars/ana.jpg', $user->refresh()->avatar_public_id);
        Storage::disk('images')->assertExists('avatars/ana.jpg');
    }

    public function test_the_log_says_who_and_why_with_ids_only(): void
    {
        Notification::fake();
        $log = Log::spy();
        $user = UserModel::factory()->create(['name' => 'Ana Prueba', 'email' => 'ana@example.org']);

        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;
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

    public function test_a_notice_that_was_not_sent_is_tried_again_the_same_day(): void
    {
        $user = UserModel::factory()->create();
        UserModel::factory()->admin()->create();
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('queue down'));

        $this->assertRefusedPreview($user);

        Notification::fake();
        $this->assertRefusedPreview($user);
        $this->assertRefusedPreview($user);
        Notification::assertSentTimes(DeletionsBlockedNotification::class, 1);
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

    /**
     * @param  Closure(self): UserModel  $account
     */
    #[DataProvider('accountsAndMembership')]
    public function test_only_who_may_be_a_member_is_told_it_does_not_end_the_membership(Closure $account, bool $told): void
    {
        app()->setLocale('es');
        Notification::fake();
        $user = $account($this);

        $this->assertSame($told, $this->service()->preview((string) $user->id)->associationMember);
        $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $line = 'Esto cierra tu cuenta en la web. No es la baja como socio: para eso, escribe a la asociación.';
        Notification::assertSentTo($user, AccountDeletionRequestedNotification::class, static fn (AccountDeletionRequestedNotification $mail): bool => in_array($line, array_map(strval(...), $mail->toMail($user)->introLines), true) === $told);
    }

    /**
     * @return iterable<string, array{Closure(self): UserModel, bool}>
     */
    public static function accountsAndMembership(): iterable
    {
        $member = static function (): UserModel {
            $user = UserModel::factory()->create();
            $user->roles()->attach(RoleModel::query()->firstOrCreate(['name' => 'socio'], ['display_name' => 'Socio'])->id);

            return $user;
        };

        yield 'a member' => [$member, true];
        yield 'not a member' => [static fn (): UserModel => UserModel::factory()->create(), false];
        yield 'a check that fails' => [static function (self $test): UserModel {
            $membership = Mockery::mock(AssociationMembershipServiceInterface::class);
            $membership->shouldReceive('roleName')->andThrow(new RuntimeException('settings down'));
            $test->app->instance(AssociationMembershipServiceInterface::class, $membership);

            return UserModel::factory()->create();
        }, true];
        yield 'no usable role in the settings' => [static function (self $test): UserModel {
            $test->app->make(SettingsServiceInterface::class)->set('association_member_role', 'admin');

            return UserModel::factory()->create();
        }, true];
    }

    public function test_the_preview_says_what_stays_and_changes_nothing(): void
    {
        $this->offerPersonalData(
            new FakePersonalDataSource('members.register', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(now()->addYears(6), 'La ley obliga'), label: 'Libro de socios'),
            new FakePersonalDataSource('forum.posts'),
        );
        $this->app->make(PersonalDataSourceRegistryInterface::class)->markUndeclared('inventory');
        $this->withInactiveModules(['surveys'], ['Tablón antiguo']);
        $user = UserModel::factory()->create();

        $preview = $this->service()->preview((string) $user->id);

        $this->assertSame('2027-01-05', $preview->dueAt->format('Y-m-d'));
        $this->assertSame(['Libro de socios'], array_map(static fn ($source): string => $source->label, $preview->retained));
        $this->assertSame(['surveys'], $preview->modulesLeftOut->inactive);
        $this->assertSame(['inventory'], $preview->modulesLeftOut->undeclared);
        $this->assertSame(['Tablón antiguo'], $preview->modulesLeftOut->uninstalled, 'Turning it on is not enough: it has to be installed again.');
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

        Notification::assertSentTo($admin, ModulesToBeLeftOutNotification::class, static fn (ModulesToBeLeftOutNotification $notice): bool => $notice->inactiveModules === ['surveys']
            && $notice->undeclaredModules === [] && $notice->accounts === 1);
        Notification::assertNotSentTo($member, ModulesToBeLeftOutNotification::class);
    }

    public function test_the_administration_is_told_of_modules_uninstalled_leaving_their_data(): void
    {
        Notification::fake();
        $admin = UserModel::factory()->admin()->create();
        $this->withInactiveModules([], ['Tablón antiguo']);

        $this->service()->request((string) UserModel::factory()->create()->id, AccountDeletionReason::OwnRequest);

        Notification::assertSentTo($admin, ModulesToBeLeftOutNotification::class, static fn (ModulesToBeLeftOutNotification $notice): bool => $notice->inactiveModules === []
            && $notice->uninstalledModules === ['Tablón antiguo']);
    }

    public function test_it_is_refused_when_the_uninstalled_modules_cannot_be_told_apart(): void
    {
        $this->offerPersonalData();
        $modules = Mockery::mock(InactiveModulesInterface::class);
        // The erasure reads them first; it is the second time that fails
        $modules->shouldReceive('read')->once()->andReturn(new ModulesNotRunningDTO([], []));
        $modules->shouldReceive('read')->andThrow(new RuntimeException('modules down'));
        $this->app->instance(InactiveModulesInterface::class, $modules);
        $user = UserModel::factory()->create();

        $this->expectExceptionObject(AccountDeletionRefusedException::because(AccountDeletionRefusal::PersonalDataUnavailable));
        $this->service()->preview((string) $user->id);
    }

    public function test_the_administration_is_told_of_modules_that_do_not_say_what_they_keep(): void
    {
        Notification::fake();
        $admin = UserModel::factory()->admin()->create();
        $this->app->make(PersonalDataSourceRegistryInterface::class)->markUndeclared('inventory');

        $this->service()->request((string) UserModel::factory()->create()->id, AccountDeletionReason::OwnRequest);

        Notification::assertSentTo($admin, ModulesToBeLeftOutNotification::class, static fn (ModulesToBeLeftOutNotification $notice): bool => $notice->inactiveModules === []
            && $notice->undeclaredModules === ['inventory']);
    }

    /**
     * @param  list<string>  $inactive
     * @param  list<string>  $undeclared
     * @param  list<string>  $uninstalled
     * @param  list<string>  $expected
     */
    #[DataProvider('modulesLeftOut')]
    public function test_the_notice_has_a_line_for_each_kind_of_module(array $inactive, array $undeclared, array $uninstalled, array $expected): void
    {
        app()->setLocale('es');
        $notice = new ModulesToBeLeftOutNotification(1, $inactive, $undeclared, $uninstalled, '2027-01-05T10:00:00+01:00');
        $admin = UserModel::factory()->admin()->create();

        $this->assertSame([
            'Hay una cuenta pendiente de borrar el 05/01/2027.',
            ...$expected,
            'Una vez borrada una cuenta, no se puede repetir.',
        ], $notice->toMail($admin)->introLines);
        // The bell says what happens; what to do has room in the mail only
        $this->assertStringNotContainsString('Una vez borrada', (string) $notice->toSiteNotification($admin)->body);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>, list<string>}>
     */
    public static function modulesLeftOut(): iterable
    {
        $off = 'Estos módulos están instalados, pero no funcionan ahora, y conservarían sus datos: Encuestas.';
        $turnOn = 'Activa antes de esa fecha los que no funcionan.';
        $silent = 'Estos módulos no declaran qué datos personales guardan y podrían conservar alguno: Inventario, Foro.';
        $update = 'Actualiza los que no declaran sus datos, si hay una versión que lo haga, o revísalos a mano.';

        $gone = 'Estos módulos se desinstalaron sin borrar sus datos, y los conservarían: Tablón antiguo.';
        $install = 'Vuelve a instalar y a habilitar antes de esa fecha los desinstalados.';

        yield 'not running' => [['Encuestas'], [], [], [$off, $turnOn]];
        yield 'not declared' => [[], ['Inventario', 'Foro'], [], [$silent, $update]];
        yield 'uninstalled' => [[], [], ['Tablón antiguo'], [$gone, $install]];
        yield 'all of them' => [['Encuestas'], ['Inventario', 'Foro'], ['Tablón antiguo'], [$off, $gone, $silent, $turnOn, $install, $update]];
    }

    public function test_the_modules_notice_counts_only_those_still_to_come(): void
    {
        Notification::fake();
        $admin = UserModel::factory()->admin()->create();
        $this->service()->request((string) UserModel::factory()->create()->id, AccountDeletionReason::OwnRequest);
        // Its day passed and it could not be erased: still here, but no longer something to be in time for
        Carbon::setTestNow('2027-02-01 10:00:00');
        $this->withInactiveModules(['surveys']);

        $deletion = $this->service()->request((string) UserModel::factory()->create()->id, AccountDeletionReason::OwnRequest)->deletion;

        Notification::assertSentTo($admin, ModulesToBeLeftOutNotification::class, static fn (ModulesToBeLeftOutNotification $notice): bool => $notice->accounts === 1
            && Carbon::parse($notice->firstDue)->equalTo($deletion->dueAt));
    }

    public function test_accounts_leaving_for_lack_of_use_are_not_told_one_by_one(): void
    {
        Notification::fake();
        UserModel::factory()->admin()->create();
        $user = $this->unusedAndWarned();
        $this->withInactiveModules(['surveys']);

        $this->service()->request((string) $user->id, AccountDeletionReason::Inactivity);

        Notification::assertSentTo($user, AccountDeletionRequestedNotification::class);
        Notification::assertSentTimes(ModulesToBeLeftOutNotification::class, 0);
    }

    public function test_an_earlier_request_left_behind_stops_nothing_and_erases_nobody(): void
    {
        $user = UserModel::factory()->create();
        $first = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;
        // Back around the model's events, so its row stays
        DB::table('users')->where('id', $user->id)->update(['deleted_at' => null]);

        $second = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame([$second->id], AccountDeletionModel::query()->pluck('id')->all());

        DB::table('users')->where('id', $user->id)->update(['deleted_at' => null]);
        // Now it is the administration who deactivates it: nobody asked for its data to go
        UserModel::query()->findOrFail($user->id)->delete();
        $this->assertDatabaseCount('account_deletions', 0);
    }

    public function test_deactivating_an_account_already_leaving_keeps_its_day(): void
    {
        $user = UserModel::factory()->create();
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;

        UserModel::query()->withTrashed()->findOrFail($user->id)->delete();

        $this->assertDatabaseHas('account_deletions', ['id' => $deletion->id]);
    }

    public function test_a_copy_read_before_the_request_does_not_take_it_back(): void
    {
        $user = UserModel::factory()->create();
        // The panel had the account open, still active, when its owner asked for the deletion
        $stale = UserModel::query()->findOrFail($user->id);
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;

        $stale->delete();

        $this->assertDatabaseHas('account_deletions', ['id' => $deletion->id]);
        $this->assertTrue($this->service()->cancel($deletion->id), 'The link still works.');
    }

    public function test_the_password_cannot_be_reset_while_it_waits(): void
    {
        $user = UserModel::factory()->create();
        $token = Password::createToken($user);
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;
        Notification::fake();

        $this->assertSame(Password::INVALID_USER, Password::sendResetLink(['email' => $user->email]));
        // Nor with a link asked for before leaving
        $status = Password::reset(
            ['email' => $user->email, 'password' => 'new-password', 'token' => $token],
            static fn (UserModel $account): bool => $account->forceFill(['password' => 'new-password'])->save(),
        );

        $this->assertSame(Password::INVALID_USER, $status);
        Notification::assertNothingSent();
        $this->assertTrue($this->service()->cancel($deletion->id));
        $this->assertTrue(Hash::check('password', $user->refresh()->password), 'It comes back with the password it had.');
    }

    public function test_cancelling_brings_everything_back_once(): void
    {
        Notification::fake();
        Event::fake([UserRestored::class]);
        $user = UserModel::factory()->editor()->create(['name' => 'Ana Prueba']);
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;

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
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;
        UserModel::factory()->create()->roles()->attach($role->id);

        $this->assertTrue($this->service()->cancel($deletion->id));

        $this->assertSame(0, $user->roles()->count());
    }

    public function test_it_cannot_be_cancelled_after_its_day(): void
    {
        $user = UserModel::factory()->create();
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;

        Carbon::setTestNow($deletion->dueAt);

        $this->assertNull($this->service()->cancellable($deletion->id));
        $this->assertFalse($this->service()->cancel($deletion->id));
        $this->assertSoftDeleted($user);
        $this->assertDatabaseHas('account_deletions', ['id' => $deletion->id]);
    }

    public function test_the_link_never_undoes_what_the_administration_did(): void
    {
        $user = UserModel::factory()->create();
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;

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
        $first = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;
        $this->service()->cancel($first->id);
        $second = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;

        $this->assertFalse($this->service()->cancel($first->id));
        $this->assertSoftDeleted($user);
        $this->assertTrue($this->service()->cancel($second->id));
    }

    public function test_anonymizing_from_the_panel_ends_it_too(): void
    {
        $user = UserModel::factory()->create();
        $deletion = $this->service()->request((string) $user->id, AccountDeletionReason::OwnRequest)->deletion;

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

    /** Only such an account leaves for lack of use (core#1060) */
    private function unusedAndWarned(): UserModel
    {
        $this->app->make(AccountUse::class)->startCounting();
        $user = UserModel::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['last_active_at' => '2024-01-01 10:00:00']);
        AccountInactivityNoticeModel::query()->create(['user_id' => $user->id, 'created_at' => '2026-11-20 10:00:00', 'sent_at' => '2026-11-20 10:00:00', 'leaves_at' => '2026-12-20 10:00:00', 'arrived_at' => '2026-11-23 10:00:00']);

        return $user;
    }

    private function service(): AccountDeletionInterface
    {
        return $this->app->make(AccountDeletionInterface::class);
    }

    private function assertRefusedPreview(UserModel $user): void
    {
        try {
            $this->service()->preview((string) $user->id);
            $this->fail('Expected a refusal.');
        } catch (AccountDeletionRefusedException $refused) {
            $this->assertSame(AccountDeletionRefusal::GracePeriodUnavailable, $refused->reason);
        }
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
