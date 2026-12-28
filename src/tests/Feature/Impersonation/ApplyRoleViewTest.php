<?php

declare(strict_types=1);

namespace Tests\Feature\Impersonation;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\DTOs\ViewedRoleDTO;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Impersonation\Services\ImpersonationRolesInterface;
use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationEndReason;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Authorization\Services\AuthorizationCacheVersion;
use App\Infrastructure\Impersonation\EloquentImpersonationRoles;
use App\Infrastructure\Impersonation\ImpersonatedName;
use App\Infrastructure\Impersonation\ImpersonationSessionState;
use App\Infrastructure\Impersonation\SafetyNet\ImpersonationSafetyNet;
use App\Infrastructure\Impersonation\SafetyNet\RolledBackTransaction;
use App\Infrastructure\Persistence\Eloquent\Models\ImpersonationLogEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * A role view runs every request as an account built for that request alone, inside the
 * transaction the safety net always rolls back: it holds the roles chosen and is gone once the
 * response is built.
 */
final class ApplyRoleViewTest extends TestCase
{
    use LazilyRefreshDatabase;

    private UserModel $admin;

    private int $submitted = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->get('/_test/impersonation/whoami', static function (
            ImpersonationContextInterface $context,
            AuthorizationServiceInterface $authorization,
            AssociationMembershipServiceInterface $membership,
            ImpersonationSafetyNet $safetyNet,
        ): array {
            $user = Auth::user();
            $roles = $user === null ? [] : $authorization->getRoles($user);
            sort($roles);

            return [
                'user' => Auth::id(),
                'active' => $context->isActive(),
                'roles' => $roles,
                'association' => $user !== null && $membership->isAssociationMember($user),
                'name' => ImpersonatedName::of($context->target()),
                'engaged' => $safetyNet->isEngaged(),
            ];
        });

        Route::middleware('web')->get('/_test/impersonation/throws', static function (): never {
            throw new RuntimeException('the page failed');
        });

        Route::middleware('web')->post('/_test/impersonation/submit', function (): array {
            $this->submitted++;

            return ['saved' => true];
        });

