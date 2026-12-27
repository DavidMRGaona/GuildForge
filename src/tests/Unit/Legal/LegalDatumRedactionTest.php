<?php

declare(strict_types=1);

namespace Tests\Unit\Legal;

use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Domain\Legal\Text\LegalDatumRedaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegalDatumRedactionTest extends TestCase
{
    private const string MARK = '[dato retirado]';

    public function test_it_covers_a_datum_written_in_plain_text_and_counts_it(): void
    {
        $html = '<p>Escriba a ana@ejemplo.org o a ana@ejemplo.org.</p>';

        $this->assertSame(2, LegalDatumRedaction::count($html, 'ana@ejemplo.org'));
        $this->assertSame('<p>Escriba a '.self::MARK.' o a '.self::MARK.'.</p>', LegalDatumRedaction::cover($html, 'ana@ejemplo.org'));
    }

    public function test_it_finds_a_datum_split_by_inline_tags(): void
    {
        $html = '<p>Escriba a <strong>ana</strong>@<em>ejemplo.org</em> hoy</p>';

        $this->assertSame(1, LegalDatumRedaction::count($html, 'ana@ejemplo.org'));
        $this->assertSame('<p>Escriba a <strong>'.self::MARK.'</strong><em></em> hoy</p>', LegalDatumRedaction::cover($html, 'ana@ejemplo.org'));
    }

    public function test_it_finds_a_datum_written_with_entities_and_non_breaking_spaces(): void
    {
        $html = '<p>Calle&nbsp;Mayor 1, Ma&#100;rid y ana&#64;ejemplo.org</p>';

        $this->assertSame(1, LegalDatumRedaction::count($html, 'Calle Mayor 1'));
        $this->assertSame('<p>'.self::MARK.', Ma&#100;rid y ana&#64;ejemplo.org</p>', LegalDatumRedaction::cover($html, 'Calle Mayor 1'));
        $this->assertSame('<p>Calle&nbsp;Mayor 1, Ma&#100;rid y '.self::MARK.'</p>', LegalDatumRedaction::cover($html, 'ana@ejemplo.org'));
    }

    public function test_a_link_that_held_the_datum_loses_its_address_and_keeps_its_text(): void
    {
        $html = '<p><a href="mailto:ana@ejemplo.org" class="x">ana@ejemplo.org</a></p>';

        $this->assertSame('<p><a class="x">'.self::MARK.'</a></p>', LegalDatumRedaction::cover($html, 'ana@ejemplo.org'));
    }

    public function test_a_title_or_an_alt_text_gets_the_mark(): void
    {
        $html = '<p><abbr title="Ana Pérez">AP</abbr></p>';

        $this->assertSame('<p><abbr title="'.self::MARK.'">AP</abbr></p>', LegalDatumRedaction::cover($html, 'Ana Pérez'));
    }

    public function test_it_refuses_a_datum_in_a_place_it_cannot_cover_without_breaking_the_text(): void
    {
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p><img src="https://ejemplo.org/ana-perez.png" alt="x"></p>', 'ana-perez');
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p data-owner="Ana Pérez">Texto</p>', 'Ana Pérez');
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p>Escriba a {{email}}</p>', '{{email}}');
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, "<p>Hola</p>\xB1\xFF ana@ejemplo.org", 'ana@ejemplo.org');
    }

    public function test_it_says_when_the_datum_is_not_there_and_changes_nothing(): void
    {
        $this->assertSame(0, LegalDatumRedaction::count('<p>Texto</p>', 'ana@ejemplo.org'));
        $this->assertRefused(LegalRedactionRefusal::NotFound, '<p>Texto</p>', 'ana@ejemplo.org');
    }

    public function test_it_never_crosses_a_paragraph(): void
    {
        $this->assertSame(0, LegalDatumRedaction::count('<p>Calle</p><p>Mayor</p>', 'CalleMayor'));
        $this->assertSame(0, LegalDatumRedaction::count('<p>Calle</p><p>Mayor</p>', 'Calle Mayor'));
    }

    public function test_a_datum_too_short_or_too_long_is_refused(): void
    {
        $this->assertRefused(LegalRedactionRefusal::TooShort, '<p>Texto</p>', ' ab ');
        $this->assertRefused(LegalRedactionRefusal::TooLong, '<p>Texto</p>', str_repeat('a', 201));
    }

    public function test_it_covers_a_datum_in_a_comment_without_touching_the_rest(): void
    {
        $this->assertSame('<p>Hola</p><!-- '.self::MARK.' -->', LegalDatumRedaction::cover('<p>Hola</p><!-- Ana Pérez -->', 'Ana Pérez'));
    }

    public function test_it_covers_the_datum_whatever_the_case_it_is_written_in(): void
    {
        $html = '<p>Escriba a Ana.Perez@EJEMPLO.org o a ANA.PEREZ@ejemplo.ORG</p>';

        $this->assertSame(2, LegalDatumRedaction::count($html, 'ana.perez@ejemplo.org'));
        $this->assertSame('<p>Escriba a '.self::MARK.' o a '.self::MARK.'</p>', LegalDatumRedaction::cover($html, 'ana.perez@ejemplo.org'));
    }

    public function test_a_link_with_the_datum_percent_encoded_loses_its_address(): void
    {
        $html = '<p><a href="mailto:ana.perez%40ejemplo.org">escribir</a> y <a href="https://ejemplo.org/?q=ANA.PEREZ@ejemplo.org">buscar</a></p>';

        $this->assertSame(2, LegalDatumRedaction::count($html, 'ana.perez@ejemplo.org'));
        $this->assertSame('<p><a>escribir</a> y <a>buscar</a></p>', LegalDatumRedaction::cover($html, 'ana.perez@ejemplo.org'));
    }

    public function test_a_datum_written_where_nobody_reads_it_still_counts_and_is_never_left_behind(): void
    {
        foreach (['<p>Hola</p><script>var a = "ana.perez@ejemplo.org";</script>', '<p data-owner="ana.perez%40ejemplo.org">Hola</p>', '<ana.perez@ejemplo.org>Hola'] as $html) {
            $this->assertSame(1, LegalDatumRedaction::count($html, 'ana.perez@ejemplo.org'), $html);
            $this->assertRefused(LegalRedactionRefusal::UnsafePlace, $html, 'ana.perez@ejemplo.org');
        }
    }

    public function test_a_link_with_the_datum_as_a_form_encodes_it_loses_its_address_and_a_plus_in_the_datum_is_still_found(): void
    {
        $html = '<p><a href="https://ejemplo.org/mapa?q=Calle+Mayor+1">Calle Mayor 1</a> y <a href="https://ejemplo.org/mapa?q=Calle%20Mayor%201">otra</a></p>';

        $this->assertSame(3, LegalDatumRedaction::count($html, 'Calle Mayor 1'));
        $this->assertSame('<p><a>'.self::MARK.'</a> y <a>otra</a></p>', LegalDatumRedaction::cover($html, 'Calle Mayor 1'));
        $this->assertSame('<p><a>'.self::MARK.'</a></p>', LegalDatumRedaction::cover('<p><a href="mailto:ana+x@ejemplo.org">ana+x@ejemplo.org</a></p>', 'ana+x@ejemplo.org'));
    }

    public function test_the_datum_encoded_that_way_where_nobody_reads_it_is_refused(): void
    {
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p>Texto</p><script>var u = "?q=Calle+Mayor+1";</script>', 'Calle Mayor 1');
        $this->assertSame('<p>Texto</p><!-- ?q='.self::MARK.' -->', LegalDatumRedaction::cover('<p>Texto</p><!-- ?q=Calle Mayor 1 -->', 'Calle Mayor 1'));
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p>Texto</p><!-- ?q=Calle+Mayor+1 -->', 'Calle Mayor 1');
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p data-q="Calle&#43;Mayor&#43;1">Texto</p>', 'Calle Mayor 1');
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p data-q="Calle+Mayor+1">Texto</p>', 'Calle Mayor 1');
    }

    /**
     * Every way a person could have written the same datum: each one is found, covered, and nothing of it is left.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function variants(): array
    {
        return [
            'a phone in a tel link' => ['<p>Llame al 600 000 000 o <a href="tel:+34600000000">aquí</a>.</p>', '600 000 000', '<p>Llame al '.self::MARK.' o <a>aquí</a>.</p>'],
            'two spaces in a row' => ['<p>Vive en Calle  Mayor 3.</p>', 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a line break' => ["<p>Vive en Calle\nMayor 3.</p>", 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a tab and a carriage return' => ["<p>Vive en Calle\t\r\nMayor 3.</p>", 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a non-breaking space and a space' => ['<p>Vive en Calle&nbsp; Mayor 3.</p>', 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a space and a non-breaking space' => ['<p>Vive en Calle &#160;Mayor 3.</p>', 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a narrow no-break space' => ["<p>Vive en Calle\u{202F}Mayor 3.</p>", 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a thin space' => ["<p>Vive en Calle\u{2009}Mayor 3.</p>", 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a zero width space' => ["<p>Vive en Ca\u{200B}lle Mayor 3.</p>", 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a zero width joiner entity' => ['<p>Vive en Ca&#8205;lle Mayor 3.</p>', 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a soft hyphen' => ["<p>Vive en Ca\u{00AD}lle Mayor 3.</p>", 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a soft hyphen entity' => ['<p>Vive en Ca&shy;lle Mayor 3.</p>', 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a place to break the word' => ['<p>Vive en Ca<wbr>lle Mayor 3.</p>', 'Calle Mayor 3', '<p>Vive en '.self::MARK.'<wbr>.</p>'],
            'a line break tag' => ['<p>Vive en Calle<br>Mayor 3.</p>', 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'accents as a letter and a mark' => ["<p>Escriba a Mari\u{0301}a Pe\u{0301}rez hoy.</p>", 'María Pérez', '<p>Escriba a '.self::MARK.' hoy.</p>'],
            'the datum with accents as a letter and a mark' => ['<p>Escriba a María Pérez hoy.</p>', "Mari\u{0301}a Pe\u{0301}rez", '<p>Escriba a '.self::MARK.' hoy.</p>'],
            'an entity with no semicolon' => ['<p>Escriba a ana&#64ejemplo.org hoy.</p>', 'ana@ejemplo.org', '<p>Escriba a '.self::MARK.' hoy.</p>'],
            'a hexadecimal entity with no semicolon' => ['<p>Escriba a ana&#x40x.es hoy.</p>', 'ana@x.es', '<p>Escriba a '.self::MARK.' hoy.</p>'],
            'a phone in a chat link' => ['<p>Escriba al <a href="https://wa.me/34600000000">600 000 000</a>.</p>', '600 000 000', '<p>Escriba al <a>'.self::MARK.'</a>.</p>'],
            'a phone in a chat link with a message' => ['<p><a href="https://wa.me/34600000000?text=Hola">WhatsApp</a></p>', '600 000 000', '<p><a>WhatsApp</a></p>'],
            'a phone with the prefix against a link without it' => ['<p><a href="tel:600000000">llamar</a></p>', '+34 600 000 000', '<p><a>llamar</a></p>'],
            'a phone with a percent-encoded prefix' => ['<p><a href="tel:%2B34%20600%20000%20000">llamar</a></p>', '600 000 000', '<p><a>llamar</a></p>'],
            'a phone with no spaces' => ['<p>Llame al 600000000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone with dashes' => ['<p>Llame al 600-000-000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone with dots and brackets' => ['<p>Llame al (+34) 600.000.000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone with the prefix glued' => ['<p>Llame al +34600000000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone with the prefix and spaces' => ['<p>Llame al +34 600 000 000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone split by an emphasis' => ['<p>Llame al 600 <strong>000</strong> 000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.'<strong></strong> hoy.</p>'],
            'a phone typed with a prefix against a text without it' => ['<p>Llame al 600000000 hoy.</p>', '+34 600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone in a title' => ['<p><abbr title="Teléfono +34 600000000">T</abbr></p>', '600 000 000', '<p><abbr title="Teléfono '.self::MARK.'">T</abbr></p>'],
            'a phone with a long dash' => ['<p>Llame al 600–000–000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone with an em dash and a non-breaking hyphen' => ["<p>Llame al 600\u{2014}000\u{2011}000 hoy.</p>", '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone with slashes' => ['<p>Llame al 600/000/000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone with a middle dot' => ['<p>Llame al 600·000·000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a document number with a dash' => ['<p>NIF 12345678-Z.</p>', '12345678Z', '<p>NIF '.self::MARK.'.</p>'],
            'a document number with dots and a dash' => ['<p>NIF 12.345.678-Z.</p>', '12345678Z', '<p>NIF '.self::MARK.'.</p>'],
            'a document number typed with dots against one with none' => ['<p>NIF 12345678Z.</p>', '12.345.678-Z', '<p>NIF '.self::MARK.'.</p>'],
            'a bank account with no spaces' => ['<p>Cuenta ES9121000418450200051332.</p>', 'ES91 2100 0418 4502 0005 1332', '<p>Cuenta '.self::MARK.'.</p>'],
            'a bank account with spaces against one typed with none' => ['<p>Cuenta ES91 2100 0418 4502 0005 1332.</p>', 'es9121000418450200051332', '<p>Cuenta '.self::MARK.'.</p>'],
            'a date with dashes' => ['<p>Nació el 15-01-1980.</p>', '15/01/1980', '<p>Nació el '.self::MARK.'.</p>'],
            'a date with dots' => ['<p>Nació el 15.01.1980.</p>', '15-01-1980', '<p>Nació el '.self::MARK.'.</p>'],
            'a document number in a title' => ['<p><abbr title="NIF 12.345.678-Z">N</abbr></p>', '12345678Z', '<p><abbr title="NIF '.self::MARK.'">N</abbr></p>'],
            'an entity with no semicolon next to a line break' => ['<p>Vive en Calle Mayo&#114<br>3.</p>', 'Calle Mayor 3', '<p>Vive en '.self::MARK.'.</p>'],
            'a phone typed with its prefix and no plus' => ['<p>Llame al 600 000 000 hoy.</p>', '34 600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone typed with its prefix in brackets and zeros' => ['<p>Llame al 600 000 000 hoy.</p>', '(0034) 600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone typed with a bracketed plus' => ['<p>Llame al 600 000 000 hoy.</p>', '(+34) 600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone typed with its prefix and no plus against the prefix glued' => ['<p>Llame al 34600000000 hoy.</p>', '34 600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a document number in a comment' => ['<p>Hola</p><!-- NIF 12.345.678-Z -->', '12345678Z', '<p>Hola</p><!-- NIF '.self::MARK.' -->'],
            'a date in a comment' => ['<p>Hola</p><!-- nació 15-01-1980 -->', '15/01/1980', '<p>Hola</p><!-- nació '.self::MARK.' -->'],
            'a bank account in a comment' => ['<p>Hola</p><!-- ES91 2100 0418 4502 0005 1332 -->', 'ES9121000418450200051332', '<p>Hola</p><!-- '.self::MARK.' -->'],
            'a phone typed with slashes and a plus' => ['<p>Llame al 600 000 000 hoy.</p>', '+34 600/000/000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone with slashes against one typed with a plus' => ['<p>Llame al +34 600/000/000 hoy.</p>', '600 000 000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a phone typed with a plus and slashes in a tel link' => ['<p>Llame <a href="tel:600000000">aquí</a>.</p>', '+34 600/000/000', '<p>Llame <a>aquí</a>.</p>'],
            'a phone typed all together with its prefix in a tel link' => ['<p>Llame <a href="tel:600000000">aquí</a>.</p>', '34600000000', '<p>Llame <a>aquí</a>.</p>'],
            'a phone typed all together with its prefix against the text without it' => ['<p>Llame al 600 000 000 hoy.</p>', '34600000000', '<p>Llame al '.self::MARK.' hoy.</p>'],
            'a short number typed with its code in a tel link' => ['<p>Llame <a href="tel:22123456">aquí</a>.</p>', '+47 22 12 34 56', '<p>Llame <a>aquí</a>.</p>'],
            'the datum in capitals with a mark and a joiner' => ["<p>CALLE\u{200D} MAYOR\u{00A0}\u{00A0}3</p>", 'calle mayor 3', '<p>'.self::MARK.'</p>'],
        ];
    }

    #[DataProvider('variants')]
    public function test_a_datum_written_in_another_way_is_found_covered_and_not_left_behind(string $html, string $datum, string $expected): void
    {
        $this->assertGreaterThan(0, LegalDatumRedaction::count($html, $datum));

        $covered = LegalDatumRedaction::cover($html, $datum);

        $this->assertSame($expected, $covered);
        $this->assertSame(0, LegalDatumRedaction::count($covered, $datum), 'Nothing of it is left, by the same comparison');
    }

    public function test_several_ways_of_writing_it_in_one_text_are_all_covered(): void
    {
        $html = "<p>Vive en Calle  Mayor 3, o en Calle\nMayor&nbsp;3, o en Ca\u{00AD}lle Mayor 3.</p>"
            .'<p>Contacto: <a href="tel:+34600000000">600 000 000</a> o <a href="https://wa.me/34600000000">WhatsApp</a>, 600&nbsp;000&nbsp;000.</p>';

        $address = LegalDatumRedaction::cover($html, 'Calle Mayor 3');

        $this->assertSame(0, LegalDatumRedaction::count($address, 'Calle Mayor 3'));
        $this->assertSame('<p>Vive en '.self::MARK.', o en '.self::MARK.', o en '.self::MARK.'.</p>', substr($address, 0, strpos($address, '</p>') + 4));

        $phone = LegalDatumRedaction::cover($html, '600 000 000');

        $this->assertSame(0, LegalDatumRedaction::count($phone, '600 000 000'));
        $this->assertStringNotContainsString('tel:', $phone);
        $this->assertStringNotContainsString('wa.me', $phone);
        $this->assertStringContainsString('Contacto: <a>'.self::MARK.'</a> o <a>WhatsApp</a>, '.self::MARK.'.</p>', $phone);
    }

    public function test_other_numbers_in_the_text_are_left_alone(): void
    {
        $html = '<p>Llame al 911 222 333 o escriba el 2026-12-01, la referencia 12345 o el 6000.</p>';

        $this->assertSame(0, LegalDatumRedaction::count($html, '600 000 000'));
        $this->assertSame(0, LegalDatumRedaction::count($html, '600-000-000'));
    }

    public function test_a_bad_percent_escape_never_hides_the_datum_next_to_it(): void
    {
        $html = '<p><a href="mailto:ana%40x.es">escribir</a> <a href="/buscar?n=%F1">buscar</a> <a href="/p?q=ana%40x.es&amp;n=%F1">otra</a></p>';

        $this->assertSame(2, LegalDatumRedaction::count($html, 'ana@x.es'));
        $covered = LegalDatumRedaction::cover($html, 'ana@x.es');

        $this->assertSame('<p><a>escribir</a> <a href="/buscar?n=%F1">buscar</a> <a>otra</a></p>', $covered);
        $this->assertSame(0, LegalDatumRedaction::count($covered, 'ana@x.es'));
    }

    public function test_a_comment_and_a_link_with_a_bad_escape_are_covered_and_the_end_is_checked_in_full(): void
    {
        $html = '<p>Hola</p><!-- tel:+34600000000 --> <a href="x%F1y?z=%2B34600000000">t</a>';

        $covered = LegalDatumRedaction::cover($html, '600 000 000');

        $this->assertSame('<p>Hola</p><!-- tel:'.self::MARK.' --> <a>t</a>', $covered);
        $this->assertSame(0, LegalDatumRedaction::count($covered, '600 000 000'));

        // A plus written as an escape is not read in a comment: the digits are stuck to a prefix nobody marks
        $this->assertRefused(LegalRedactionRefusal::AmbiguousNumber, '<p>Hola</p><!-- tel:%2B34600000000 -->', '600 000 000');
    }

    public function test_what_the_quick_look_would_miss_is_still_refused_at_the_end(): void
    {
        // Written in a place that cannot be cut and in a form only the full comparison reads
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p data-n="x%F1y%2B34600000000">Hola</p>', '600 000 000');
    }

    public function test_a_number_in_a_link_is_told_from_other_numbers(): void
    {
        $html = '<p><a href="https://ejemplo.org/p/2026/12">fecha</a> <a href="tel:+34911222333">otro</a></p>';

        $this->assertSame(0, LegalDatumRedaction::count($html, '600 000 000'));
        $this->assertSame(1, LegalDatumRedaction::count($html, '911 222 333'));
        $this->assertSame(0, LegalDatumRedaction::count($html, '12 12 12'), 'Few digits never count as a number');
    }

    public function test_another_letter_with_a_mark_is_not_the_datum(): void
    {
        $this->assertSame(0, LegalDatumRedaction::count('<p>Escriba a María.</p>', 'Maria'));
        $this->assertSame(0, LegalDatumRedaction::count("<p>Escriba a Mari\u{0301}a.</p>", 'Mari'));
    }

    public function test_it_shows_a_bit_of_text_around_the_first_places_and_says_when_a_word_is_cut(): void
    {
        $html = '<p>Si no sabe qué hacer, pregunte porque tiene que hacerlo. Y que no se olvide. Que sí. Y que no.</p>';

        $context = LegalDatumRedaction::context($html, 'que', limit: 2, radius: 10);

        $this->assertCount(2, $context['snippets']);
        $this->assertSame('que', mb_strtolower($context['snippets'][0]['match']));
        $this->assertStringEndsWith('por', $context['snippets'][0]['before']);
        $this->assertSame(['porque' => true, 'tiene que' => false], [
            'porque' => $context['snippets'][0]['cuts_word'],
            'tiene que' => $context['snippets'][1]['cuts_word'],
        ]);
        $this->assertSame(1, $context['word_cuts'], 'Only the one in "porque"; "qué" has another letter');
    }

    public function test_a_datum_inside_another_longer_one_is_told(): void
    {
        $context = LegalDatumRedaction::context('<p>Escriba a mariana@x.es o a ana@x.es.</p>', 'ana@x.es');

        $this->assertSame(1, $context['word_cuts']);
        $this->assertTrue($context['snippets'][0]['cuts_word']);
        $this->assertFalse($context['snippets'][1]['cuts_word']);
    }

    public function test_the_context_shows_only_what_is_read(): void
    {
        $context = LegalDatumRedaction::context('<p>Hola <strong>ana</strong>@x.es <a href="mailto:ana@x.es">y</a></p><!-- ana@x.es -->', 'ana@x.es');

        $this->assertCount(1, $context['snippets']);
        $this->assertSame('ana@x.es', $context['snippets'][0]['match']);
        $this->assertSame('Hola ', $context['snippets'][0]['before']);
    }

    private function assertRefused(LegalRedactionRefusal $reason, string $html, string $datum): void
    {
        try {
            LegalDatumRedaction::cover($html, $datum);
            $this->fail('It should refuse');
        } catch (LegalRedactionRefusedException $exception) {
            $this->assertSame($reason, $exception->reason);
        }
    }

    /**
     * Only the datum is cut, from its first to its last digit: the numbers next to it are other data.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function neighbours(): array
    {
        return [
            'a second phone after a dash' => ['<p>Tel. 600 000 000 - 611 222 333</p>', '600 000 000', '<p>Tel. '.self::MARK.' - 611 222 333</p>'],
            'a second phone before it' => ['<p>Tel. 611 222 333 - 600 000 000</p>', '600 000 000', '<p>Tel. 611 222 333 - '.self::MARK.'</p>'],
            'a postcode on the next line' => ['<p>600 000 000<br>28001 Madrid</p>', '600 000 000', '<p>'.self::MARK.'<br>28001 Madrid</p>'],
            'a postcode before it' => ['<p>28001 Madrid 600 000 000</p>', '600 000 000', '<p>28001 Madrid '.self::MARK.'</p>'],
            'a number after a full stop' => ['<p>600 000 000. 15 de enero</p>', '600 000 000', '<p>'.self::MARK.'. 15 de enero</p>'],
            'a date after a comma' => ['<p>Llame al 600 000 000, 12-12-2026</p>', '600 000 000', '<p>Llame al '.self::MARK.', 12-12-2026</p>'],
            'the datum typed with its prefix and a second phone' => ['<p>Tel. 600 000 000 - 611 222 333</p>', '+34 600 000 000', '<p>Tel. '.self::MARK.' - 611 222 333</p>'],
            'a prefix with a plus and a second phone' => ['<p>Tel. +34 600 000 000 / +34 611 222 333</p>', '600 000 000', '<p>Tel. '.self::MARK.' / +34 611 222 333</p>'],
            'a prefix with two zeros' => ['<p>Tel. 0034 600 000 000 y 611 222 333</p>', '600 000 000', '<p>Tel. '.self::MARK.' y 611 222 333</p>'],
            'a document number and a phone' => ['<p>NIF 12.345.678-Z, tel. 600 000 000</p>', '12345678Z', '<p>NIF '.self::MARK.', tel. 600 000 000</p>'],
        ];
    }

    #[DataProvider('neighbours')]
    public function test_only_the_datum_is_cut_and_the_numbers_next_to_it_stay(string $html, string $datum, string $expected): void
    {
        $this->assertSame($expected, LegalDatumRedaction::cover($html, $datum));
    }

    /**
     * A number with more digits or letters stuck to it may be a piece of another number: nothing is cut, and the person is told.
     *
     * @return array<string, array{string, string}>
     */
    public static function gluedNumbers(): array
    {
        return [
            'a digit after a phone' => ['<p>Expediente 6000000001 y teléfono 600 000 000.</p>', '600 000 000'],
            'a digit before a phone' => ['<p>Expediente 16000000000.</p>', '600000000'],
            'digits on both sides of a phone' => ['<p>Expediente 1600 000 0001.</p>', '600 000 000'],
            'a bank account that holds the digits' => ['<p>Cuenta ES9121000418450200051332.</p>', '21000418450200051332'],
            'a longer number that holds a phone, with dashes' => ['<p>Ref. 9-600-000-0005.</p>', '600 000 000'],
            'a letter before a document number' => ['<p>NIE X12345678Z.</p>', '12345678Z'],
            'a digit after a document number' => ['<p>Código 12345678Z1.</p>', '12345678Z'],
            'a date inside a longer number' => ['<p>Lote 115/01/1980.</p>', '15/01/1980'],
            'a number inside a longer one split by a tag' => ['<p>Ref. 600 000 000<b>1</b></p>', '600 000 000'],
            'a number in a title' => ['<p><abbr title="Ref 6000000001">R</abbr></p>', '600 000 000'],
            'a number in a comment' => ['<p>Hola</p><!-- ref 6000000001 -->', '600 000 000'],
            'a number in a link address' => ['<p><a href="https://ejemplo.org/doc/6000000001">documento</a></p>', '600 000 000'],
            'a number in a chat link with more digits' => ['<p><a href="https://wa.me/3460000000012">chat</a></p>', '600 000 000'],
        ];
    }

    #[DataProvider('gluedNumbers')]
    public function test_a_number_stuck_to_other_digits_is_refused_and_nothing_is_cut(string $html, string $datum): void
    {
        $this->assertGreaterThan(0, LegalDatumRedaction::count($html, $datum), 'It is found, so the person is told why it is not covered');
        $this->assertRefused(LegalRedactionRefusal::AmbiguousNumber, $html, $datum);
    }

    public function test_the_whole_number_can_be_covered_by_typing_it_whole(): void
    {
        $html = '<p>Expediente 6000000001 y teléfono 600 000 000.</p>';

        $this->assertSame('<p>Expediente '.self::MARK.' y teléfono 600 000 000.</p>', LegalDatumRedaction::cover($html, '6000000001'));
    }

    public function test_a_date_never_takes_a_country_prefix(): void
    {
        $this->assertRefused(LegalRedactionRefusal::AmbiguousNumber, '<p>Fecha 34 15-01-1980 y 115-01-1980.</p>', '15/01/1980');
        $this->assertSame('<p>Fecha 34 '.self::MARK.'.</p>', LegalDatumRedaction::cover('<p>Fecha 34 15-01-1980.</p>', '15/01/1980'));
    }

    public function test_a_number_inside_a_long_run_is_found_and_the_rest_of_the_run_stays(): void
    {
        $html = '<p>Referencias 111 222 333 444 600 000 000 555 666 777</p>';

        $this->assertSame('<p>Referencias 111 222 333 444 '.self::MARK.' 555 666 777</p>', LegalDatumRedaction::cover($html, '600 000 000'));
    }

    public function test_dates_and_numbers_that_are_not_the_datum_are_left_alone(): void
    {
        $html = '<p>Nació el 16-01-1980 con NIF 12345679-Z y cuenta ES9121000418450200051333.</p>';

        $this->assertSame(0, LegalDatumRedaction::count($html, '15/01/1980'));
        $this->assertSame(0, LegalDatumRedaction::count($html, '12345678Z'));
        $this->assertSame(0, LegalDatumRedaction::count($html, 'ES91 2100 0418 4502 0005 1332'));
    }

    public function test_a_tag_between_an_unfinished_entity_and_the_next_digit_does_not_make_another_character(): void
    {
        // The quick look read `&#1143` as one character; a browser reads `&#114` and then a 3
        $html = '<p>Calle Mayo&#114<b>3</b></p>';

        $this->assertSame(0, LegalDatumRedaction::count($html, 'Calle Mayor 3'));
        $this->assertSame(1, LegalDatumRedaction::count('<p>Calle Mayo&#114<br>3</p>', 'Calle Mayor 3'));
        $this->assertTrue(LegalDatumRedaction::says('<p>Mayo&#114<br>3</p>', 'Mayor 3'));
    }

    public function test_a_datum_written_another_way_where_nobody_reads_it_is_refused(): void
    {
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p>Hola</p><script>var n = "12.345.678-Z";</script>', '12345678Z');
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p>Hola</p><script>var n = "ES91-2100-0418-4502-0005-1332";</script>', 'ES91 2100 0418 4502 0005 1332');
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p>Hola</p><style>/* 15-01-1980 */</style>', '15/01/1980');
        $this->assertRefused(LegalRedactionRefusal::UnsafePlace, '<p data-n="600.000.000">Hola</p>', '600 000 000');
        $this->assertSame(1, LegalDatumRedaction::count('<p>Hola</p><script>var n = "12.345.678-Z";</script>', '12345678Z'));
    }

    public function test_a_short_number_typed_with_a_prefix_is_never_told_from_the_same_tail_of_another_number(): void
    {
        $html = '<p>Llame al 93 222 33 44 o al 91 222 33 44.</p>';

        $this->assertSame(1, LegalDatumRedaction::count($html, '91 222 33 44'));
        $this->assertSame('<p>Llame al 93 222 33 44 o al '.self::MARK.'.</p>', LegalDatumRedaction::cover($html, '91 222 33 44'));
        $this->assertSame(0, LegalDatumRedaction::count('<p>Llame al 222 33 44</p>', '+34 222 33 44'));
        $this->assertSame(1, LegalDatumRedaction::count('<p>Llame al 912 223 344</p>', '+34 912 223 344'));
    }
}
