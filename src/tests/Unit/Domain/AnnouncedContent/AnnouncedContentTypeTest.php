<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\AnnouncedContent;

use App\Domain\AnnouncedContent\ValueObjects\AnnouncedContentType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnnouncedContentTypeTest extends TestCase
{
    public function test_it_knows_its_owner(): void
    {
        $type = AnnouncedContentType::tryFrom('game-tables.campaign_session');

        $this->assertSame('game-tables.campaign_session', $type?->value);
        $this->assertSame('game-tables', $type->owner());
    }

    #[DataProvider('invalidTypes')]
    public function test_anything_else_is_not_a_type(string $type): void
    {
        $this->assertNull(AnnouncedContentType::tryFrom($type));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTypes(): iterable
    {
        yield 'blank' => [''];
        yield 'without its module' => ['discussion'];
        yield 'with nothing after the module' => ['forum.'];
        yield 'capitals' => ['Forum.Discussion'];
    }
}
