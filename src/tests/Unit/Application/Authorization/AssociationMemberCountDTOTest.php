<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Authorization;

use App\Application\Authorization\DTOs\AssociationMemberCountDTO;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AssociationMemberCountDTOTest extends TestCase
{
    public function test_a_count_says_where_it_comes_from(): void
    {
        $result = AssociationMemberCountDTO::counted(12, AssociationMemberCountSource::Register);

        $this->assertTrue($result->isCounted());
        $this->assertSame(12, $result->count);
        $this->assertSame(AssociationMemberCountSource::Register, $result->source);
    }

    public function test_zero_members_is_a_count(): void
    {
        $result = AssociationMemberCountDTO::counted(0, AssociationMemberCountSource::Role);

        $this->assertTrue($result->isCounted());
        $this->assertSame(0, $result->count);
    }

    public function test_not_configured_is_no_count_at_all(): void
    {
        $result = AssociationMemberCountDTO::notConfigured();

        $this->assertFalse($result->isCounted());
        $this->assertNull($result->count);
        $this->assertNull($result->source);
    }

    public function test_a_count_is_never_negative(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AssociationMemberCountDTO::counted(-1, AssociationMemberCountSource::Role);
    }
}