        $this->admin = UserModel::factory()->admin()->create();
    }

    public function test_a_request_runs_as_an_account_with_the_roles(): void
    {
        $this->startViewing([$this->roleId('socio')]);

        $response = $this->getJson('/_test/impersonation/whoami');

        $this->assertNotSame($this->admin->id, $response->json('user'));
        $response
            ->assertJsonPath('roles', ['member', 'socio'])
            ->assertJsonPath('association', true)
            ->assertJsonPath('active', true);
    }

    public function test_each_request_gets_its_own_account(): void
    {
        $this->startViewing([$this->roleId('socio')]);

        $first = $this->getJson('/_test/impersonation/whoami')->json('user');
        $second = $this->getJson('/_test/impersonation/whoami')->json('user');

        $this->assertIsString($first);
        $this->assertIsString($second);
        $this->assertNotSame($first, $second);
    }

    public function test_each_view_shows_its_own_roles_and_none_is_remembered(): void
    {
        $strict = RoleModel::query()->create(['name' => 'strict-viewers', 'display_name' => 'Strict viewers', 'requires_two_factor' => true]);
        $this->startViewing([(string) $strict->id]);
        $this->getJson('/_test/impersonation/whoami')->assertJsonPath('roles', ['member', 'strict-viewers']);
        $this->assertStringNotContainsString('strict-viewers', print_r(app(AuthorizationCacheVersion::class), true));

        $this->post(route('impersonation.stop'));
        $this->startViewing([$this->roleId('socio')]);

        $this->getJson('/_test/impersonation/whoami')->assertJsonPath('roles', ['member', 'socio']);
        // The administrator's own roles are still theirs
        $this->assertTrue(app(AuthorizationServiceInterface::class)->hasRole($this->admin, 'admin'));
    }

    public function test_nothing_is_left_after_the_request(): void
    {
        $this->startViewing([$this->roleId('socio')]);
        [$users, $assignments] = $this->counts();

        $response = $this->getJson('/_test/impersonation/whoami')->assertOk()->assertJsonPath('active', true);

        $this->assertNotSame($this->admin->id, $response->json('user'));
        $this->assertViewStillLive();
        $this->assertSame([$users, $assignments], $this->counts());
    }

    public function test_a_request_that_throws_leaves_no_account_behind(): void
    {
        $this->startViewing([$this->roleId('socio')]);
        [$users, $assignments] = $this->counts();

        $this->getJson('/_test/impersonation/throws')->assertServerError();

        $this->assertViewStillLive();
        $this->assertSame([$users, $assignments], $this->counts());
    }

    public function test_a_deleted_role_revokes_the_view(): void
    {
        $this->startViewing([$this->roleId('socio')]);
        RoleModel::query()->where('name', 'socio')->delete();

        $this->assertRevokedOnTheNextRequest();
    }

    public function test_a_failure_reading_the_roles_runs_as_the_administrator_outside_the_net(): void
    {
        $this->startViewing([$this->roleId('socio')]);
        $this->app->instance(ImpersonationRolesInterface::class, $this->rolesFailingAfterTheCheck());

        $this->assertRevokedOnTheNextRequest()->assertJsonPath('engaged', false);
    }

    public function test_a_failure_building_the_account_on_a_page_asks_again(): void
    {
        $this->startViewing([$this->roleId('socio')]);
        $this->failInsertingAccounts();
        [$users, $assignments] = $this->counts();

        // Closing the entry has to survive the rollback of the request's transaction
        // 303 so the browser asks with a GET: HandleInertiaRequests runs inside this middleware,
        // so Inertia's own 302 to 303 rewrite never sees this answer
        $this->get('/_test/impersonation/whoami?page=2')
            ->assertStatus(303)
            ->assertRedirect(url('/_test/impersonation/whoami?page=2'));

        $this->assertEntryRevoked();
        $this->assertSame([$users, $assignments], $this->counts());
    }

    public function test_a_failure_building_the_account_on_a_json_submission_is_a_conflict(): void
    {
        $this->startViewing([$this->roleId('socio')]);
        $this->failInsertingAccounts();

        $this->postJson('/_test/impersonation/submit')
            ->assertStatus(409)
            ->assertExactJson(['error' => 'impersonation_ended']);

        $this->assertSame(0, $this->submitted);
        $this->assertEntryRevoked();
    }

    public function test_a_failure_building_the_account_on_a_form_submission_goes_back(): void
    {
        $this->startViewing([$this->roleId('socio')]);
        $this->failInsertingAccounts();

        $this->from('/_test/impersonation/whoami')
            ->post('/_test/impersonation/submit')
            ->assertStatus(303)
            ->assertRedirect('/_test/impersonation/whoami');

        $this->assertSame(0, $this->submitted);
        $this->assertEntryRevoked();
    }

    public function test_a_failure_building_the_account_on_a_livewire_call_is_a_conflict(): void
    {
        $this->startViewing([$this->roleId('socio')]);
        $this->failInsertingAccounts();

        // A Livewire call would follow a redirect by XHR and swallow it
        $this->withHeaders(['X-Livewire' => 'true'])
            ->post('/_test/impersonation/submit')
            ->assertStatus(409)
            ->assertExactJson(['error' => 'impersonation_ended']);

        $this->assertSame(0, $this->submitted);
        $this->assertEntryRevoked();
    }

    public function test_stopping_runs_as_the_administrator_and_closes_the_entry(): void
    {
        $this->startViewing([$this->roleId('socio')]);
        [$users, $assignments] = $this->counts();

        $this->post(route('impersonation.stop'))->assertRedirect(route('home'));

        $entry = ImpersonationLogEntryModel::query()->sole();
        $this->assertNotNull($entry->ended_at);
        $this->assertSame(ImpersonationEndReason::Stopped, $entry->ended_reason);
        $this->assertFalse(app(Session::class)->has(ImpersonationSessionState::SESSION_KEY));
        $this->assertTrue(Auth::user()?->is($this->admin));
        $this->assertSame([$users, $assignments], $this->counts());
    }

    public function test_a_role_with_panel_access_opens_the_panel(): void
    {
        $role = RoleModel::query()->create(['name' => 'panel-viewers', 'display_name' => 'Panel viewers']);
        $panelAccess = PermissionModel::query()->firstOrCreate(
            ['key' => 'admin.access'],
            ['label' => 'admin.access', 'resource' => 'admin', 'action' => 'access'],
        );
        $role->permissions()->syncWithoutDetaching([$panelAccess->id]);

        $this->startViewing([(string) $role->id]);

        $this->get('/admin')->assertOk();

        // The administrator opens the panel too: only a live view proves it was the role
        $this->assertViewStillLive();
    }

    public function test_only_the_base_role_gets_no_panel(): void
    {
        $this->startViewing([]);

        // As an account without admin.access: back to the site, which has the band
        $this->get('/admin')->assertRedirect(route('home'));
    }

    public function test_read_only_still_refuses_site_writes(): void
    {
        $this->startViewing([$this->roleId('socio')], ImpersonationMode::ReadOnly);

        $this->postJson('/_test/impersonation/submit')
            ->assertForbidden()
            ->assertJsonPath('error', 'impersonation_read_only');
    }

    public function test_the_banner_name_is_the_roles(): void
    {
        $this->startViewing([$this->roleId('socio')]);

        $this->getJson('/_test/impersonation/whoami')->assertJsonPath('name', 'Member + Socio');
    }

    /**
     * @param  list<string>  $roleIds
     */
    private function startViewing(array $roleIds, ImpersonationMode $mode = ImpersonationMode::Simulate): void
    {
        $this->actingAs($this->admin);
        app(ImpersonationServiceInterface::class)->startWithRoles($this->admin, $roleIds, $mode);
    }

    private function roleId(string $name): string
    {
        return (string) RoleModel::query()->where('name', $name)->value('id');
    }

    /**
     * @return array{int, int}
     */
    private function counts(): array
    {
        return [UserModel::withTrashed()->count(), DB::table('user_role')->count()];
    }

    /**
     * The roles as usual for the continuation check (the first read of the request), failing
     * for the read that comes after it. It relies on the rule reading the roles once before the
     * middleware does.
     */
    private function rolesFailingAfterTheCheck(): ImpersonationRolesInterface
    {
        return new class(app(EloquentImpersonationRoles::class)) implements ImpersonationRolesInterface
        {
            private int $reads = 0;

            public function __construct(private readonly ImpersonationRolesInterface $real) {}

            /** @return list<ViewedRoleDTO> */
            public function find(array $ids): array
            {
                if (++$this->reads > 1) {
                    throw new RuntimeException('database down');
                }

                return $this->real->find($ids);
            }

            public function baseRoleId(): ?string
            {
                return $this->real->baseRoleId();
            }

            /** @return list<ViewedRoleDTO> */
            public function offered(): array
            {
                return $this->real->offered();
            }
        };
    }

    /**
     * Inserting an account fails inside the request's rolled back transaction, where the role
     * view builds its account.
     */
    private function failInsertingAccounts(): void
    {
        $transaction = app(RolledBackTransaction::class);

        DB::connection()->beforeExecuting(static function (string $query) use ($transaction): void {
            if ($transaction->isOpen() && str_starts_with($query, 'insert into "users"')) {
                throw new RuntimeException('database down');
            }
        });
    }

    private function assertViewStillLive(): void
    {
        $this->assertNull(ImpersonationLogEntryModel::query()->sole()->ended_at);
        $this->assertTrue(app(Session::class)->has(ImpersonationSessionState::SESSION_KEY));
    }

    private function assertEntryRevoked(): void
    {
        $entry = ImpersonationLogEntryModel::query()->sole();
        $this->assertNotNull($entry->ended_at);
        $this->assertSame(ImpersonationEndReason::Revoked, $entry->ended_reason);
        $this->assertFalse(app(Session::class)->has(ImpersonationSessionState::SESSION_KEY));
    }

    /**
     * @return TestResponse<Response>
     */
    private function assertRevokedOnTheNextRequest(): TestResponse
    {
        $response = $this->getJson('/_test/impersonation/whoami')
            ->assertJsonPath('user', $this->admin->id)
            ->assertJsonPath('active', false);

        $this->assertEntryRevoked();

        return $response;
    }
}
