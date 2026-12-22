<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Authorization;

use App\Application\Authorization\Contracts\AssociationMemberHistoryProviderInterface;
use App\Application\Authorization\DTOs\MembersByAgeDTO;
use App\Application\Authorization\DTOs\ProvidedAccountMembershipsDTO;
use App\Application\Authorization\DTOs\ProvidedMemberMovementDTO;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Application\Modules\Services\SingleProviderRegistryInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\Authorization\FakeAssociationMemberHistoryProvider;
use Tests\Support\Authorization\FakeRegisterMember;
use Tests\Support\Authorization\FakesAssociationMemberCountProvider;
use Tests\Support\Authorization\FakesAssociationMemberHistoryProvider;
use Tests\Support\Authorization\SecondFakeAssociationMemberHistoryProvider;
use Tests\TestCase;

/**
 * The association member history (core#1022) when a module keeps the members register: its answer,
 * checked, and never the association role's history instead.
 */
final class AssociationMemberHistoryProviderTest extends TestCase
{
    use FakesAssociationMemberCountProvider;
    use FakesAssociationMemberHistoryProvider;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.display_timezone' => 'Europe/Madrid']);
        $this->withoutAssociationMemberCountProvider();
        $this->withoutAssociationMemberHistoryProvider();
        $this->travelTo('2026-12-22 12:00:00');
    }

    public function test_the_history_is_bound_once_per_request_or_job(): void
    {
        $history = $this->history();

        $this->assertSame($history, $this->history());
        $this->app->forgetScopedInstances();
        $this->assertNotSame($history, $this->history());
    }

    public function test_the_register_tells_which_accounts_were_members_that_day(): void
    {
        [$member, $former, $other] = UserModel::factory()->count(3)->create()->all();
        $provider = $this->fakeAssociationMemberHistoryProvider();
        $provider->approximate = true;
        $provider->members = [
            $this->record('2026-01-10', accountId: $member->id),
            $this->record('2026-01-10', '2026-03-31', accountId: $former->id),
        ];

        $answer = $this->history()->membersOn($this->day('2026-04-01'), [strtoupper($member->id), $member->id, $former->id, $other->id, 'not-an-id']);

        $this->assertSame(AssociationMembershipStatus::Member, $answer->statusOf($member->id));
        $this->assertSame(AssociationMembershipStatus::NotMember, $answer->statusOf($former->id));
        $this->assertSame(AssociationMembershipStatus::NotMember, $answer->statusOf($other->id));
        $this->assertCount(3, $answer->statuses);
        $this->assertSame(AssociationMemberCountSource::Register, $answer->source);
        $this->assertTrue($answer->approximate);
        $this->assertNull($answer->gap);
        $this->assertCount(1, $provider->askedMembers);
    }

    public function test_the_register_is_asked_only_about_people_who_exist(): void
    {
        $account = UserModel::factory()->create();
        $deactivated = UserModel::factory()->create();
        $deactivated->delete();
        $anonymized = UserModel::factory()->create(['anonymized_at' => now()]);
        $bot = UserModel::factory()->create();
        $bot->forceFill(['bot_key' => 'forum.publisher'])->saveQuietly();
        $missing = (string) Str::uuid7();
        $provider = $this->fakeAssociationMemberHistoryProvider();
        $provider->members = [$this->record('2026-01-10', accountId: $deactivated->id), $this->record('2026-01-10', accountId: $anonymized->id)];

        $answer = $this->history()->membersOn($this->day('2026-04-01'), [$account->id, $deactivated->id, $anonymized->id, $bot->id, $missing]);

        $this->assertEqualsCanonicalizing([$account->id, $deactivated->id], $provider->askedMembers[0]['accounts']);
        // Leaving the site is not leaving the association
        $this->assertSame(AssociationMembershipStatus::Member, $answer->statusOf($deactivated->id));
        $this->assertSame(AssociationMembershipStatus::Unknown, $answer->statusOf($anonymized->id));
        $this->assertSame(AssociationMembershipStatus::Unknown, $answer->statusOf($missing));
        $this->assertSame(AssociationMembershipStatus::NotMember, $answer->statusOf($bot->id));
    }

    public function test_with_nobody_to_ask_about_the_register_is_not_asked(): void
    {
        $provider = $this->fakeAssociationMemberHistoryProvider();

        $answer = $this->history()->membersOn($this->day('2026-04-01'), []);

        $this->assertSame([], $answer->statuses);
        $this->assertSame(AssociationMemberCountSource::Register, $answer->source);
        $this->assertSame([], $provider->askedMembers);
    }

    public function test_too_many_accounts_are_refused_not_cut(): void
    {
        $this->fakeAssociationMemberHistoryProvider();
        $ids = array_map(static fn (): string => (string) Str::uuid7(), range(0, AssociationMemberHistoryInterface::MAX_ACCOUNTS));

        $this->expectException(InvalidArgumentException::class);

        $this->history()->membersOn($this->day('2026-04-01'), $ids);
    }

    public function test_the_register_tells_the_movement_with_members_without_an_account_and_their_ages(): void
    {
        $provider = $this->fakeAssociationMemberHistoryProvider();
        $provider->members = [
            $this->record('2024-01-01', bornOn: '2015-05-05'),
            $this->record('2024-01-01', '2026-02-28', bornOn: '1980-05-05'),
            $this->record('2026-03-01', bornOn: '1980-05-05'),
            $this->record('2026-03-01', '2026-04-01'),
            $this->record('2026-03-01'),
            $this->record('2020-01-01', '2025-12-31'),
            $this->record('2020-01-01', '2025-12-30'),
        ];

        $movement = $this->history()->movement($this->period('2026-01-01', '2026-11-30'), AgeBands::startingAt(0, 18));

        $this->assertSame([3, 3, 3, 3], [$movement->opening, $movement->joined, $movement->left, $movement->closing]);
        $this->assertSame([1, 1], $movement->closingByAge?->counts);
        $this->assertSame(1, $movement->closingByAge->withoutBirthDate);
        $this->assertSame('2026-11-30', $movement->closingDay?->value);
        $this->assertSame(AssociationMemberCountSource::Register, $movement->source);
        $this->assertFalse($movement->approximate);
        $this->assertNull($movement->gap);
    }

    public function test_a_period_that_has_not_ended_is_told_up_to_today(): void
    {
        $provider = $this->fakeAssociationMemberHistoryProvider();
        $provider->members = [$this->record('2026-12-23'), $this->record('2026-12-22')];

        $movement = $this->history()->movement($this->period('2026-01-01', '2026-12-31'));

        $this->assertSame('2026-12-22', $movement->closingDay?->value);
        $this->assertSame(1, $movement->closing);
        $this->assertSame([['first' => '2026-01-01', 'last' => '2026-12-22']], $provider->askedMovements);
    }

    public function test_a_day_still_to_come_is_unknown_and_nobody_is_asked(): void
    {
        $account = UserModel::factory()->create();
        $provider = $this->fakeAssociationMemberHistoryProvider();

        $answer = $this->history()->membersOn($this->day('2026-12-23'), [$account->id]);
        $movement = $this->history()->movement($this->period('2026-12-23', '2027-12-22'));

        $this->assertSame(MemberHistoryGap::FutureDay, $answer->gap);
        $this->assertSame(AssociationMembershipStatus::Unknown, $answer->statusOf($account->id));
        $this->assertSame(MemberHistoryGap::FutureDay, $movement->gap);
        $this->assertFalse($movement->isClosingKnown());
        $this->assertSame([], $provider->askedMembers);
        $this->assertSame([], $provider->askedMovements);
    }

    public function test_today_is_the_day_people_see(): void
    {
        // 23:30 in UTC is already the 23rd in Madrid
        $this->travelTo(now('UTC')->setDate(2026, 12, 22)->setTime(23, 30));
        $this->fakeAssociationMemberHistoryProvider();
        $account = UserModel::factory()->create();

        $this->assertNull($this->history()->membersOn($this->day('2026-12-23'), [$account->id])->gap);
        $this->assertSame(MemberHistoryGap::FutureDay, $this->history()->membersOn($this->day('2026-12-24'), [$account->id])->gap);
    }

    public function test_what_the_register_does_not_reach_is_unknown_and_not_a_fault(): void
    {
        $log = Log::spy();
        $provider = $this->fakeAssociationMemberHistoryProvider();
        $provider->answerMovement = new ProvidedMemberMovementDTO(null, null, null, 4, approximate: true);

        $movement = $this->history()->movement($this->period('2026-01-01', '2026-11-30'));

        $this->assertFalse($movement->isMovementKnown());
        $this->assertSame(4, $movement->closing);
        $this->assertTrue($movement->approximate);
        $this->assertSame(MemberHistoryGap::BeforeHistory, $movement->gap);

        $provider->answerMovement = ProvidedMemberMovementDTO::unknown();
        $movement = $this->history()->movement($this->period('2026-01-01', '2026-11-30'));

        $this->assertFalse($movement->isClosingKnown());
        $this->assertSame(MemberHistoryGap::BeforeHistory, $movement->gap);
        $this->assertSame(AssociationMemberCountSource::Register, $movement->source);
        $log->shouldNotHaveReceived('warning');
    }

    public function test_ages_nobody_asked_for_are_dropped(): void
    {
        $provider = $this->fakeAssociationMemberHistoryProvider();
        $provider->answerMovement = new ProvidedMemberMovementDTO(1, 0, 0, 1, new MembersByAgeDTO(AgeBands::startingAt(0), [1], 0));

        $this->assertNull($this->history()->movement($this->period('2026-01-01', '2026-11-30'))->closingByAge);
    }

    public function test_a_module_that_only_counts_today_leaves_the_history_unknown_never_the_role(): void
    {
        $log = Log::spy();
        $this->fakeAssociationMemberCountProvider(7);
        $holder = $this->roleHolder();

        $answer = $this->history()->membersOn($this->day('2026-12-22'), [$holder->id]);
        $movement = $this->history()->movement($this->period('2026-01-01', '2026-12-22'));

        $this->assertSame(MemberHistoryGap::RegisterWithoutHistory, $answer->gap);
        $this->assertSame(AssociationMembershipStatus::Unknown, $answer->statusOf($holder->id));
        $this->assertNull($answer->source);
        $this->assertSame(MemberHistoryGap::RegisterWithoutHistory, $movement->gap);
        $this->assertNull($movement->closing);
        $log->shouldNotHaveReceived('warning');
    }

    /**
     * @param  Closure(self): void  $break
     */
    #[DataProvider('brokenProviders')]
    public function test_a_provider_that_cannot_be_used_fails_closed_and_never_falls_back_to_the_role(Closure $break, string $reason): void
    {
        $holder = $this->roleHolder();
        $break($this);
        $log = Log::spy();

        $this->assertUnavailable(fn () => $this->history()->membersOn($this->day('2026-04-01'), [$holder->id]));
        $this->assertUnavailable(fn () => $this->history()->movement($this->period('2026-01-01', '2026-11-30')));

        // Once a day per provider and reason, whatever was asked
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === $reason
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.test'),
        );
    }

    /**
     * @return array<string, array{Closure(self): void, string}>
     */
    public static function brokenProviders(): array
    {
        return [
            'it throws' => [static function (self $test): void {
                $test->fakeAssociationMemberHistoryProvider()->failure = new RuntimeException('secret@example.test');
            }, 'threw'],
            'it cannot be built' => [static fn (self $test) => $test->registerProvider('App\\No\\Such\\Provider'), 'unbuildable'],
            'it is not a provider' => [static fn (self $test) => $test->registerProvider(stdClass::class), 'not_a_provider'],
            'two modules offer it' => [static function (self $test): void {
                $test->fakeAssociationMemberHistoryProvider();
                $test->registerProvider(SecondFakeAssociationMemberHistoryProvider::class, 'another-module');
            }, 'several_providers'],
        ];
    }

    public function test_an_answer_about_accounts_that_cannot_be_right_is_a_broken_provider(): void
    {
        $account = UserModel::factory()->create();
        $provider = $this->fakeAssociationMemberHistoryProvider();
        $provider->answerMembers = new ProvidedAccountMembershipsDTO([
            $account->id => AssociationMembershipStatus::Member,
            (string) Str::uuid7() => AssociationMembershipStatus::Member,
        ]);
        $log = Log::spy();

        $this->assertUnavailable(fn () => $this->history()->membersOn($this->day('2026-04-01'), [$account->id]));

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'unasked_account'
                && $context['provider'] === FakeAssociationMemberHistoryProvider::class
                && $context['module'] === 'memberships'
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), $account->id),
        );
    }

    public function test_a_movement_that_does_not_add_up_is_a_broken_provider(): void
    {
        $this->fakeAssociationMemberHistoryProvider()->answerMovement = new ProvidedMemberMovementDTO(10, 1, 1, 11);
        $log = Log::spy();

        $this->assertUnavailable(fn () => $this->history()->movement($this->period('2026-01-01', '2026-11-30')));

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'does_not_add_up',
        );
    }

    public function test_ages_that_are_not_a_list_are_a_broken_provider_too(): void
    {
        $bands = AgeBands::startingAt(0, 18);
        // @phpstan-ignore argument.type (what a provider breaking the contract could answer)
        $this->fakeAssociationMemberHistoryProvider()->answerMovement = new ProvidedMemberMovementDTO(1, 0, 0, 1, new MembersByAgeDTO($bands, ['young' => 1, 'old' => 0], 0));
        $log = Log::spy();

        $this->assertUnavailable(fn () => $this->history()->movement($this->period('2026-01-01', '2026-11-30'), $bands));

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === 'age_bands_not_a_list',
        );
    }

    public function test_the_answer_is_the_same_for_everybody(): void
    {
        $member = UserModel::factory()->create();
        $this->fakeAssociationMemberHistoryProvider()->members = [$this->record('2026-01-10', accountId: $member->id)];
        $asGuest = $this->history()->membersOn($this->day('2026-04-01'), [$member->id]);

        $this->actingAs(UserModel::factory()->admin()->create());

        $this->assertEquals($asGuest, $this->history()->membersOn($this->day('2026-04-01'), [$member->id]));
    }

    private function registerProvider(string $class, string $module = 'memberships'): void
    {
        $this->app->make(SingleProviderRegistryInterface::class)->register(AssociationMemberHistoryProviderInterface::class, $class, $module);
    }

    private function history(): AssociationMemberHistoryInterface
    {
        return $this->app->make(AssociationMemberHistoryInterface::class);
    }

    /**
     * @param  Closure(): mixed  $ask
     */
    private function assertUnavailable(Closure $ask): void
    {
        try {
            $ask();
        } catch (AssociationMemberHistoryUnavailableException $exception) {
            // Never the cause: its message may carry what a person entered
            $this->assertNull($exception->getPrevious());

            return;
        }

        $this->fail('The history should have been unavailable.');
    }

    private function roleHolder(): UserModel
    {
        $role = RoleModel::query()->firstOrCreate(['name' => 'socio'], ['display_name' => 'Socio']);
        $user = UserModel::factory()->create();
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    private function record(string $from, ?string $until = null, ?string $accountId = null, ?string $bornOn = null): FakeRegisterMember
    {
        return new FakeRegisterMember(
            $this->day($from),
            $until === null ? null : $this->day($until),
            $accountId,
            $bornOn === null ? null : $this->day($bornOn),
        );
    }

    private function day(string $day): MembershipDay
    {
        return MembershipDay::fromString($day);
    }

    private function period(string $first, string $last): MembershipPeriod
    {
        return new MembershipPeriod($this->day($first), $this->day($last));
    }
}
