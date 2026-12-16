<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\UsageEventRule;
use App\Domain\Analytics\ValueObjects\UsageEventName;
use PHPUnit\Framework\TestCase;

final class UsageEventRuleTest extends TestCase
{
    public function test_counts_leave_as_buckets(): void
    {
        $this->assertNull(UsageEventRule::bucketOf(-1));
        $this->assertSame(
            ['0', '1', '2-5', '2-5', '6-20', '6-20', '21+', '21+'],
            array_map(UsageEventRule::bucketOf(...), [0, 1, 2, 5, 6, 20, 21, 5000]),
        );
    }

    public function test_short_texts_are_cleaned_and_cut(): void
    {
        $this->assertSame('hola mundo', UsageEventRule::shortText("  hola\u{202E}\t\n mundo "));
        $this->assertSame(50, mb_strlen(UsageEventRule::shortText(str_repeat('ñ', 80))));
        $this->assertSame('', UsageEventRule::shortText("\xC3\x28"));
    }

    public function test_texts_that_may_name_someone_never_leave(): void
    {
        $this->assertTrue(UsageEventRule::isSafeText('warhammer 40k'));
        $this->assertTrue(UsageEventRule::isSafeText('torneo 2026'));
        foreach (['ana@example.org', 'llamar al 600123456', 'https://example.org', 'Ab3dEfGhIjKlMnOpQrStUv'] as $unsafe) {
            $this->assertFalse(UsageEventRule::isSafeText($unsafe), $unsafe);
        }
    }

    public function test_keys_are_closed_codes(): void
    {
        foreach (['set', 'none', 'game_system', 'category:rol', 'dnd-5e', 'v1.2'] as $key) {
            $this->assertTrue(UsageEventRule::isKey($key), $key);
        }
        foreach (['', 'Rol', '-rol', 'dos palabras', 'ana@example.org', str_repeat('a', 51)] as $key) {
            $this->assertFalse(UsageEventRule::isKey($key), $key);
        }
    }

    public function test_names_are_owner_thing_and_verb(): void
    {
        $name = UsageEventName::tryFrom('game-tables.session_seat.taken');

        $this->assertNotNull($name);
        $this->assertSame('game-tables', $name->owner);
        $this->assertSame('session_seat', $name->thing);
        $this->assertSame('taken', $name->verb);
        $this->assertTrue(UsageEventName::tryFrom('panel.event.created')?->isPanel());
        $this->assertTrue(UsageEventName::tryFrom('core.page.viewed')?->isCore());

        foreach (['page', 'core.page', 'core.page.viewed.now', 'Core.page.viewed', 'core.page.viewed!', 'game_tables.a.b', 'core.'.str_repeat('a', 45).'.b'] as $invalid) {
            $this->assertNull(UsageEventName::tryFrom($invalid), $invalid);
        }
    }
}
