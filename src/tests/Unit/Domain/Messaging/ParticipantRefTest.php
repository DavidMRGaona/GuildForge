<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Messaging;

use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ParticipantRefTest extends TestCase
{
    private const string UUID = '0193b3c2-7a5e-7d11-9c2f-3a4b5c6d7e8f';

    #[Test]
    public function an_account_is_kept_in_lower_case(): void
    {
        $ref = ParticipantRef::account(strtoupper(self::UUID));

        $this->assertTrue($ref->isAccount());
        $this->assertSame('account:'.self::UUID, (string) $ref);
    }

    #[Test]
    public function a_party_has_a_module_type_and_a_stable_id(): void
    {
        $ref = ParticipantRef::party('game-tables.campaign-direction', self::UUID);

        $this->assertFalse($ref->isAccount());
        $this->assertSame('party:game-tables.campaign-direction:'.self::UUID, (string) $ref);
        $this->assertTrue($ref->equals(ParticipantRef::tryFromString((string) $ref) ?? ParticipantRef::account(self::UUID)));
    }

    #[Test]
    public function malformed_references_are_refused(): void
    {
        $this->assertNull(ParticipantRef::tryFromString('account:not-a-uuid'));
        $this->assertNull(ParticipantRef::tryFromString('party:NoModule:1'));
        $this->assertNull(ParticipantRef::tryFromString('party:game-tables.direction:'));
        $this->assertNull(ParticipantRef::tryFromString('party:game-tables.direction'));
        $this->assertNull(ParticipantRef::tryFromString('group:x'));

        $this->expectException(InvalidArgumentException::class);
        ParticipantRef::party(str_repeat('a', 60).'.thing', '1');
    }

    #[Test]
    public function conversation_ids_are_uuids_in_lower_case(): void
    {
        $this->assertSame(self::UUID, (string) ConversationId::fromString(strtoupper(self::UUID)));
        $this->assertNull(ConversationId::tryFrom('1'));
        $this->assertNotSame((string) ConversationId::generate(), (string) ConversationId::generate());
    }
}
