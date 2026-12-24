<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Users;

use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\AccountDeletion\Services\DeactivatedAccountsInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Filament\Actions\KeepDeactivatedAccountAction;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountModel;
use App\Infrastructure\Persistence\Eloquent\Models\DeactivatedAccountNoticeModel;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Policies\UserPolicy;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/** Until when a deactivated account is kept, and «Conservar» (core#1265). The period: 2 years */
final class KeepDeactivatedAccountTest extends TestCase
{
    use LazilyRefreshDatabase;

    private UserModel $admin;

    private UserModel $deactivated;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        Filament::setCurrentPanel('admin');
        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        Carbon::setTestNow('2026-03-10 10:00:00');
        $this->admin = UserModel::factory()->admin()->create();
        $this->deactivated = UserModel::factory()->create(['name' => 'gone', 'display_name' => null]);
        $this->deactivated->delete();
        Carbon::setTestNow('2028-02-20 10:00:00');
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_list_and_the_page_say_until_when_and_keeping_it_moves_the_day(): void
    {
        $this->app->make(DeactivatedAccountsInterface::class)->sweep();
        $log = Log::spy();

        Livewire::test(ListUsers::class)
            ->filterTable('trashed', true)
            ->assertSee('Datos al menos hasta 21/03/2028')
            ->mountAction(TestAction::make(KeepDeactivatedAccountAction::NAME)->table($this->deactivated))
            ->assertMountedActionModalSee(['Conservar la cuenta de gone', 'no se borrarán antes del 20/02/2030'])
            ->callMountedAction()
            ->assertNotified('Cuenta conservada')
            ->assertSee('Datos al menos hasta 20/02/2030')
            ->assertDontSee('21/03/2028');

        $this->assertSoftDeleted($this->deactivated);
        $row = DeactivatedAccountModel::query()->sole();
        $this->assertSame('2028-02-20', $row->kept_at?->format('Y-m-d'));
        $this->assertNull($row->notice_id);
        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === 'Deactivated account kept from the panel'
            && $context === ['actor_id' => (string) $this->admin->id, 'user_id' => (string) $this->deactivated->id])->once();

