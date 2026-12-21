<?php

declare(strict_types=1);

namespace Tests\Support\Association\Fees;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Fees\Services\FeeScheduleInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * What every fee schedule provider must do (core#1018). Extend FeeScheduleProviderTestCase, which
 * enables the module before each test, and say how to build the provider and its fees:
 *
 *     final class FeeScheduleProviderTest extends FeeScheduleProviderTestCase
 *     {
 *         protected ?string $moduleName = 'memberships';
 *
 *         protected function feeScheduleProvider(): FeeScheduleProviderInterface
 *         {
 *             return $this->app->make(MembershipFeeScheduleProvider::class);
 *         }
 *
 *         protected function createCurrentFee(): void
 *         {
 *             $this->activeFeeStructure();
 *         }
 *
 *         protected function createFeeNotInForce(): void
 *         {
 *             $this->expiredFeeStructure();
 *         }
 *     }
 *
 * A test with another base class uses this trait directly, implements feeScheduleProviderOwner()
 * and boots the module first. The test methods start with `test_fee_schedule_` so they never
 * clash with the class's own.
 */
trait FeeScheduleProviderContractTests
{
    /** The provider under test, built from the container as the core builds it */
    abstract protected function feeScheduleProvider(): FeeScheduleProviderInterface;

    /** The module that registers the provider */
    abstract protected function feeScheduleProviderOwner(): string;

    /** Creates a fee in force now, which the provider must list */
    abstract protected function createCurrentFee(): void;

    /** Creates a fee that is not in force now (expired, not yet valid, withdrawn), which it must leave out */
    abstract protected function createFeeNotInForce(): void;

    public function test_fee_schedule_provider_is_the_one_registered_by_its_module(): void
    {
        $this->assertSame(
            [$this->feeScheduleProviderOwner() => $this->feeScheduleProvider()::class],
            $this->app->make(SingleProviderRegistryInterface::class)->registrationsOf(FeeScheduleProviderInterface::class),
        );
    }

    public function test_fee_schedule_is_read_by_the_core(): void
    {
        $this->createCurrentFee();

        $result = $this->app->make(FeeScheduleInterface::class)->currentFees();

        // Read only when the provider answered a list of CurrentFeeDTO, keyed by position
        $this->assertTrue($result->isRead(), 'The core could not read the fee schedule: see the warning in the log.');
        $this->assertNotSame([], $result->fees);
        $this->assertEquals($this->feeScheduleProvider()->currentFees(), $result->fees);
    }

    public function test_fee_schedule_without_fees_is_read_as_no_fees(): void
    {
        $this->assertSame([], $this->feeScheduleProvider()->currentFees());

        $result = $this->app->make(FeeScheduleInterface::class)->currentFees();

        $this->assertTrue($result->isRead(), 'No fees must be an empty list, never a failure: see the warning in the log.');
        $this->assertSame([], $result->fees);
    }

    public function test_fee_schedule_leaves_out_fees_not_in_force(): void
    {
        $this->createCurrentFee();
        $inForce = $this->feeScheduleProvider()->currentFees();

        $this->createFeeNotInForce();

        $this->assertEquals($inForce, $this->feeScheduleProvider()->currentFees());
    }

    public function test_fee_schedule_is_the_same_for_everybody(): void
    {
        $this->createCurrentFee();
        $asGuest = $this->feeScheduleProvider()->currentFees();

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

            $this->assertEquals($asGuest, $this->feeScheduleProvider()->currentFees(), "The fees change for {$who}.");
        }
    }
}
