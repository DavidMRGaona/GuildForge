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
        yield 'a tag that swallows a link opening' => ['Texto. <img src=x onerror=alert(1) <a href="/x">x</a>'];
        yield 'a link opening inside another tag' => ['<b <a href="/x">x</a>'];
        yield 'an image' => ['Hola <img src="x">'];
        yield 'a paragraph' => ['Hola <p>mundo</p>'];
        yield 'an attribute on strong' => ['Hola <strong class="x">mundo</strong>'];
        yield 'a link with an attribute' => ['<a href="https://example.org" onclick="x()">x</a>'];
        yield 'a link to another scheme' => ['<a href="javascript:alert(1)">x</a>'];
        yield 'a link to http' => ['<a href="http://example.org">x</a>'];
        yield 'a link with a user name' => ['<a href="https://aepd.es@evil.example">x</a>'];
        yield 'a link with a gap' => ['<a href="/p/{{plazo_socios}}">x</a>'];
        yield 'nested links' => ['<a href="/a">uno <a href="/b">dos</a></a>'];
        yield 'tags closed in the wrong order' => ['<strong><em>x</strong></em>'];
        yield 'a closing tag that was not opened' => ['x</em>'];
        yield 'a line break' => ["Una\nlínea"];
        yield 'a zero-width space' => ["Hola\u{200B}mundo"];
        yield 'invalid UTF-8' => ["Hola \xC3\x28 mundo"];
        yield 'a translation key nobody translated' => ['forum::policy.title'];
        yield 'a section by its number' => ['Véase el apartado 7'];
        yield 'a section in Spanish with another word' => ['Véase la sección 7.'];
        yield 'a section in English' => ['See section 7.'];
        yield 'the gap of what is announced outside a use' => ['Cuando {{anunciado}}.'];
        yield 'a protocol relative link' => ['<a href="//example.org">x</a>'];
        yield 'a link that is not closed' => ['<a href="/x">x'];
        yield 'a strong that is not closed' => ['<strong>x'];
        yield 'an entity' => ['Tolkien &amp; Cia'];
        yield 'a numeric entity' => ['Tolkien &#38; Cia'];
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
    public function inline_text_allows_an_ampersand_that_is_not_an_entity_and_the_gaps_of_the_core(): void
    {
        $text = 'Juegos de D&D y <a href="https://example.org/p?a=1&b=2">más</a>, véase el apartado {{apartado_plazos}}, cuando {{anunciado}}.';

        $this->assertSame($text, PolicyText::inline($text, 400, 'A text', allowAnnounced: true));
    }

    #[Test]
    public function the_gap_of_what_is_announced_is_allowed_only_where_it_is_asked_for(): void
    {
        $text = 'Puede enviar un anuncio cuando {{anunciado}}.';

        $this->assertSame($text, PolicyText::inline($text, 400, 'A text', sentence: true, allowAnnounced: true));

        $this->expectException(InvalidArgumentException::class);
        PolicyText::inline($text, 400, 'A text', sentence: true);
    }

    #[Test]
    public function an_article_of_the_law_may_be_cited_with_its_apartado(): void
    {
        $text = 'Según el apartado 1 del artículo 6 del RGPD, y el apartado 12 de art. 5.';

        $this->assertSame($text, PolicyText::inline($text, 400, 'A text'));
    }

    #[Test]
    public function a_phrase_is_lower_case_with_no_full_stop_and_no_semicolon(): void
    {
        $this->assertSame('las mesas de juego', PolicyText::phrase('las mesas de juego', 120, 'A phrase'));

        foreach (['Las mesas', 'las mesas.', 'mesas; torneos', '<b>mesas</b>'] as $bad) {
            try {
                PolicyText::phrase($bad, 120, 'A phrase');
                $this->fail('Expected a refusal for '.$bad);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function the_text_that_is_kept_is_the_text_trimmed(): void
    {
        $this->assertSame('Texto.', PolicyText::inline('  Texto.  ', 400, 'A text', sentence: true));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notSentences(): iterable
    {
        yield 'lower case at the start' => ['texto sin mayúscula.'];
        yield 'no full stop' => ['Texto sin punto'];
        yield 'a bold label in lower case' => ['<strong>texto:</strong> Algo.'];
    }

    #[DataProvider('notSentences')]
    #[Test]
    public function a_sentence_starts_with_a_capital_and_ends_with_a_full_stop(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);

        PolicyText::inline($text, 400, 'A text', sentence: true);
    }

    #[Test]
    public function a_sentence_may_start_with_a_label_in_bold(): void
    {
        $text = '<strong>Datos de socios:</strong> Mientras dure la relación.';

        $this->assertSame($text, PolicyText::inline($text, 400, 'A text', sentence: true));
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

    #[Test]
    public function english_is_any_variant_of_english(): void
    {
        foreach (['en', 'en_GB', 'EN-us'] as $locale) {
            $this->assertSame('tables and bookings', PolicyEnumeration::join(['tables', 'bookings'], $locale));
        }
    }

    #[Test]
    public function a_phrase_said_twice_is_said_once(): void
    {
        $this->assertSame('inscripciones y mesas', PolicyEnumeration::join(['inscripciones', 'mesas', 'inscripciones']));
        $this->assertSame('inscripciones', PolicyEnumeration::join(['inscripciones', 'inscripciones']));
    }

    /**
     * @return iterable<string, array{list<string>, bool, string}>
     */
    public static function spanishSounds(): iterable
    {
        yield 'y before i' => [['encuestas', 'inscripciones'], false, 'encuestas e inscripciones'];
        yield 'y before hi' => [['encuestas', 'historiales'], false, 'encuestas e historiales'];
        yield 'y before hie keeps its sound' => [['encuestas', 'hielo'], false, 'encuestas y hielo'];
        yield 'y before ia keeps its sound' => [['mesas', 'iaido'], false, 'mesas y iaido'];
        yield 'y before a capital I' => [['mesas', 'Inscripciones'], false, 'mesas e Inscripciones'];
        yield 'y before an article' => [['mesas', 'las inscripciones'], false, 'mesas y las inscripciones'];
        yield 'y before a quote' => [['mesas', '"inscripciones"'], false, 'mesas e "inscripciones"'];
        yield 'o before o' => [['mesas', 'otras cosas'], true, 'mesas u otras cosas'];
        yield 'o before ho' => [['mesas', 'hogares'], true, 'mesas u hogares'];
        yield 'o before another letter' => [['mesas', 'torneos'], true, 'mesas o torneos'];
        yield 'y before an accented i' => [['mesas', 'índices'], false, 'mesas e índices'];
        yield 'y before an accented i of a loan word' => [['mesas', 'ítems'], false, 'mesas e ítems'];
        yield 'y before an angle quote' => [['mesas', '«inscripciones»'], false, 'mesas e «inscripciones»'];
        yield 'y before a typographic quote' => [['mesas', '“inscripciones”'], false, 'mesas e “inscripciones”'];
        yield 'o before an accented o' => [['mesas', 'óperas'], true, 'mesas u óperas'];
        yield 'o before an angle quote' => [['mesas', '«otras»'], true, 'mesas u «otras»'];
        yield 'three with e' => [['mesas', 'torneos', 'inscripciones'], false, 'mesas, torneos e inscripciones'];
    }

    /**
     * @param  list<string>  $items
     */
    #[DataProvider('spanishSounds')]
    #[Test]
    public function in_spanish_the_word_follows_the_sound(array $items, bool $alternatives, string $expected): void
    {
        $this->assertSame($expected, PolicyEnumeration::join($items, 'es', $alternatives));
    }
}
