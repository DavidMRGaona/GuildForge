<?php

declare(strict_types=1);

namespace Tests\Feature\Authorization;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Authorization\Services\MemberRoleServiceInterface;
use App\Application\Authorization\Services\RoleServiceInterface;
use App\Application\Services\AuthServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Application\TwoFactor\Services\TwoFactorChallengeInterface;
use App\Domain\Events\AssociationRoleLost;
use App\Domain\Events\RoleDeleted;
use App\Domain\Events\RolePermissionsChanged;
use App\Domain\Events\TwoFactorRolesPaused;
use App\Domain\Events\UserActiveRolesChanged;
use App\Domain\Events\UserAnonymized;
use App\Domain\Events\UserDeactivated;
use App\Domain\Events\UserLoggedIn;
use App\Domain\Events\UserLoggedOut;
use App\Domain\Events\UserPasswordChanged;
use App\Domain\Events\UserProfileUpdated;
use App\Domain\Events\UserRegistered;
use App\Domain\Events\UserRestored;
use App\Domain\Events\UserRolesChanged;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Infrastructure\Authorization\Services\RoleChangeAnnouncer;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\VerifyPendingEmailNotification;
use App\Notifications\WelcomeNotification;
use ArrayObject;
use Closure;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Authorization\FillsRolePermissionTabs;
use Tests\Support\Filament\AdminPanel;
use Tests\TestCase;

/**
 * What an account or role event announces is already saved, so a module that fails when it hears it is
 * logged and costs neither the answer nor whatever comes next (core#1191). Erasing somebody is the exception.
 */
