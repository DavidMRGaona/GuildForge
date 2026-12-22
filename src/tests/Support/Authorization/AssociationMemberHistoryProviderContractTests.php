<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberCountProviderInterface;
use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\DTOs\MembersByAgeDTO;
use App\Application\Authorization\Services\AssociationMemberCountInterface;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;

/**
 * What every association member history provider must do (core#1022). Extend
 * AssociationMemberHistoryProviderTestCase, which enables the module before each test, and say how to
 * build the provider and its members:
 *
 *     final class MemberHistoryProviderTest extends AssociationMemberHistoryProviderTestCase
 *     {
 *         protected ?string $moduleName = 'memberships';
 *
 *         protected function associationMemberHistoryProvider(): AssociationMemberHistoryProviderInterface
 *         {
 *             return $this->app->make(MembersRegisterHistory::class);
 *         }
 *
 *         protected function createRegisterMember(MembershipDay $firstDay, ?MembershipDay $lastDay, bool $withAccount, ?MembershipDay $bornOn): ?string
 *         {
 *             …
 *         }
 *     }
 *
 * The tests run on 22 December 2026, at noon. A test with another base class uses this trait directly,
 * implements associationMemberHistoryProviderOwner() and boots the module first. The test methods start
 * with `test_association_member_history_` so they never clash with the class's own.
 */
trait AssociationMemberHistoryProviderContractTests
{
    /** The provider under test, built from the container as the core builds it */
    abstract protected function associationMemberHistoryProvider(): AssociationMemberHistoryProviderInterface;

    /** The module that registers the provider */
    abstract protected function associationMemberHistoryProviderOwner(): string;

    /**
     * Creates somebody who was a member from one day to another, both included, or still is when
     * there is no last day. Whoever left must be stored as the module leaves former members (inactive,
     * blocked, deleted): they count on the days they were members all the same.
     *
     * @return string|null the id of their account, null without one
     */
    abstract protected function createRegisterMember(MembershipDay $firstDay, ?MembershipDay $lastDay, bool $withAccount, ?MembershipDay $bornOn): ?string;

    /**
     * Whether the module keeps enough to tell every past day exactly. False unless overridden: then
     * whatever it says of a past day must be marked as approximate.
     */
    protected function associationMemberHistoryIsExact(): bool
    {
        return false;
    }

    public function test_association_member_history_provider_is_the_one_registered_by_its_module_with_the_count(): void
    {
        $registry = $this->app->make(SingleProviderRegistryInterface::class);

        $this->assertSame(
            [$this->associationMemberHistoryProviderOwner() => $this->associationMemberHistoryProvider()::class],
            $registry->registrationsOf(AssociationMemberHistoryProviderInterface::class),
        );
        // Without the count, today's figure would come from the role and the history from the register
        $this->assertSame(
            [$this->associationMemberHistoryProviderOwner()],
            array_keys($registry->registrationsOf(AssociationMemberCountProviderInterface::class)),
        );
    }

    public function test_association_member_history_tells_the_accounts_that_were_members_each_day(): void
    {
        $this->travelToHistoryDay();
        $former = $this->registerMember('2025-02-01', '2026-03-31');
        $current = $this->registerMember('2026-04-01');
        $stranger = UserModel::factory()->create()->id;

        $expected = [
            '2025-01-31' => [false, false],
            '2025-02-01' => [true, false],
            '2026-03-31' => [true, false],
            '2026-04-01' => [false, true],
            '2026-12-22' => [false, true],
        ];

        foreach ($expected as $day => [$formerIs, $currentIs]) {
            $answer = $this->memberHistory()->membersOn(MembershipDay::fromString($day), [$former, $current, $stranger]);

            $this->assertSame(AssociationMemberCountSource::Register, $answer->source);
            $this->assertSame($this->membershipStatus($formerIs), $answer->statusOf($former), "The former member on {$day}.");
            $this->assertSame($this->membershipStatus($currentIs), $answer->statusOf($current), "The current member on {$day}.");
            $this->assertSame(AssociationMembershipStatus::NotMember, $answer->statusOf($stranger), "Who was never a member, on {$day}.");
        }
    }

    public function test_association_member_history_counts_the_movement_with_and_without_an_account(): void
    {
        $this->travelToHistoryDay();
        $before = $this->movementOf2026();

        foreach ([true, false] as $withAccount) {
            // There all along, left during it, joined, came and went, and long gone
            $this->registerMember('2024-01-01', withAccount: $withAccount);
            $this->registerMember('2024-01-01', '2026-03-31', $withAccount);
            $this->registerMember('2026-04-01', withAccount: $withAccount);
            $this->registerMember('2026-04-01', '2026-05-31', $withAccount);
            $this->registerMember('2023-01-01', '2025-12-30', $withAccount);
        }

        $after = $this->movementOf2026();

        $this->assertTrue($after->isMovementKnown());
        $this->assertSame([4, 4, 4, 4], [
            $after->opening - (int) $before->opening,
            $after->joined - (int) $before->joined,
            $after->left - (int) $before->left,
            $after->closing - (int) $before->closing,
        ]);
    }

    public function test_association_member_history_starts_with_the_members_of_the_day_before(): void
    {
        $this->travelToHistoryDay();
        $this->registerMember('2024-01-01', '2025-12-31');
        $this->registerMember('2026-01-01');

        $previous = $this->memberHistory()->movement($this->membershipPeriod('2025-01-01', '2025-12-31'));
        $next = $this->movementOf2026();

        $this->assertTrue($previous->isClosingKnown());
        $this->assertSame($previous->closing, $next->opening);
    }

