<?php

declare(strict_types=1);

namespace Tests\Feature\AccountDeletion;

use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\AccountRestorationInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Authorization\Services\RoleAuditLoggerInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\AccountDeletion\Enums\AccountRestorationOutcome;
use App\Domain\Events\UserRestored;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** Bringing a deactivated account back from the panel (core#1271) */
final class AccountRestorationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_deactivated_account_comes_back_and_the_modules_hear_of_it_once(): void
    {
        $user = $this->deactivated();
        DeactivatedAccountModel::query()->create(['user_id' => (string) $user->id, 'kept_at' => now()]);
        Event::fake([UserRestored::class]);

        $this->assertNull($this->service()->obstacle((string) $user->id));
        $restoration = $this->service()->restore((string) $user->id);

        $this->assertSame([AccountRestorationOutcome::Restored, []], [$restoration->outcome, $restoration->droppedRoles]);
        $this->assertNotSoftDeleted($user);
        $this->assertDatabaseCount('deactivated_accounts', 0);
        Event::assertDispatchedTimes(UserRestored::class, 1);
    }

    public function test_one_on_its_way_out_is_not_any_more(): void
    {
        Notification::fake();
        $user = UserModel::factory()->create();
        $this->app->make(AccountDeletionInterface::class)->request((string) $user->id, AccountDeletionReason::OwnRequest);

        $this->assertTrue($this->service()->restore((string) $user->id)->isRestored());

        $this->assertNotSoftDeleted($user);
        $this->assertDatabaseCount('account_deletions', 0);
    }

    public function test_an_anonymized_account_never_comes_back(): void
    {
        $user = $this->deactivated();
        $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);

        $this->assertNothingChanges($user, AccountRestorationOutcome::Anonymized);
        $this->assertSoftDeleted($user);
    }

    public function test_an_active_account_is_left_as_it_is(): void
    {
        $user = UserModel::factory()->create();

        $this->assertNothingChanges($user, AccountRestorationOutcome::AlreadyActive);
        $this->assertNotSoftDeleted($user);
    }

    public function test_an_account_that_is_not_there(): void
    {
        foreach ([(string) Str::uuid(), 'not-an-id'] as $userId) {
            $this->assertSame(AccountRestorationOutcome::UnknownAccount, $this->service()->obstacle($userId));
            $this->assertSame(AccountRestorationOutcome::UnknownAccount, $this->service()->restore($userId)->outcome);
        }
    }

    public function test_it_comes_back_without_the_roles_that_filled_up(): void
    {
        $user = $this->deactivatedWithAFullRole();

        $this->assertSame(['Tesorería'], $this->service()->restore((string) $user->id)->droppedRoles);

        $this->assertNotSoftDeleted($user);
        $this->assertSame([], $user->roles()->pluck('roles.name')->all());
    }

    public function test_a_failure_half_way_leaves_nothing_done(): void
    {
        $user = $this->deactivatedWithAFullRole();
        DeactivatedAccountModel::query()->create(['user_id' => (string) $user->id, 'kept_at' => now()]);
        $audit = Mockery::mock(RoleAuditLoggerInterface::class);
        $audit->allows('roleRemoved')->andThrow(new RuntimeException('The history could not be written.'));
        $this->app->instance(RoleAuditLoggerInterface::class, $audit);
        $this->app->forgetInstance(AuthorizationServiceInterface::class);
        Event::fake([UserRestored::class]);

        try {
            $this->service()->restore((string) $user->id);
            $this->fail('The role could not be taken away.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The history could not be written.', $exception->getMessage());
        }

        $this->assertSoftDeleted($user);
        $this->assertSame(['treasurer'], $user->roles()->pluck('roles.name')->all());
        $this->assertDatabaseCount('deactivated_accounts', 1);
        Event::assertNotDispatched(UserRestored::class);
    }

    private function assertNothingChanges(UserModel $user, AccountRestorationOutcome $why): void
    {
        Event::fake([UserRestored::class]);
        $before = UserModel::query()->withTrashed()->findOrFail($user->id)->getAttributes();

        $this->assertSame($why, $this->service()->obstacle((string) $user->id));
        $restoration = $this->service()->restore((string) $user->id);

        $this->assertSame([$why, []], [$restoration->outcome, $restoration->droppedRoles]);
        $this->assertSame($before, UserModel::query()->withTrashed()->findOrFail($user->id)->getAttributes());
        Event::assertNotDispatched(UserRestored::class);
    }

    private function deactivated(): UserModel
    {
        $user = UserModel::factory()->create();
        $user->delete();

        return $user;
    }

    /** The only place of a role was given to somebody else meanwhile */
    private function deactivatedWithAFullRole(): UserModel
    {
        $role = RoleModel::query()->create(['name' => 'treasurer', 'display_name' => 'Tesorería', 'max_holders' => 1]);
        $user = $this->deactivated();
        $user->roles()->attach($role);
        UserModel::factory()->create()->roles()->attach($role);

        return $user;
    }

    private function service(): AccountRestorationInterface
    {
        return $this->app->make(AccountRestorationInterface::class);
    }
}
