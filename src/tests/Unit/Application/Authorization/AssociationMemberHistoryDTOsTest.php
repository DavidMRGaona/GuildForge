<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Authorization;

use App\Application\Authorization\DTOs\AccountMembershipsDTO;
use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\DTOs\MembersByAgeDTO;
use App\Application\Authorization\DTOs\ProvidedAccountMembershipsDTO;
use App\Application\Authorization\DTOs\ProvidedMemberMovementDTO;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use Closure;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssociationMemberHistoryDTOsTest extends TestCase
{
    private const string ANA = '0193a0a0-0000-7000-8000-00000000000a';

    private const string LUIS = '0193a0a0-0000-7000-8000-00000000000b';

    public function test_an_account_nobody_asked_about_is_unknown_never_not_a_member(): void
    {
        $answer = AccountMembershipsDTO::known(
            [self::ANA => AssociationMembershipStatus::Member],
            AssociationMemberCountSource::Role,
            approximate: true,
        );

        $this->assertSame(AssociationMembershipStatus::Member, $answer->statusOf(strtoupper(self::ANA)));
        $this->assertSame(AssociationMembershipStatus::Unknown, $answer->statusOf(self::LUIS));
        $this->assertNull($answer->gap);
    }

    public function test_an_answer_that_knows_nothing_says_why_and_is_unknown_for_everybody(): void
    {
        $answer = AccountMembershipsDTO::unknown([self::ANA, self::LUIS], MemberHistoryGap::BeforeHistory, AssociationMemberCountSource::Role);

        $this->assertSame([self::ANA => AssociationMembershipStatus::Unknown, self::LUIS => AssociationMembershipStatus::Unknown], $answer->statuses);
        $this->assertSame(MemberHistoryGap::BeforeHistory, $answer->gap);
        $this->assertSame(AssociationMemberCountSource::Role, $answer->source);
        $this->assertFalse($answer->approximate);
    }

    public function test_a_known_movement_carries_every_figure(): void
    {
        $day = MembershipDay::fromString('2026-12-31');
        $movement = MemberMovementDTO::known(10, 3, 2, 11, $day, AssociationMemberCountSource::Register, approximate: true);

        $this->assertTrue($movement->isMovementKnown());
        $this->assertTrue($movement->isClosingKnown());
        $this->assertSame([10, 3, 2, 11], [$movement->opening, $movement->joined, $movement->left, $movement->closing]);
        $this->assertSame($day, $movement->closingDay);
        $this->assertNull($movement->gap);
    }

    public function test_a_movement_that_does_not_add_up_cannot_be_told(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MemberMovementDTO::known(10, 3, 2, 12, MembershipDay::fromString('2026-12-31'), AssociationMemberCountSource::Register, approximate: false);
    }

    public function test_the_closing_can_be_known_alone(): void
    {
        $movement = MemberMovementDTO::closingOnly(0, MembershipDay::fromString('2026-12-31'), AssociationMemberCountSource::Role, approximate: true, gap: MemberHistoryGap::BeforeHistory);

        $this->assertFalse($movement->isMovementKnown());
        $this->assertTrue($movement->isClosingKnown());
        $this->assertSame(0, $movement->closing);
        $this->assertNull($movement->opening);
        $this->assertNull($movement->joined);
        $this->assertNull($movement->left);
        $this->assertSame(MemberHistoryGap::BeforeHistory, $movement->gap);
    }

    public function test_an_unknown_movement_has_no_figure_at_all(): void
    {
        $movement = MemberMovementDTO::unknown(MemberHistoryGap::NotConfigured);

        $this->assertFalse($movement->isMovementKnown());
        $this->assertFalse($movement->isClosingKnown());
        $this->assertNull($movement->closing);
        $this->assertNull($movement->closingDay);
        $this->assertNull($movement->source);
        $this->assertNull($movement->closingByAge);
    }

    public function test_ages_pair_each_band_with_its_count(): void
    {
        $byAge = new MembersByAgeDTO(AgeBands::startingAt(0, 18), [2, 5], 1);

        $this->assertSame([['from' => 0, 'to' => 17, 'count' => 2], ['from' => 18, 'to' => null, 'count' => 5]], $byAge->rows());
        $this->assertSame(8, $byAge->total());
    }

    #[DataProvider('movements')]
    public function test_what_a_register_answers_about_a_period_is_checked(ProvidedMemberMovementDTO $answer, ?string $rule): void
    {
        $this->assertSame($rule, $answer->brokenRule(AgeBands::startingAt(0, 18)));
    }

    /**
     * @return array<string, array{ProvidedMemberMovementDTO, string|null}>
     */
    public static function movements(): array
    {
        $bands = AgeBands::startingAt(0, 18);
        $ages = new MembersByAgeDTO($bands, [4, 6], 1);

        return [
            'right' => [new ProvidedMemberMovementDTO(10, 3, 2, 11, $ages), null],
            'the closing alone' => [new ProvidedMemberMovementDTO(null, null, null, 11, $ages), null],
            'nothing known' => [ProvidedMemberMovementDTO::unknown(), null],
            'a negative figure' => [new ProvidedMemberMovementDTO(-1, 13, 1, 11, $ages), 'negative_figure'],
            'a negative closing' => [new ProvidedMemberMovementDTO(null, null, null, -1), 'negative_figure'],
            'figures missing' => [new ProvidedMemberMovementDTO(10, 3, null, 11, $ages), 'partial_movement'],
            'a movement without its closing' => [new ProvidedMemberMovementDTO(10, 3, 2, null), 'partial_movement'],
            'it does not add up' => [new ProvidedMemberMovementDTO(10, 3, 2, 12, $ages), 'does_not_add_up'],
            'no ages when asked for' => [new ProvidedMemberMovementDTO(10, 3, 2, 11), 'age_bands_missing'],
            'ages that do not add up to the closing' => [new ProvidedMemberMovementDTO(10, 3, 2, 11, new MembersByAgeDTO($bands, [4, 6], 0)), 'age_bands_do_not_add_up'],
            'a band missing' => [new ProvidedMemberMovementDTO(10, 3, 2, 11, new MembersByAgeDTO($bands, [10], 1)), 'age_bands_do_not_add_up'],
            'other bands' => [new ProvidedMemberMovementDTO(10, 3, 2, 11, new MembersByAgeDTO(AgeBands::startingAt(0, 14), [4, 6], 1)), 'age_bands_do_not_add_up'],
            // @phpstan-ignore argument.type (what a provider breaking the contract could answer)
            'bands out of order, as counting with $counts[$band]++ leaves them' => [new ProvidedMemberMovementDTO(10, 3, 2, 11, new MembersByAgeDTO($bands, [1 => 6, 0 => 4], 1)), 'age_bands_not_a_list'],
            // @phpstan-ignore argument.type (what a provider breaking the contract could answer)
            'bands by name' => [new ProvidedMemberMovementDTO(10, 3, 2, 11, new MembersByAgeDTO($bands, ['young' => 4, 'old' => 6], 1)), 'age_bands_not_a_list'],
            // @phpstan-ignore argument.type (what a provider breaking the contract could answer)
            'counts that are not numbers' => [new ProvidedMemberMovementDTO(10, 3, 2, 11, new MembersByAgeDTO($bands, ['4', '6'], 1)), 'age_bands_not_a_list'],
            'a negative band' => [new ProvidedMemberMovementDTO(10, 3, 2, 11, new MembersByAgeDTO($bands, [12, -1], 0)), 'negative_figure'],
        ];
    }

    public function test_ages_are_not_needed_when_nobody_asked_for_them(): void
    {
        $this->assertNull((new ProvidedMemberMovementDTO(10, 3, 2, 11))->brokenRule(null));
    }

    /**
     * @param  array<mixed>  $statuses
     */
    #[DataProvider('memberships')]
    public function test_what_a_register_answers_about_accounts_is_checked(array $statuses, ?string $rule): void
    {
        $this->assertSame($rule, (new ProvidedAccountMembershipsDTO($statuses))->brokenRule([self::ANA]));
    }

    /**
     * @return array<string, array{array<mixed>, string|null}>
     */
    public static function memberships(): array
    {
        return [
            'right' => [[self::ANA => AssociationMembershipStatus::NotMember], null],
            'right, in capitals' => [[strtoupper(self::ANA) => AssociationMembershipStatus::Member], null],
            'an account nobody asked about' => [[self::ANA => AssociationMembershipStatus::Member, self::LUIS => AssociationMembershipStatus::Member], 'unasked_account'],
            'an account left out' => [[], 'missing_account'],
            'something else than a status' => [[self::ANA => true], 'not_a_status'],
        ];
    }

    /**
     * @param  Closure(): object  $answer
     */
    #[DataProvider('answersNamingAccounts')]
    public function test_an_answer_that_names_accounts_is_hidden_when_dumped_and_never_stored(Closure $answer): void
    {
        $this->assertStringNotContainsString(self::ANA, print_r($answer(), true));

        foreach ([serialize(...), json_encode(...)] as $store) {
            try {
                $store($answer());
                $this->fail('The accounts asked about are never stored.');
            } catch (LogicException $exception) {
                $this->assertStringNotContainsString(self::ANA, $exception->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{Closure(): object}>
     */
    public static function answersNamingAccounts(): array
    {
        $statuses = [self::ANA => AssociationMembershipStatus::Member];

        return [
            'the reader\'s' => [static fn (): object => AccountMembershipsDTO::known($statuses, AssociationMemberCountSource::Role, approximate: true)],
            'the register\'s' => [static fn (): object => new ProvidedAccountMembershipsDTO($statuses)],
        ];
    }
}
