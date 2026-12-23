<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Authorization;

use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\Exceptions\AssociationMemberHistoryUnavailableException;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Authorization\FakeAssociationMemberHistory;

/**
 * The double modules test with answers as the reader does.
 */
final class FakeAssociationMemberHistoryTest extends TestCase
{
    private const string ANA = '0193a0a0-0000-7000-8000-00000000000a';

    private const string LUIS = '0193a0a0-0000-7000-8000-00000000000b';

    private const string EVA = '0193a0a0-0000-7000-8000-00000000000c';

    public function test_it_tells_each_account_by_the_day(): void
    {
        $history = (new FakeAssociationMemberHistory)->member(self::ANA, from: '2026-01-15', until: '2026-06-30')->unknown(self::LUIS);

        $answer = $history->membersOn(MembershipDay::fromString('2026-06-30'), [strtoupper(self::ANA), self::LUIS, self::EVA, 'not-an-id']);

        $this->assertSame(AssociationMembershipStatus::Member, $answer->statusOf(self::ANA));
        $this->assertSame(AssociationMembershipStatus::Unknown, $answer->statusOf(self::LUIS));
        $this->assertSame(AssociationMembershipStatus::NotMember, $answer->statusOf(self::EVA));
        $this->assertSame(AssociationMembershipStatus::NotMember, $history->membersOn(MembershipDay::fromString('2026-07-01'), [self::ANA])->statusOf(self::ANA));
        // Ignored, as the reader does
        $this->assertCount(3, $answer->statuses);
        $this->assertSame('2026-06-30', $history->askedMembers[0]['day']);
    }

    public function test_a_gap_makes_every_account_unknown(): void
    {
        $history = (new FakeAssociationMemberHistory(gap: MemberHistoryGap::BeforeHistory))->member(self::ANA);

        $answer = $history->membersOn(MembershipDay::fromString('2026-06-30'), [self::ANA]);

        $this->assertSame(MemberHistoryGap::BeforeHistory, $answer->gap);
        $this->assertSame(AssociationMembershipStatus::Unknown, $answer->statusOf(self::ANA));
        $this->assertSame(AssociationMemberCountSource::Role, $answer->source);
    }

    public function test_a_gap_with_nobody_to_ask_has_no_source_as_in_the_reader(): void
    {
        foreach ([MemberHistoryGap::NotConfigured, MemberHistoryGap::RegisterWithoutHistory, MemberHistoryGap::FutureDay] as $gap) {
            $history = new FakeAssociationMemberHistory(gap: $gap);

            $this->assertNull($history->membersOn(MembershipDay::fromString('2026-06-30'), [self::ANA])->source);
        }
    }

    public function test_it_answers_the_movement_it_was_given(): void
    {
        $history = new FakeAssociationMemberHistory;
        $period = new MembershipPeriod(MembershipDay::fromString('2026-01-01'), MembershipDay::fromString('2026-12-31'));

        $this->assertSame(MemberHistoryGap::NotConfigured, $history->movement($period)->gap);

        $history->movement = MemberMovementDTO::known(1, 1, 0, 2, $period->lastDay, AssociationMemberCountSource::Role, approximate: true);

        $this->assertSame($history->movement, $history->movement($period));
        $this->assertCount(2, $history->askedMovements);
    }

    public function test_it_fails_when_told_to(): void
    {
        $history = new FakeAssociationMemberHistory(failure: AssociationMemberHistoryUnavailableException::providerFailed());

        $this->expectException(AssociationMemberHistoryUnavailableException::class);

        $history->membersOn(MembershipDay::fromString('2026-06-30'), [self::ANA]);
    }

    public function test_it_refuses_too_many_accounts_as_the_reader_does(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new FakeAssociationMemberHistory)->membersOn(
            MembershipDay::fromString('2026-06-30'),
            array_map(static fn (): string => (string) Str::uuid7(), range(0, AssociationMemberHistoryInterface::MAX_ACCOUNTS)),
        );
    }
}
