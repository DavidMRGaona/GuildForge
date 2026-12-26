<?php

declare(strict_types=1);

namespace Tests\Support\Association\Grants;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use App\Application\Association\Grants\Services\ReceivedGrantsInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * What every provider of received grants must do (core#1026). Extend ReceivedGrantsProviderTestCase,
 * which enables the module before each test, and say how to build the provider and its grants:
 *
 *     final class ReceivedGrantsProviderTest extends ReceivedGrantsProviderTestCase
 *     {
 *         protected ?string $moduleName = 'treasury';
 *
 *         protected function receivedGrantsProvider(): ReceivedGrantsProviderInterface
 *         {
 *             return $this->app->make(TreasuryReceivedGrantsProvider::class);
 *         }
 *
 *         protected function createAwardedGrants(): array
 *         {
 *             return [
 *                 $this->grantIn(GrantStatus::Granted)->id,
 *                 $this->grantIn(GrantStatus::Justified)->id,
 *                 $this->grantIn(GrantStatus::Closed)->id,
 *             ];
 *         }
 *
 *         protected function createGrantsNotAwarded(): void
 *         {
 *             $this->grantIn(GrantStatus::Requested);
 *             $this->grantIn(GrantStatus::Rejected);
 *         }
 *     }
 *
 * A test with another base class uses this trait directly, implements receivedGrantsProviderOwner()
 * and boots the module first. The test methods start with `test_received_grants_` so they never
 * clash with the class's own. They cannot check the figures: test those yourself.
 */
trait ReceivedGrantsProviderContractTests
{
    /** The provider under test, built from the container as the core builds it */
    abstract protected function receivedGrantsProvider(): ReceivedGrantsProviderInterface;

    /** The module that registers the provider */
    abstract protected function receivedGrantsProviderOwner(): string;

    /**
     * Creates one grant in every state it goes through once awarded (in force, justified, closed),
     * all of which the provider must offer: one it stopped offering would read as withdrawn.
     *
     * @return non-empty-list<string> their ids
     */
    abstract protected function createAwardedGrants(): array;

    /** Creates one grant of each kind the provider must leave out: still asked for, rejected */
    abstract protected function createGrantsNotAwarded(): void;

    public function test_received_grants_provider_is_the_one_registered_by_its_module(): void
    {
        $this->assertSame(
            [$this->receivedGrantsProviderOwner() => $this->receivedGrantsProvider()::class],
            $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(ReceivedGrantsProviderInterface::class),
        );
    }

    public function test_received_grants_are_read_by_the_core(): void
    {
        $ids = $this->createAwardedGrants();

        $result = $this->app->make(ReceivedGrantsInterface::class)->current();

        $this->assertTrue($result->isRead(), 'The core could not read the grants: see the warning in the log.');
        $this->assertSame($this->receivedGrantsProviderOwner(), $result->module);
        $this->assertEqualsCanonicalizing($ids, $this->receivedGrantIds(), 'Every grant awarded must be offered, also once justified or closed.');
        $this->assertEquals($this->receivedGrantsProvider()->receivedGrants(), $result->grants);
    }

    public function test_received_grants_without_any_are_read_as_none(): void
    {
        $this->assertSame([], $this->receivedGrantsProvider()->receivedGrants());

        $result = $this->app->make(ReceivedGrantsInterface::class)->current();

        $this->assertTrue($result->isRead(), 'No grants must be an empty list, never a failure: see the warning in the log.');
        $this->assertSame([], $result->grants);
    }

    public function test_received_grants_leave_out_what_nobody_awarded(): void
    {
        $ids = $this->createAwardedGrants();
        $this->createGrantsNotAwarded();

        $this->assertEqualsCanonicalizing($ids, $this->receivedGrantIds());
    }

    public function test_received_grants_are_the_same_for_everybody(): void
    {
        $this->createAwardedGrants();
        $asGuest = $this->receivedGrantsProvider()->receivedGrants();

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

        foreach ($viewers as $who => $viewer) {
            $this->actingAs($viewer);

            $this->assertEquals($asGuest, $this->receivedGrantsProvider()->receivedGrants(), "The grants change for {$who}.");
        }
    }

    /**
     * @return list<string>
     */
    private function receivedGrantIds(): array
    {
        return array_map(static fn (ReceivedGrantDTO $grant): string => $grant->id, $this->receivedGrantsProvider()->receivedGrants());
    }
}
