<?php

declare(strict_types=1);

namespace Tests\Unit\Application\EventParticipants;

use App\Application\EventParticipants\DTOs\EventGuestDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsResultDTO;
use App\Application\EventParticipants\Enums\EventParticipantsOutcome;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EventParticipantsDTOTest extends TestCase
{
    private const string ANA = '0195f3a2-7c1e-7d4b-9a8e-2f6c1b3d4e5f';

    public function test_a_guest_needs_a_reference(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EventGuestDTO(' ', 'Ana', 'ana@example.test');
    }

    public function test_a_guest_needs_a_valid_email_address(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EventGuestDTO('7', 'Ana', 'not-an-address');
    }

    public function test_participants_keep_each_account_once(): void
    {
        $participants = new EventParticipantsDTO([self::ANA, self::ANA]);

        $this->assertSame([self::ANA], $participants->userIds);
    }

    public function test_participants_only_take_account_uuids(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EventParticipantsDTO(['42']);
    }

    public function test_a_guest_reference_is_used_once_within_a_source(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EventParticipantsDTO(guests: [
            new EventGuestDTO('7', 'Ana', 'ana@example.test'),
            new EventGuestDTO('7', 'Luis', 'luis@example.test'),
        ]);
    }

    public function test_a_failed_result_has_nobody_and_is_not_read(): void
    {
        $result = EventParticipantsResultDTO::failed();

        $this->assertSame(EventParticipantsOutcome::Failed, $result->outcome);
        $this->assertFalse($result->isRead());
        $this->assertSame([], $result->userIds);
        $this->assertSame([], $result->guests);
        $this->assertSame(0, $result->count());
        $this->assertSame(0, $result->totalCount());
    }

    public function test_people_nobody_can_identify_are_none_unless_the_source_says_so(): void
    {
        $this->assertSame(0, new EventParticipantsDTO([self::ANA])->unidentified);
        $this->assertSame(2, new EventParticipantsDTO(unidentified: 2)->unidentified);
    }

    public function test_a_negative_number_of_people_nobody_can_identify_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EventParticipantsDTO(unidentified: -1);
    }

    public function test_a_read_result_counts_accounts_and_guests(): void
    {
        $result = EventParticipantsResultDTO::read([self::ANA], [new EventGuestDTO('core:7', 'Luis', 'luis@example.test')]);

        $this->assertTrue($result->isRead());
        $this->assertSame(2, $result->count());
        $this->assertSame(2, $result->totalCount());
    }

    public function test_the_total_adds_whoever_nobody_can_identify_any_more(): void
    {
        $result = EventParticipantsResultDTO::read([self::ANA], [], 3);

        $this->assertSame([1, 4], [$result->count(), $result->totalCount()]);
    }
}