        Livewire::test(EditUser::class, ['record' => $this->deactivated->getRouteKey()])
            ->assertSee('sus datos se conservan al menos hasta el 20/02/2030');
    }

    public function test_it_is_kept_from_its_page_too(): void
    {
        Livewire::test(EditUser::class, ['record' => $this->deactivated->getRouteKey()])
            ->assertSee('al menos hasta el 21/03/2028')
            ->callAction(KeepDeactivatedAccountAction::NAME)
            ->assertNotified('Cuenta conservada')
            ->assertSee('al menos hasta el 20/02/2030');

        $this->assertDatabaseCount('deactivated_accounts', 1);
    }

    public function test_the_day_is_in_the_details_of_a_row(): void
    {
        $list = Livewire::test(ListUsers::class)->filterTable('trashed', true);

        $list->mountAction(TestAction::make(RowDetailsAction::NAME)->table($this->deactivated))->assertMountedActionModalSee('Datos al menos hasta 21/03/2028');
    }

    public function test_the_notice_leads_to_the_accounts_about_to_go_and_to_no_other(): void
    {
        $this->app->make(DeactivatedAccountsInterface::class)->sweep();
        $recent = UserModel::factory()->create();
        $recent->delete();
        parse_str((string) parse_url(UserResource::aboutToBeAnonymizedUrl(), PHP_URL_QUERY), $query);

        Livewire::withQueryParams($query)->test(ListUsers::class)
            ->assertCanSeeTableRecords([$this->deactivated])
            ->assertCanNotSeeTableRecords([$recent, $this->admin])
            ->assertCountTableRecords(1);

        $this->get(UserResource::aboutToBeAnonymizedUrl())->assertOk()->assertSee('Datos al menos hasta 21/03/2028');
    }

    public function test_a_notice_that_bounced_leaves_its_accounts_out_of_the_filter(): void
    {
        $this->app->make(DeactivatedAccountsInterface::class)->sweep();
        $list = static fn () => Livewire::test(ListUsers::class)->filterTable('trashed', true)->filterTable(UserResource::ABOUT_TO_BE_ANONYMIZED);
        $list()->assertCountTableRecords(1);

        DeactivatedAccountNoticeModel::query()->sole()->update(['undelivered_at' => now()]);

        $list()->assertCountTableRecords(0);
    }

    public function test_only_an_account_with_a_day_can_be_kept(): void
    {
        $leaving = UserModel::factory()->create();
        $this->app->make(AccountDeletionInterface::class)->request((string) $leaving->id, AccountDeletionReason::OwnRequest);
        $anonymized = UserModel::factory()->create(['anonymized_at' => now()]);
        $anonymized->delete();
        $active = UserModel::factory()->create();

        foreach ([$leaving, $anonymized, $active] as $user) {
            $this->assertKeepIsHidden($user);
        }
    }

    public function test_with_the_period_off_or_unreadable_there_is_no_day_and_nothing_to_keep(): void
    {
        foreach ([FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountInactivity), FakeRetentionPolicy::failing()] as $policy) {
            $this->app->instance(RetentionPolicyInterface::class, $policy);

            $this->assertKeepIsHidden($this->deactivated);
            Livewire::test(ListUsers::class)->filterTable('trashed', true)->assertDontSee('Datos al menos');
            Livewire::test(EditUser::class, ['record' => $this->admin->getRouteKey()])->assertOk();
        }
    }

    public function test_it_is_refused_while_impersonating(): void
    {
        $context = Mockery::mock(ImpersonationContextInterface::class)->shouldIgnoreMissing();
        $context->allows('isActive')->andReturnTrue();
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $this->assertKeepIsHidden($this->deactivated);
        $this->assertFalse($this->app->make(DeactivatedAccountsInterface::class)->keep((string) $this->deactivated->id));
        $this->assertDatabaseCount('deactivated_accounts', 0);
    }

    public function test_only_whoever_could_restore_the_account_may_keep_it(): void
    {
        $policy = $this->app->make(UserPolicy::class);
        $holder = $this->holderOf('users.view_any', 'users.update', 'users.delete');
        $this->assertTrue($policy->keepDeactivated($holder, $this->deactivated));
        $this->assertTrue($policy->keepDeactivated($this->admin, $this->deactivated));
        $this->assertFalse($policy->keepDeactivated($this->holderOf('users.view_any', 'users.update'), $this->deactivated));

        // The account of somebody holding more than they do
        $superior = UserModel::factory()->admin()->create();
        $superior->delete();
        $this->assertFalse($policy->keepDeactivated($holder, $superior));
        $this->assertTrue($policy->keepDeactivated($this->admin, $superior));
        $this->assertFalse($policy->keepDeactivated($this->admin, UserModel::factory()->create()));
    }

    public function test_whoever_deactivates_an_account_is_told_what_comes_after(): void
    {
        $user = UserModel::factory()->create();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->mountAction('deactivate')
            ->assertMountedActionModalSee(['No podrá iniciar sesión', 'Sus datos se borrarán a partir del 20/02/2030']);

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountInactivity));
        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->mountAction('deactivate')
            ->assertMountedActionModalSee('No podrá iniciar sesión')
            ->assertMountedActionModalDontSee('Sus datos se borrarán');
    }

    private function assertKeepIsHidden(UserModel $user): void
    {
        $list = Livewire::test(ListUsers::class)->filterTable('trashed', true)->instance();
        $this->assertInstanceOf(ListUsers::class, $list);
        $this->assertTrue($list->getTable()->getAction(KeepDeactivatedAccountAction::NAME)?->record($user)->isHidden());
        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->assertActionHidden(KeepDeactivatedAccountAction::NAME);
    }

    private function holderOf(string ...$permissions): UserModel
    {
        $name = 'role-'.count($permissions);
        $role = RoleModel::query()->firstOrCreate(['name' => $name], ['display_name' => $name]);
        foreach ($permissions as $key) {
            $role->permissions()->syncWithoutDetaching([PermissionModel::query()->firstOrCreate(['key' => $key], ['label' => $key, 'resource' => 'users', 'action' => explode('.', $key)[1]])->id]);
        }
        $user = UserModel::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }
}
