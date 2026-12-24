<?php

declare(strict_types=1);

namespace Tests\Unit\Legal;

use App\Domain\Legal\Text\PolicyEnumeration;
use App\Domain\Legal\Text\PolicyText;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PolicyTextTest extends TestCase
{
    #[Test]
    public function inline_text_allows_emphasis_links_and_retention_labels(): void
    {
        $text = 'Se guarda <strong>{{plazo_socios}}</strong>, <em>sin más</em>, según <a href="https://example.org/privacidad">esto</a> y <a href="/politica-de-cookies">esto</a>.';

        $this->assertSame($text, PolicyText::inline($text, 400, 'A text'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedInline(): iterable
    {
        yield 'a script' => ['Hola <script>alert(1)</script>'];
        yield 'an image' => ['Hola <img src="x">'];
        yield 'a paragraph' => ['Hola <p>mundo</p>'];
        yield 'an attribute on strong' => ['Hola <strong class="x">mundo</strong>'];
        yield 'a link with an attribute' => ['<a href="https://example.org" onclick="x()">x</a>'];
        yield 'a link to another scheme' => ['<a href="javascript:alert(1)">x</a>'];
        yield 'a link to http' => ['<a href="http://example.org">x</a>'];
        yield 'a protocol relative link' => ['<a href="//example.org">x</a>'];
        yield 'a link that is not closed' => ['<a href="/x">x'];
        yield 'a strong that is not closed' => ['<strong>x'];
        yield 'an entity' => ['Tolkien &amp; Cia'];
        yield 'a gap that is not a label' => ['Hola {{nombre}}'];
        yield 'a label that does not exist' => ['Hola {{plazo_inventado}}'];
        yield 'a stray bracket' => ['a < b'];
        yield 'a direction mark' => ["Hola \u{202E}mundo"];
        yield 'a control character' => ["Hola\x07mundo"];
        yield 'nothing' => ['   '];
    }

    #[DataProvider('refusedInline')]
    #[Test]
    public function inline_text_refuses_what_is_not_allowed(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);

        PolicyText::inline($text, 400, 'A text');
    }

    #[Test]
    public function inline_text_refuses_what_is_too_long(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PolicyText::inline(str_repeat('a', 401), 400, 'A text');
    }

    #[Test]
    public function plain_text_is_trimmed_and_has_no_markup_entities_or_labels(): void
    {
        $this->assertSame('mesas', PolicyText::plain('  mesas ', 50, 'A phrase'));

        foreach (['<strong>mesas</strong>', 'a &amp; b', '{{plazo_socios}}', ''] as $bad) {
            try {
                PolicyText::plain($bad, 50, 'A phrase');
                $this->fail('Expected a refusal for '.$bad);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function an_enumeration_reads_well_with_any_number_of_items(): void
    {
        $this->assertSame('', PolicyEnumeration::join([]));
        $this->assertSame('mesas', PolicyEnumeration::join(['mesas']));
        $this->assertSame('mesas y torneos', PolicyEnumeration::join(['mesas', 'torneos']));
        $this->assertSame('mesas, torneos y reservas', PolicyEnumeration::join(['mesas', 'torneos', 'reservas']));
        $this->assertSame('mesas, torneos o reservas', PolicyEnumeration::join(['mesas', 'torneos', 'reservas'], 'es', true));
        $this->assertSame('tables, tournaments and bookings', PolicyEnumeration::join(['tables', 'tournaments', 'bookings'], 'en'));
        $this->assertSame('tables or bookings', PolicyEnumeration::join(['tables', 'bookings'], 'en', true));
    }
}
