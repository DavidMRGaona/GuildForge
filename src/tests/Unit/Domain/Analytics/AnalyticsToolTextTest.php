<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\ValueObjects\AnalyticsToolText;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AnalyticsToolTextTest extends TestCase
{
    #[Test]
    public function it_trims_and_collapses_the_spaces(): void
    {
        $this->assertSame('Herramienta de ejemplo', AnalyticsToolText::from("  Herramienta \n de   ejemplo "));
    }

    #[Test]
    public function an_empty_text_is_no_datum(): void
    {
        $this->assertNull(AnalyticsToolText::from(null));
        $this->assertNull(AnalyticsToolText::from('   '));
        $this->assertTrue(AnalyticsToolText::isValid(''));
    }

    #[Test]
    public function markup_and_texts_over_the_limit_are_not_a_datum(): void
    {
        $this->assertNull(AnalyticsToolText::from('<b>Herramienta</b>'));
        $this->assertNull(AnalyticsToolText::from(str_repeat('a', AnalyticsToolText::MAX_LENGTH + 1)));
        $this->assertFalse(AnalyticsToolText::isValid('<b>x</b>'));
        $this->assertSame(str_repeat('a', AnalyticsToolText::MAX_LENGTH), AnalyticsToolText::from(str_repeat('a', AnalyticsToolText::MAX_LENGTH)));
    }
}