    public function test_association_member_history_closes_today_with_the_count_of_today(): void
    {
        $this->travelToHistoryDay();
        $this->registerMember('2024-01-01');
        $this->registerMember('2026-12-22', withAccount: false);
        $this->registerMember('2024-01-01', '2026-12-21');

        $this->assertSame(
            $this->app->make(AssociationMemberCountInterface::class)->current()->count,
            $this->memberHistory()->movement($this->membershipPeriod('2026-01-01', '2026-12-22'))->closing,
        );
    }

    public function test_association_member_history_splits_the_close_by_age_that_day(): void
    {
        $this->travelToHistoryDay();
        $bands = AgeBands::startingAt(0, 14, 31);
        $before = $this->movementOf2026($bands)->closingByAge;
        $this->assertInstanceOf(MembersByAgeDTO::class, $before);

        // 13 at the close, 14 that very day, 40, unknown, and one who had already left
        $this->registerMember('2024-01-01', bornOn: '2012-12-01');
        $this->registerMember('2024-01-01', bornOn: '2012-11-30', withAccount: false);
        $this->registerMember('2024-01-01', bornOn: '1986-01-01');
        $this->registerMember('2024-01-01');
        $this->registerMember('2024-01-01', '2026-03-31', bornOn: '1986-01-01');

        $after = $this->movementOf2026($bands)->closingByAge;
        $this->assertInstanceOf(MembersByAgeDTO::class, $after);

        $this->assertSame([1, 1, 1], array_map(
            static fn (int $now, int $then): int => $now - $then,
            $after->counts,
            $before->counts,
        ));
        $this->assertSame(1, $after->withoutBirthDate - $before->withoutBirthDate);
    }

    public function test_association_member_history_takes_as_many_queries_for_one_member_as_for_many(): void
    {
        $this->travelToHistoryDay();
        $accounts = [$this->registerMember('2024-01-01', bornOn: '1986-01-01')];
        // Settings and other cached reads happen on the first call
        $this->historyQueries($accounts);
        $forOne = $this->historyQueries($accounts);

        for ($i = 0; $i < 4; $i++) {
            $accounts[] = $this->registerMember('2024-01-01', $i % 2 === 0 ? null : '2026-03-31', bornOn: '1986-01-01');
        }

        $this->assertSame($forOne, $this->historyQueries($accounts), 'Never ask the database once per member or account.');
    }

    public function test_association_member_history_says_when_the_past_is_approximate(): void
    {
        $this->travelToHistoryDay();
        $account = $this->registerMember('2024-01-01', '2026-03-31');
        $approximate = ! $this->associationMemberHistoryIsExact();

        $this->assertSame($approximate, $this->memberHistory()->membersOn(MembershipDay::fromString('2026-03-01'), [$account])->approximate);
        $this->assertSame($approximate, $this->movementOf2026()->approximate);
    }

    public function test_association_member_history_is_the_same_for_everybody(): void
    {
        $this->travelToHistoryDay();
        $account = $this->registerMember('2024-01-01', '2026-03-31');
        $day = MembershipDay::fromString('2026-03-01');
        $membersAsGuest = $this->memberHistory()->membersOn($day, [$account]);
        $movementAsGuest = $this->movementOf2026();

        $viewers = [
            'a signed-in account' => UserModel::factory()->create(),
            'an administrator' => UserModel::factory()->admin()->create(),
        ];

        foreach ($viewers as $who => $viewer) {
            $this->actingAs($viewer);

            $this->assertEquals($membersAsGuest, $this->memberHistory()->membersOn($day, [$account]), "The members change for {$who}.");
            $this->assertEquals($movementAsGuest, $this->movementOf2026(), "The movement changes for {$who}.");
        }
    }

    private function travelToHistoryDay(): void
    {
        $this->travelTo('2026-12-22 12:00:00');
    }

    private function memberHistory(): AssociationMemberHistoryInterface
    {
        return $this->app->make(AssociationMemberHistoryInterface::class);
    }

    /** The first eleven months of 2026, so the close is a past day */
    private function movementOf2026(?AgeBands $bands = null): MemberMovementDTO
    {
        return $this->memberHistory()->movement($this->membershipPeriod('2026-01-01', '2026-11-30'), $bands);
    }

    private function membershipPeriod(string $first, string $last): MembershipPeriod
    {
        return new MembershipPeriod(MembershipDay::fromString($first), MembershipDay::fromString($last));
    }

    private function membershipStatus(bool $isMember): AssociationMembershipStatus
    {
        return $isMember ? AssociationMembershipStatus::Member : AssociationMembershipStatus::NotMember;
    }

    /** The id of the account, or an empty text without one */
    private function registerMember(string $from, ?string $until = null, bool $withAccount = true, ?string $bornOn = null): string
    {
        $accountId = $this->createRegisterMember(
            MembershipDay::fromString($from),
            $until === null ? null : MembershipDay::fromString($until),
            $withAccount,
            $bornOn === null ? null : MembershipDay::fromString($bornOn),
        );

        $this->assertSame($withAccount, $accountId !== null, 'createRegisterMember() returns the account id, or null without an account.');

        return (string) $accountId;
    }

    /**
     * @param  non-empty-list<string>  $accounts
     */
    private function historyQueries(array $accounts): int
    {
        $provider = $this->associationMemberHistoryProvider();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $provider->membersOn(MembershipDay::fromString('2026-03-01'), $accounts);
        $provider->movement($this->membershipPeriod('2026-01-01', '2026-11-30'), AgeBands::startingAt(0, 18));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    }
}
