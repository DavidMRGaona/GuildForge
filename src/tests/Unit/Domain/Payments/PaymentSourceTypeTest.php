<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Payments;

use App\Domain\Payments\ValueObjects\PaymentSourceType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentSourceTypeTest extends TestCase
{
    public function test_a_type_is_its_owner_and_its_name(): void
    {
        $type = PaymentSourceType::tryFrom('memberships.fee');

        $this->assertNotNull($type);
        $this->assertSame('memberships.fee', $type->value);
        $this->assertSame('memberships', $type->owner());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTypes(): iterable
    {
        yield 'empty' => [''];
        yield 'no owner' => ['fee'];
        yield 'capitals' => ['Memberships.fee'];
        yield 'spaces' => ['member ships.fee'];
        yield 'three parts' => ['memberships.fee.extra'];
        yield 'trailing newline' => ["memberships.fee\n"];
        yield 'too long' => ['memberships.'.str_repeat('a', PaymentSourceType::MAX_LENGTH)];
    }

    #[DataProvider('invalidTypes')]
    public function test_an_invalid_type_is_refused(string $type): void
    {
        $this->assertNull(PaymentSourceType::tryFrom($type));
    }
}
