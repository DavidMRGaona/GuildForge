<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Services\AssociationMemberCountInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Exceptions\AssociationMemberCountUnavailableException;
use App\Infrastructure\Authorization\Services\AssociationMemberCount;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Tests\Support\Authorization\FakeAssociationMemberCountProvider;
use Tests\Support\Authorization\FakesAssociationMemberCountProvider;
use Tests\Support\Authorization\SecondFakeAssociationMemberCountProvider;
use Tests\TestCase;

/**
 * How many association members there are now (core#1017): the members register's figure when a
 * module provides it, the holders of the association member role otherwise; never a 0 for what
 * could not be read.
 */
final class AssociationMemberCountTest extends TestCase
{
    use FakesAssociationMemberCountProvider;
    use LazilyRefreshDatabase;

    private SingleProviderRegistryInterface $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = $this->app->make(SingleProviderRegistryInterface::class);
        $this->registry->forget(AssociationMemberCountProviderInterface::class);
    }

    public function test_the_count_is_bound_once_per_request_or_job(): void
    {
        $count = $this->app->make(AssociationMemberCountInterface::class);

        $this->assertSame($count, $this->app->make(AssociationMemberCountInterface::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($count, $this->app->make(AssociationMemberCountInterface::class));
    }

    public function test_the_bound_count_asks_the_provider_a_module_registered(): void
    {
        $this->holders(2);
        $provider = $this->fakeAssociationMemberCountProvider(9);

        $result = $this->app->make(AssociationMemberCountInterface::class)->current();

        $this->assertSame(9, $result->count);
        $this->assertSame(AssociationMemberCountSource::Register, $result->source);
        $this->assertSame(1, $provider->calls);

        $this->withoutAssociationMemberCountProvider();
        $this->app->forgetScopedInstances();

        $this->assertSame(2, $this->app->make(AssociationMemberCountInterface::class)->current()->count);
    }

    public function test_without_a_provider_it_counts_the_active_accounts_holding_the_association_role(): void
    {
        $this->holders(3);
        $this->holders(1, static fn (UserModel $user) => $user->delete());
        $this->holders(1, static fn (UserModel $user) => $user->forceFill(['anonymized_at' => now()])->saveQuietly());
        $this->holders(1, static fn (UserModel $user) => $user->forceFill(['bot_key' => 'forum.publisher'])->saveQuietly());
        $this->grant(UserModel::factory()->create(), 'jugador');
        UserModel::factory()->create();

        $result = $this->memberCount()->current();

        $this->assertTrue($result->isCounted());
        $this->assertSame(3, $result->count);
        $this->assertSame(AssociationMemberCountSource::Role, $result->source);
    }

    public function test_it_counts_the_configured_role(): void
    {
        $this->configure('junta');
        $this->holders(2, roleName: 'junta');
        $this->holders(4);

        $this->assertSame(2, $this->memberCount()->current()->count);
    }

    public function test_a_role_without_holders_is_counted_as_zero(): void
    {
        $this->grant(UserModel::factory()->create(), 'jugador');

        $result = $this->memberCount()->current();

        $this->assertTrue($result->isCounted());
        $this->assertSame(0, $result->count);
    }

    public function test_among_active_accounts_it_counts_who_the_membership_service_takes_for_a_member(): void
    {
        $members = $this->holders(2);
        // A role of the association that requires membership: written by hand on the association role, it changes nothing
        RoleModel::query()->where('name', 'socio')->update(['requires_association_member' => true]);
        $outsider = UserModel::factory()->create();

        $membership = app(AssociationMembershipServiceInterface::class);
        $taken = array_filter(
            [...$members, $outsider],
            $membership->isAssociationMember(...),
        );

        $this->assertCount(2, $taken);
        $this->assertSame(2, $this->memberCount()->current()->count);
    }

    public function test_it_is_not_configured_when_the_setting_holds_a_forbidden_role(): void
    {
        Log::spy();
        $this->configure('member');
        $this->holders(2, roleName: 'member');

        $result = $this->memberCount()->current();

        $this->assertFalse($result->isCounted());
        $this->assertNull($result->count);
        $this->assertNull($result->source);
    }

    public function test_it_is_not_configured_when_the_configured_role_does_not_exist(): void
    {
        $this->configure('inexistente');
        $this->holders(2);

        $this->assertFalse($this->memberCount()->current()->isCounted());
    }

    public function test_an_association_role_that_requires_two_factor_fails_closed(): void
    {
        $this->holders(2);
        // Refused by the role editor (RoleRestrictionRule::canRequireTwoFactor()), so only by hand
        RoleModel::query()->where('name', 'socio')->update(['requires_two_factor' => true]);
        $log = Log::spy();

        $this->assertUnavailable($this->memberCount());
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'role_requires_two_factor',
        );
    }

    public function test_roles_that_cannot_be_read_fail_closed_without_the_message(): void
    {
        $this->holders(1);
        UserModel::addGlobalScope('unreadable', static fn ($query) => $query->whereRaw('no_such_column = 1'));
        $log = Log::spy();

        try {
            $exception = $this->assertUnavailable($this->memberCount());
        } finally {
            UserModel::clearBootedModels();
        }

        $this->assertStringNotContainsString('no_such_column', $exception->getMessage());
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'members_unreadable'
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'no_such_column'),
        );
    }

    public function test_an_unreadable_setting_fails_closed(): void
    {
        $this->app->instance(AssociationMembershipServiceInterface::class, new class implements AssociationMembershipServiceInterface
        {
            public function roleName(): ?string
            {
                throw new RuntimeException('settings down');
            }

            public function isAssociationMember(object $user): bool
            {
                return false;
            }
        });
        Log::spy();

        $this->assertUnavailable($this->memberCount());
    }

    public function test_without_a_provider_it_reads_the_holders_with_one_query(): void
    {
        $this->holders(3);
        $count = $this->memberCount();
        // The setting is cached by SettingsService: read it once before counting
        app(AssociationMembershipServiceInterface::class)->roleName();
        /** @var list<string> $queries */
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->assertSame(3, $count->current()->count);

        $this->assertCount(1, $queries);
        // Counted in SQL, and the one row read is the role's: never the holders' rows
        $this->assertStringContainsString('count(', $queries[0]);
        $this->assertMatchesRegularExpression('/\) as ["`]?holders_count["`]? from ["`]?roles["`]? where .+ limit 1$/', $queries[0]);
    }

    public function test_with_a_provider_it_answers_the_register_figure(): void
    {
        $this->holders(2);
        $provider = new FakeAssociationMemberCountProvider(7);
        $this->provide($provider);

        $result = $this->memberCount()->current();

        $this->assertSame(7, $result->count);
        $this->assertSame(AssociationMemberCountSource::Register, $result->source);
        $this->assertSame(1, $provider->calls);
    }

    public function test_with_a_provider_the_role_setting_does_not_matter(): void
    {
        $this->configure('inexistente');
        $this->provide(new FakeAssociationMemberCountProvider(0));

        $result = $this->memberCount()->current();

        $this->assertTrue($result->isCounted());
        $this->assertSame(0, $result->count);
        $this->assertSame(AssociationMemberCountSource::Register, $result->source);
    }

    public function test_a_provider_that_throws_fails_closed_instead_of_falling_back_to_the_role(): void
    {
        $this->holders(2);
        $this->provide(new FakeAssociationMemberCountProvider(failure: new RuntimeException('secret@example.test')));
        $log = Log::spy();

        $this->assertUnavailable($this->memberCount());

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'threw'
                && $context['provider'] === FakeAssociationMemberCountProvider::class
                && $context['module'] === 'memberships'
                && $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.test'),
        );
    }

    public function test_a_provider_answering_a_negative_figure_fails_closed(): void
    {
        $this->provide(new FakeAssociationMemberCountProvider(-1));
        $log = Log::spy();

        $this->assertUnavailable($this->memberCount());
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'broke_contract',
        );
    }

    public function test_a_provider_that_cannot_be_built_fails_closed(): void
    {
        $this->registry->register(AssociationMemberCountProviderInterface::class, 'App\\No\\Such\\Provider', 'memberships');
        $log = Log::spy();

        $this->assertUnavailable($this->memberCount());
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'unbuildable',
        );
    }

    public function test_a_registered_class_that_is_not_a_provider_fails_closed(): void
    {
        $this->registry->register(AssociationMemberCountProviderInterface::class, stdClass::class, 'memberships');
        $log = Log::spy();

        $this->assertUnavailable($this->memberCount());
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'not_a_provider',
        );
    }

    public function test_two_providers_fail_closed(): void
    {
        $first = new FakeAssociationMemberCountProvider(5);
        $this->provide($first);
        $this->registry->register(AssociationMemberCountProviderInterface::class, SecondFakeAssociationMemberCountProvider::class, 'another-module');
        $log = Log::spy();

        $exception = $this->assertUnavailable($this->memberCount());
        $this->assertSame(AssociationMemberCountUnavailableException::providerUnusable()->getMessage(), $exception->getMessage());
        $this->assertSame(0, $first->calls);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'several_providers',
        );
    }

    public function test_a_failure_is_warned_once_a_day_across_requests(): void
    {
        $this->fakeAssociationMemberCountProvider(failure: new RuntimeException('down'));
        $log = Log::spy();

        // Two requests: each builds its own reader, and the cache remembers the warning
        foreach ([1, 2] as $request) {
            $this->app->forgetScopedInstances();

            try {
                $this->app->make(AssociationMemberCountInterface::class)->current();
                $this->fail("The count should have been unavailable in request {$request}.");
            } catch (AssociationMemberCountUnavailableException) {
                // Expected
            }
        }

        $log->shouldHaveReceived('warning')->once();
    }

    public function test_a_failure_is_warned_once_within_a_request(): void
    {
        $this->provide(new FakeAssociationMemberCountProvider(failure: new RuntimeException('down')));
        $log = Log::spy();
        $count = $this->memberCount();

        $this->assertUnavailable($count);
        $this->assertUnavailable($count);

        $log->shouldHaveReceived('warning')->once();
    }

    private function memberCount(): AssociationMemberCount
    {
        $warnings = new DailyWarnings(AssociationMemberCount::WARNING_PREFIX, static fn (): Repository => new Repository(new ArrayStore));

        return new AssociationMemberCount(
            app(AssociationMembershipServiceInterface::class),
            new SingleProvider(AssociationMemberCountProviderInterface::class, $this->registry, $this->app, $warnings, AssociationMemberCount::WARNING_MESSAGE),
            $warnings,
        );
    }

    private function provide(AssociationMemberCountProviderInterface $provider): void
    {
        $this->app->instance($provider::class, $provider);
        $this->registry->register(AssociationMemberCountProviderInterface::class, $provider::class, 'memberships');
    }

    private function assertUnavailable(AssociationMemberCount $count): AssociationMemberCountUnavailableException
    {
        try {
            $count->current();
        } catch (AssociationMemberCountUnavailableException $exception) {
            // Never the cause: its message may carry what a person entered
            $this->assertNull($exception->getPrevious());

            return $exception;
        }

        $this->fail('The count should have been unavailable.');
    }

    /**
     * @param  (Closure(UserModel): mixed)|null  $then
     * @return list<UserModel>
     */
    private function holders(int $count, ?Closure $then = null, string $roleName = 'socio'): array
    {
        $users = [];

        for ($i = 0; $i < $count; $i++) {
            $user = UserModel::factory()->create();
            $this->grant($user, 'member');
            $this->grant($user, $roleName);

            if ($then instanceof Closure) {
                $then($user);
            }

            $users[] = $user;
        }

        return $users;
    }

    private function configure(string $value): void
    {
        app(SettingsServiceInterface::class)->set(AssociationMembershipServiceInterface::SETTING_KEY, $value);
    }

    private function grant(UserModel $user, string $roleName): void
    {
        $role = RoleModel::query()->firstOrCreate(['name' => $roleName], ['display_name' => ucfirst($roleName)]);
        $user->roles()->syncWithoutDetaching([$role->id]);
    }
}
