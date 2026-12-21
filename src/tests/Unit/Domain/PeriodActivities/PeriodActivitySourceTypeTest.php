<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\PeriodActivities;

use App\Domain\PeriodActivities\ValueObjects\PeriodActivitySourceType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PeriodActivitySourceTypeTest extends TestCase
{
    public function test_it_tells_its_owner(): void
    {
        $type = PeriodActivitySourceType::tryFrom('game-tables.campaign_session');

        $this->assertInstanceOf(PeriodActivitySourceType::class, $type);
        $this->assertSame('game-tables.campaign_session', $type->value);
        $this->assertSame('game-tables', $type->owner());
        $this->assertSame('core', PeriodActivitySourceType::tryFrom('core.event')?->owner());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTypes(): iterable
    {
        yield 'no owner' => ['event'];
        yield 'capitals' => ['Core.event'];
        yield 'a trailing newline' => ["core.event\n"];
        yield 'empty' => [''];
        yield 'too long' => ['core.'.str_repeat('a', 100)];
    }

    #[DataProvider('invalidTypes')]
    public function test_anything_else_is_no_type(string $type): void
    {
        $this->assertNull(PeriodActivitySourceType::tryFrom($type));
    }
}
