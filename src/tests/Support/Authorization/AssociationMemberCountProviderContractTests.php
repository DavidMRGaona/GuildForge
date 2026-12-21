<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Services\AssociationMemberCountInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * What every association member count provider must do (core#1017). Extend
 * AssociationMemberCountProviderTestCase, which enables the module before each test, and say how
 * to build the provider and its members:
 *
 *     final class MemberCountProviderTest extends AssociationMemberCountProviderTestCase
 *     {
 *         protected ?string $moduleName = 'memberships';
 *
 *         protected function associationMemberCountProvider(): AssociationMemberCountProviderInterface
 *         {
 *             return $this->app->make(MembersRegisterCount::class);
 *         }
 *
 *         protected function createCurrentMember(bool $withAccount): void
 *         {
 *             $this->activeMember(withAccount: $withAccount);
 *         }
 *
 *         protected function createFormerMember(): void
 *         {
 *             $this->expiredMember();
 *         }
 *     }
 *
 * A test with another base class uses this trait directly, implements
 * associationMemberCountProviderOwner() and boots the module first. The test methods start with
 * `test_association_member_count_` so they never clash with the class's own.
 */
trait AssociationMemberCountProviderContractTests
{
    /** The provider under test, built from the container as the core builds it */
    abstract protected function associationMemberCountProvider(): AssociationMemberCountProviderInterface;

    /** The module that registers the provider */
    abstract protected function associationMemberCountProviderOwner(): string;

    /** Creates a member today, with an account on the site or without one, which the provider must count */
    abstract protected function createCurrentMember(bool $withAccount): void;

    /** Creates someone who is not a member today (left, expired, not yet a member), whom it must leave out */
    abstract protected function createFormerMember(): void;

    public function test_association_member_count_provider_is_the_one_registered_by_its_module(): void
    {
        $this->assertSame(
            [$this->associationMemberCountProviderOwner() => $this->associationMemberCountProvider()::class],
            $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(AssociationMemberCountProviderInterface::class),
        );
    }

    public function test_association_member_count_is_read_by_the_core_from_the_register(): void
    {
        $before = $this->associationMemberCountProvider()->currentCount();
        $this->createCurrentMember(withAccount: true);
        $this->createCurrentMember(withAccount: false);

        $result = $this->app->make(AssociationMemberCountInterface::class)->current();

        $this->assertTrue($result->isCounted());
        $this->assertSame(AssociationMemberCountSource::Register, $result->source);
        // Members without an account count too
        $this->assertSame($before + 2, $result->count);
    }

    public function test_association_member_count_leaves_out_former_members(): void
    {
        $this->createCurrentMember(withAccount: true);
        $members = $this->associationMemberCountProvider()->currentCount();

        $this->createFormerMember();

        $this->assertSame($members, $this->associationMemberCountProvider()->currentCount());
    }

    public function test_association_member_count_is_counted_in_one_query_at_most(): void
    {
        $this->createCurrentMember(withAccount: true);
        $this->createCurrentMember(withAccount: false);
        // Settings and other cached reads happen on the first call
        $provider = $this->associationMemberCountProvider();
        $provider->currentCount();
        /** @var list<string> $queries */
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $provider->currentCount();

        $this->assertLessThanOrEqual(1, count($queries), 'Count the members in one query, never by walking them in PHP.');

        foreach ($queries as $sql) {
            // Counted in SQL: a query that reads the members' rows and counts them in PHP has no count(
            $this->assertStringContainsString('count(', $sql, 'Count the members in SQL, never by reading their rows.');
        }
    }

    public function test_association_member_count_is_the_same_for_everybody(): void
    {
        $associationRole = RoleModel::query()->firstOrCreate(
            ['name' => $this->app->make(AssociationMembershipServiceInterface::class)->roleName() ?? 'socio'],
            ['display_name' => 'Socio'],
        );
        $associationMember = UserModel::factory()->create();
        $associationMember->roles()->syncWithoutDetaching([$associationRole->id]);

        $viewers = [
            'a signed-in account' => UserModel::factory()->create(),
            'an association member' => $associationMember,
            'an administrator' => UserModel::factory()->admin()->create(),
        ];

        $this->createCurrentMember(withAccount: true);
        $asGuest = $this->associationMemberCountProvider()->currentCount();

        foreach ($viewers as $who => $viewer) {
            $this->actingAs($viewer);

            $this->assertSame($asGuest, $this->associationMemberCountProvider()->currentCount(), "The count changes for {$who}.");
        }
    }
}