final class FailingAccountListenersTest extends TestCase
{
    use FillsRolePermissionTabs;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        foreach (['member', 'game-master', 'socio'] as $role) {
            RoleModel::query()->firstOrCreate(['name' => $role], ['display_name' => $role]);
        }
    }

    /**
     * @param  class-string  $event
     * @param  Closure(UserModel): mixed  $change
     */
    #[DataProvider('changes')]
    public function test_a_listener_that_fails_never_breaks_the_change(string $event, Closure $change): void
    {
        $user = UserModel::factory()->create();
        $this->failOn($event);
        $log = Log::spy();

        $change($user);

        $log->shouldHaveReceived('error')
            ->withArgs(static fn (string $message, array $context): bool => $message === 'A listener of '.class_basename($event).' failed'
                // Who and what kind of failure, never the message: it may carry personal data
                && $context === ['user_id' => $user->id, 'exception' => RuntimeException::class])
            ->once();
    }

    /**
     * @return iterable<string, array{class-string, Closure(UserModel): mixed}>
     */
    public static function changes(): iterable
    {
        yield 'deactivating an account' => [UserDeactivated::class, static fn (UserModel $user): mixed => $user->delete()];
        yield 'restoring an account' => [UserRestored::class, static function (UserModel $user): void {
            UserModel::withoutEvents(static fn (): ?bool => $user->delete());
            $user->restore();
        }];
        yield 'giving a role' => [UserRolesChanged::class, static function (UserModel $user): void {
            app(AuthorizationServiceInterface::class)->assignRole($user, 'game-master');
        }];
        yield 'signing in after the challenge' => [UserLoggedIn::class, static function (UserModel $user): void {
            self::assertTrue(app(TwoFactorChallengeInterface::class)->signIn(session()->driver(), $user->id, false));
        }];
        yield 'choosing a public name' => [UserProfileUpdated::class, static function (UserModel $user): void {
            $user->forceFill(['display_name' => null])->saveQuietly();
            self::assertTrue(app(AuthServiceInterface::class)->choosePublicName($user->id, 'Ana'));
        }];
        yield 'losing the association role' => [AssociationRoleLost::class, static function (UserModel $user): void {
            RoleModel::query()->where('name', 'game-master')->update(['requires_association_member' => true]);
            app(AuthorizationServiceInterface::class)->syncRoles($user, ['socio', 'game-master']);
            app(AuthorizationServiceInterface::class)->removeRole($user, 'socio');
        }];
        yield 'giving a role that waits for two-factor' => [TwoFactorRolesPaused::class, static function (UserModel $user): void {
            RoleModel::query()->where('name', 'game-master')->update(['requires_two_factor' => true]);
            app(AuthorizationServiceInterface::class)->assignRole($user, 'game-master');
        }];
    }

    /**
     * @param  class-string  $event
     * @param  Closure(RoleModel): mixed  $change
     */
    #[DataProvider('roleChanges')]
    public function test_a_listener_that_fails_never_breaks_a_role_change(string $event, Closure $change): void
    {
        $role = RoleModel::query()->where('name', 'game-master')->firstOrFail();
        PermissionModel::query()->firstOrCreate(['key' => 'events.create'], ['label' => 'x', 'resource' => 'events', 'action' => 'create']);
        $this->failOn($event);
        $log = Log::spy();

        $change($role);

        $log->shouldHaveReceived('error')
            ->with('A listener of '.class_basename($event).' failed', ['role_id' => $role->id, 'exception' => RuntimeException::class])
            ->once();
    }

    /**
     * @return iterable<string, array{class-string, Closure(RoleModel): mixed}>
     */
    public static function roleChanges(): iterable
    {
        yield 'deleting it' => [RoleDeleted::class, static function (RoleModel $role): void {
            app(RoleServiceInterface::class)->delete($role->id);
        }];
        yield 'its permissions' => [RolePermissionsChanged::class, static function (RoleModel $role): void {
            app(RoleServiceInterface::class)->syncPermissions($role->id, ['events.create']);
        }];
    }

    public function test_the_role_form_saves_all_the_same(): void
    {
        $this->signInOnThePanel();
        $role = RoleModel::query()->where('name', 'game-master')->firstOrFail();
        $create = PermissionModel::query()->firstOrCreate(['key' => 'events.create'], ['label' => 'x', 'resource' => 'events', 'action' => 'create']);
        $this->failOn(RolePermissionsChanged::class);

        $this->tickPermissions(Livewire::test(EditRole::class, ['record' => $role->getRouteKey()]), [$create->id])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();
    }

    public function test_the_panel_drops_the_roles_filled_up_meanwhile_after_a_restore(): void
    {
        $this->signInOnThePanel();
        RoleModel::query()->where('name', 'game-master')->update(['max_holders' => 1]);
        $user = UserModel::factory()->create();
        app(AuthorizationServiceInterface::class)->assignRole($user, 'game-master');
        $user->delete();
        app(AuthorizationServiceInterface::class)->assignRole(UserModel::factory()->create(), 'game-master');
        $this->failOn(UserRestored::class);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction(RestoreAction::class)
            ->assertNotified(__('filament.users.actions.restored'));

        $user = UserModel::query()->findOrFail($user->id);
        $this->assertFalse($user->roles()->where('name', 'game-master')->exists());
    }

    public function test_the_panel_still_sends_the_link_to_the_new_address(): void
    {
        $this->signInOnThePanel();
        $user = UserModel::factory()->create();
        $this->failOn(UserProfileUpdated::class);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['name' => 'Ana', 'email' => 'new@example.com'])
            ->call('save')
            ->assertHasNoFormErrors();

        Notification::assertSentTo($user, VerifyPendingEmailNotification::class);
    }

    public function test_registering_goes_on_to_the_welcome_mail_and_signs_in(): void
    {
        $this->failOn(UserRegistered::class);
        $this->failOn(UserLoggedIn::class);

        $this->post(route('register'), [
            'name' => 'Ana García',
            'display_name' => 'Ana',
            'email' => 'ana@example.com',
            'password' => 'Una-clave-larga-1',
            'password_confirmation' => 'Una-clave-larga-1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $user = UserModel::query()->where('email', 'ana@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        Notification::assertSentTo($user, WelcomeNotification::class);
    }

    public function test_changing_the_password_says_it_was_changed(): void
    {
        $user = UserModel::factory()->create();
        $this->failOn(UserPasswordChanged::class);

        $this->assertTrue(app(AuthServiceInterface::class)->changePassword($user->id, 'password', 'another-password'));

        $this->assertTrue(Hash::check('another-password', $user->refresh()->password));
    }

    public function test_setting_the_password_with_a_link_says_it_was_changed(): void
    {
        $user = UserModel::factory()->create();
        $this->failOn(UserPasswordChanged::class);

        $this->assertTrue(app(AuthServiceInterface::class)->resetPassword(Password::createToken($user), $user->email, 'another-password'));

        $this->assertTrue(Hash::check('another-password', $user->refresh()->password));
    }

    public function test_saving_the_profile_says_it_was_saved(): void
    {
        $user = UserModel::factory()->create();
        $this->failOn(UserProfileUpdated::class);

        $this->actingAs($user)
            ->post(route('profile.update'), ['name' => 'Ana García', 'display_name' => 'Ana', 'email' => $user->email])
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_nobody_is_kept_signed_in(): void
    {
        $this->actingAs(UserModel::factory()->create());
        $this->failOn(UserLoggedOut::class);

        $this->post(route('logout'))->assertRedirect();

        $this->assertFalse(Auth::check());
    }

    public function test_every_account_of_a_bulk_change_is_announced(): void
    {
        $users = UserModel::factory()->count(2)->create();
        $heard = $this->failOn(UserRolesChanged::class);

        app(MemberRoleServiceInterface::class)->assignToAllUsers();

        $this->assertEqualsCanonicalizing($users->modelKeys(), array_column($heard->getArrayCopy(), 'userId'));
    }

    public function test_every_holder_of_a_role_that_turns_off_is_announced_and_told(): void
    {
        $holders = UserModel::factory()->count(2)->create();
        $holders->each(static fn (UserModel $user) => app(AuthorizationServiceInterface::class)->assignRole($user, 'game-master'));
        RoleModel::query()->where('name', 'game-master')->update(['requires_two_factor' => true]);
        $heard = $this->failOn(UserActiveRolesChanged::class);
        $paused = $this->failOn(TwoFactorRolesPaused::class);

        app(RoleChangeAnnouncer::class)->announceTwoFactorRequirementChange('game-master', true);

        $this->assertEqualsCanonicalizing($holders->modelKeys(), array_column($heard->getArrayCopy(), 'userId'));
        $this->assertEqualsCanonicalizing($holders->modelKeys(), array_column($paused->getArrayCopy(), 'userId'));
    }

    public function test_whoever_erases_an_account_hears_that_a_module_could_not_erase_its_copy(): void
    {
        $user = UserModel::factory()->create();
        $this->failOn(UserAnonymized::class);

        $this->expectException(RuntimeException::class);

        app(UserServiceInterface::class)->anonymize($user->id);
    }

    private function signInOnThePanel(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Filament::setCurrentPanel(AdminPanel::get());
    }

    /**
     * @param  class-string  $event
     * @return ArrayObject<int, object> the events it heard
     */
    private function failOn(string $event): ArrayObject
    {
        /** @var ArrayObject<int, object> $heard */
        $heard = new ArrayObject;
        Event::listen($event, static function (object $event) use ($heard): never {
            $heard->append($event);

            throw new RuntimeException('new@example.com could not be reached');
        });

        return $heard;
    }
}
