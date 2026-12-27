<?php

declare(strict_types=1);

namespace Tests\Unit\Legal;

use App\Domain\Legal\Enums\LegalDatumPlaceKind;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Domain\Legal\Text\LegalDatumPlace;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Domain\Legal\Text\LegalDatumSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegalDatumRedactionTest extends TestCase
{
    /**
     * @return list<string> what goes, place by place
     */
    private function whatGoes(string $html, string $datum): array
    {
        return array_map(static fn (LegalDatumPlace $place): string => $place->match, LegalDatumRedaction::find($html, $datum));
    }

    private function coverAll(string $html, string $datum): string
    {
        return LegalDatumRedaction::cover($html, LegalDatumRedaction::find($html, $datum));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function waysOfWritingIt(): iterable
    {
        yield 'as it is' => ['ana@ejemplo.org', 'ana@ejemplo.org'];
        yield 'capitals' => ['ana@ejemplo.org', 'ANA@Ejemplo.org'];
        yield 'an entity' => ['ana@ejemplo.org', 'ana&#64;ejemplo.org'];
        yield 'an entity with no semicolon' => ['ana@ejemplo.org', 'ana&#64ejemplo.org'];
        yield 'an invisible character' => ['ana@ejemplo.org', "ana\u{200B}@ejem\u{00AD}plo.org"];
        yield 'no accents' => ['José Núñez', 'Jose Nunez'];
        yield 'accents the datum has not' => ['Jose Nunez', 'José Núñez'];
        yield 'accents apart' => ['María', "Mari\u{0301}a"];
        yield 'an accent apart at the end' => ['José', "Jose\u{0301}"];
        yield 'accents as old entities' => ['María', 'Mar&iacutea'];
        yield 'accents as entities' => ['María', 'Mar&iacute;a'];
        yield 'another space' => ['María Núñez', 'María&nbsp;Núñez'];
        yield 'a line of the source' => ['María Núñez', "María\n   Núñez"];
        yield 'a dot instead of a space' => ['Ana Pérez', 'ana.perez'];
        yield 'a dash instead of a space' => ['Ana Pérez', 'ana-perez'];
        yield 'a printed apostrophe' => ["D'Abreu", 'D’Abreu'];
        yield 'a printed apostrophe as an entity' => ["D'Abreu", 'D&rsquo;Abreu'];
        yield 'a printed apostrophe the datum has' => ['D’Abreu', "D'Abreu"];
        yield 'another apostrophe' => ["D'Abreu", 'D´Abreu'];
        yield 'a grave accent as an apostrophe' => ["D'Abreu", 'D`Abreu'];
        yield 'a space instead of a dash' => ['García-López', 'García López'];
        yield 'another dash' => ['García-López', "García\u{2011}López"];
        yield 'a dash between spaces' => ['García-López', "García \u{2013} López"];
        yield 'angle quotes' => ['Ana "la Roja" Pérez', 'Ana «la Roja» Pérez'];
        yield 'curly quotes' => ['Ana "la Roja" Pérez', 'Ana &ldquo;la Roja&rdquo; Pérez'];
        yield 'full width digits' => ['600 000 000', '６００ ０００ ０００'];
        yield 'commas' => ['600 000 000', '600,000,000'];
        yield 'low lines' => ['600 000 000', '600_000_000'];
        yield 'dashes' => ['600 000 000', "600\u{2013}000\u{2013}000"];
        yield 'no separators' => ['600 000 000', '600000000'];
        yield 'separators the datum has not' => ['600000000', '600 00 00 00'];
        yield 'an account' => ['ES91 2100 0418 4502 0005 1332', 'ES91-2100-0418-4502-0005-1332'];
        yield 'an identity number' => ['12345678Z', '12.345.678-Z'];
        yield 'a date' => ['15/01/1980', '15-01-1980'];
        yield 'an address' => ['Calle Mayor, 3', 'calle mayor 3'];
        yield 'a prefix with no plus' => ['+34 600 000 000', '34600000000'];
    }

    #[DataProvider('waysOfWritingIt')]
    public function test_it_is_found_however_it_is_written_and_only_that_goes(string $datum, string $written): void
    {
        $this->assertSame('<p>Antes [dato retirado] después 7</p>', $this->coverAll("<p>Antes {$written} después 7</p>", $datum));
    }

    /**
     * The same search looks everywhere: a phone gone from the text never stays in a link, nor the other way round.
     */
    #[DataProvider('waysOfWritingIt')]
    public function test_what_is_found_in_one_kind_of_place_is_found_in_the_others(string $datum, string $written): void
    {
        $written = str_replace('"', '&quot;', $written);
        $places = LegalDatumRedaction::find("<p>{$written} <a href=\"tel:{$written}\" title=\"x {$written}\">aquí</a><!-- {$written} --></p>", $datum);

        $this->assertEqualsCanonicalizing(
            [LegalDatumPlaceKind::Text, LegalDatumPlaceKind::Link, LegalDatumPlaceKind::Hint, LegalDatumPlaceKind::Comment],
            array_map(static fn (LegalDatumPlace $place): LegalDatumPlaceKind => $place->kind, $places),
        );
    }

    public function test_an_inline_tag_in_the_middle_stays_and_a_line_break_goes(): void
    {
        $this->assertSame('<p><strong>[dato retirado]</strong> y <strike></strike>.</p>', $this->coverAll('<p><strong>ana</strong>@x.es y <strike></strike>.</p>', 'ana@x.es'));
        $this->assertSame('<p>ver [dato retirado]<strike></strike>.</p>', $this->coverAll('<p>ver ana<strike>@</strike>x.es.</p>', 'ana@x.es'));
        $this->assertSame('<p>[dato retirado] hoy</p>', $this->coverAll('<p>María<br />Núñez hoy</p>', 'María Núñez'));
    }

    public function test_it_does_not_run_from_a_paragraph_or_a_cell_to_the_next(): void
    {
        $this->assertSame([], $this->whatGoes('<p>600 000</p><p>000</p><table><tr><td>600</td><td>000 000</td></tr></table>', '600 000 000'));
    }

    /**
     * What the rules of before took as a country prefix (A3): nothing but the datum is ever cut.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function numbersNextToIt(): iterable
    {
        yield 'the number of the street' => ['600 000 000', 'Calle Real, 4 · 600 000 000', 'Calle Real, 4 · [dato retirado]'];
        yield 'a street number like a prefix' => ['600 000 000', 'Calle Real, 34. 600 000 000', 'Calle Real, 34. [dato retirado]'];
        yield 'a register number' => ['600 000 000', 'Inscrita con el número 00123. 600 000 000', 'Inscrita con el número 00123. [dato retirado]'];
        yield 'a bank office' => ['600 000 000', 'Oficina 0049 / 600 000 000', 'Oficina 0049 / [dato retirado]'];
        yield 'an age' => ['600 000 000', 'Edad: +18<br>600 000 000', 'Edad: +18<br>[dato retirado]'];
        yield 'its own prefix, not typed' => ['600 000 000', '+34 600 000 000', '+34 [dato retirado]'];
        yield 'brackets, not typed' => ['600 000 000', '(+34 600 000 000)', '(+34 [dato retirado])'];
        yield 'its prefix, typed' => ['+34 600 000 000', 'Tel. 981 000 000 / +34600000000', 'Tel. 981 000 000 / [dato retirado]'];
        yield 'zeros instead of the plus' => ['0034 600 000 000', '0034-600-000-000, 5', '[dato retirado], 5'];
    }

    #[DataProvider('numbersNextToIt')]
    public function test_the_numbers_next_to_it_stay(string $datum, string $text, string $left): void
    {
        $this->assertSame("<p>{$left}</p>", $this->coverAll("<p>{$text}</p>", $datum));
    }

    /**
     * A piece of a longer number or word (A2, M2, M3): it is found, the person sees what is around it and decides.
     */
    public function test_a_piece_of_something_longer_is_shown_with_what_is_around_it(): void
    {
        foreach ([['600 000 000', 'Son ', '1.', '600.000.000', '', ' pesetas'], ['Ana', 'La ciud', '', 'ana', '', 'a'], ['12345678', 'ES12 3456 ', '', '1234 5678', '', ' 90']] as [$datum, $start, $before, $match, $after, $end]) {
            $places = LegalDatumRedaction::find("<p>{$start}{$before}{$match}{$after}{$end}</p>", $datum);

            $this->assertCount(1, $places);
            $this->assertSame([$start.$before, $match, $after.$end], [$places[0]->before, $places[0]->match, $places[0]->after]);
        }
    }

    public function test_a_link_shows_its_whole_address_which_is_what_goes(): void
    {
        $html = '<p>Escriba <a href="mailto:mariana@x.es" class="b">aquí</a></p>';
        [$place] = LegalDatumRedaction::find($html, 'ana@x.es');

        $this->assertSame(LegalDatumPlaceKind::Link, $place->kind);
        $this->assertSame('mailto:mariana@x.es', $place->match);
        $this->assertSame('<p>Escriba <a class="b">aquí</a></p>', LegalDatumRedaction::cover($html, [$place]));
    }

    public function test_a_link_says_its_text_and_a_very_long_address_is_shown_in_part_and_goes_whole(): void
    {
        $html = '<p><a href="https://x.es/'.str_repeat('a', 900).'/perez/'.str_repeat('b', 900).'">La <b>secretaría</b></a> <a href="/perez"><img src="a.png"></a></p>';
        [$long, $image] = LegalDatumRedaction::find($html, 'Pérez');

        $this->assertSame('La secretaría', $long->linkText);
        $this->assertSame('…'.str_repeat('a', 249).'/perez/'.str_repeat('b', 249).'…', $long->match);
        $this->assertNull($image->linkText);
        $this->assertSame('<p><a>La <b>secretaría</b></a> <a><img src="a.png"></a></p>', LegalDatumRedaction::cover($html, [$long, $image]));
    }

    public function test_what_a_browser_takes_for_a_comment_is_one(): void
    {
        $this->assertSame('<p>x<![CDATA[ a > b [dato retirado] ]]>y<!DOCTYPE [dato retirado]>z<!-- [dato retirado] --></p>', $this->coverAll('<p>x<![CDATA[ a > b Ana ]]>y<!DOCTYPE Ana>z<!-- Ana --></p>', 'Ana'));
        $this->assertSame([LegalDatumPlaceKind::Comment], array_map(static fn (LegalDatumPlace $place): LegalDatumPlaceKind => $place->kind, LegalDatumRedaction::find('<![CDATA[a > b Ana]]>', 'Ana')));
    }

    public function test_places_that_overlap_are_not_covered(): void
    {
        $html = '<p>Ana y Ana</p>';
        [$one] = LegalDatumRedaction::find($html, 'Ana');
        [$longer] = LegalDatumRedaction::find($html, 'Ana y');

        foreach ([[$one, $one], [$longer, $one]] as $places) {
            try {
                LegalDatumRedaction::cover($html, $places);
                $this->fail('It should refuse');
            } catch (LegalRedactionRefusedException $exception) {
                $this->assertSame(LegalRedactionRefusal::Changed, $exception->reason);
            }
        }
    }

    public function test_an_address_written_with_percents_is_found(): void
    {
        $this->assertSame('<p><a>a</a> <a>b</a></p>', $this->coverAll('<p><a href="https://x.es/?q=Mar%C3%ADa%20N%C3%BA%C3%B1ez">a</a> <a href="https://x.es/?a=1&amp;q=maria+nunez">b</a></p>', 'María Núñez'));
        $this->assertSame('<p><a>a</a></p>', $this->coverAll('<p><a href="https://x.es/%F1/ana%40x.es">a</a></p>', 'ana@x.es'));
    }

    public function test_one_place_is_covered_and_the_others_stay_as_they_were(): void
    {
        $html = '<p>Ana &amp; la ciudad&aacute;na <a href="/ana" title=\'Ana\'>Ana</a><!-- Ana --></p>';
        $places = LegalDatumRedaction::find($html, 'Ana');

        $this->assertCount(6, $places);
        $this->assertSame('<p>[dato retirado] &amp; la ciudad&aacute;na <a href="/ana" title=\'Ana\'>Ana</a><!-- Ana --></p>', LegalDatumRedaction::cover($html, [$places[0]]));
        $this->assertSame('<p>Ana &amp; la ciudad&aacute;na <a href="/ana" title=\'[dato retirado]\'>Ana</a><!-- [dato retirado] --></p>', LegalDatumRedaction::cover($html, [$places[5], $places[3]]));
    }

    public function test_a_text_that_goes_through_a_link_that_says_it_too_can_be_covered_with_it(): void
    {
        $this->assertSame('<p>[dato retirado]<a></a></p>', $this->coverAll('<p>ana<a href="mailto:ana@x.es">@x.es</a></p>', 'ana@x.es'));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unsafePlaces(): iterable
    {
        yield 'an image address' => ['<p><img src="https://x.es/ana.png" alt=""></p>'];
        yield 'a data attribute' => ['<p data-x="ana">x</p>'];
        yield 'a script' => ['<script>let a = "ana";</script>'];
        yield 'a style' => ['<style>.ana { color: red }</style>'];
        yield 'a label' => ['<p>{{ana}}</p>'];
        yield 'a label in a link' => ['<p><a href="mailto:{{ana}}">x</a></p>'];
        yield 'an image written in the text itself' => ['<p><img src="data:image/png;base64,'.str_repeat('QUJD', 50000).'/ana/'.str_repeat('QUJD', 50000).'"></p>'];
        yield 'a title with no quotes' => ['<p title=ana>x</p>'];
    }

    #[DataProvider('unsafePlaces')]
    public function test_where_covering_would_break_the_text_it_is_shown_and_cannot_be_covered(string $html): void
    {
        $places = LegalDatumRedaction::find($html, 'Ana');

        $this->assertCount(1, $places);
        $this->assertSame(LegalDatumPlaceKind::Unsafe, $places[0]->kind);
        // Only the datum and what is around it: the address may be a whole image
        $this->assertSame('ana', $places[0]->match);
        $this->assertLessThanOrEqual(LegalDatumRedaction::CONTEXT, max(mb_strlen($places[0]->before), mb_strlen($places[0]->after)));
        $this->expectException(LegalRedactionRefusedException::class);
        LegalDatumRedaction::cover($html, $places);
    }

    public function test_the_mark_of_something_covered_before_is_never_the_datum(): void
    {
        $this->assertSame(['dato'], $this->whatGoes('<p>[dato retirado] y un dato</p>', 'dato'));
    }

    public function test_a_datum_too_short_too_long_or_with_nothing_to_look_for_is_refused(): void
    {
        foreach ([['ab', LegalRedactionRefusal::TooShort], ['  a  ', LegalRedactionRefusal::TooShort], ['·-·-·', LegalRedactionRefusal::TooShort], ["\xFF\xFE\xFD\xFC", LegalRedactionRefusal::TooShort], [str_repeat('a', 201), LegalRedactionRefusal::TooLong]] as [$datum, $reason]) {
            try {
                LegalDatumRedaction::find('<p>x</p>', $datum);
                $this->fail('It should refuse');
            } catch (LegalRedactionRefusedException $exception) {
                $this->assertSame($reason, $exception->reason);
            }
        }
    }

    public function test_what_was_typed_is_never_a_pattern(): void
    {
        $this->assertSame([], $this->whatGoes('<p>anab</p>', 'a.*b'));
        $this->assertSame(['a.*b'], $this->whatGoes('<p>x a.*b</p>', 'a.*b'));
        $this->assertSame(['a/b)'], $this->whatGoes('<p>(a/b)</p>', 'a/b)'));
        // At the ends, a dash is a dash: the space next to the datum stays
        $this->assertSame(['600 001', '600 001–'], $this->whatGoes('<p>al 600 001 y 600 001– x</p>', '600 001-'));
        $this->assertSame([], $this->whatGoes('<p>a Ana x</p>', '-Ana'));
    }

    public function test_a_place_of_both_texts_is_one_site_also_with_its_labels_filled_in(): void
    {
        $sites = LegalDatumSite::of(
            '<p>Escriba a Ana</p><p>{{nombre}}: Ana, {{email}}</p>',
            '<p>Escriba a Ana</p><p>Club: Ana, ana@x.es</p>',
            'Ana',
        );

        $this->assertCount(3, $sites);
        $this->assertSame(['Escriba a ', '{{nombre}}: ', null], array_map(static fn (LegalDatumSite $site): ?string => $site->written?->before, $sites));
        $this->assertSame(['Escriba a ', 'Club: ', 'Club: Ana, '], array_map(static fn (LegalDatumSite $site): ?string => $site->shown?->before, $sites));
    }

    public function test_a_place_only_one_of_the_texts_has_is_a_site_apart(): void
    {
        $sites = LegalDatumSite::of('<p>Hola</p><!-- Ana --><p>De {{nombre}}</p>', '<p>Hola</p><p>De Ana</p>', 'Ana');

        $this->assertCount(2, $sites);
        $this->assertNull($sites[0]->written);
        $this->assertNull($sites[1]->shown);
        $this->assertSame(LegalDatumPlaceKind::Comment, $sites[1]->place()->kind);

        // Not the same paragraph with its labels filled in: another one
        $this->assertCount(2, LegalDatumSite::of('<p>{{nombre}}: Ana viene</p>', '<p>Club: Ana se va</p>', 'Ana'));
        $this->assertCount(2, LegalDatumSite::of('<p>De {{nombre}}: Ana</p>', '<p>Con Club: Ana</p>', 'Ana'));
        // The same words in another kind of place, or written another way
        $this->assertCount(2, LegalDatumSite::of('<p>Ana</p>', '<p><img alt="Ana"></p>', 'Ana'));
        $this->assertCount(2, LegalDatumSite::of('<p>{{nombre}}: Ana</p>', '<p><img alt="Club: Ana"></p>', 'Ana'));
        $this->assertCount(2, LegalDatumSite::of('<p>{{nombre}}: Ana</p>', '<p>Club: ANA</p>', 'Ana'));
    }

    /** One that may be this one or that one is never paired: covering it could change what was not shown */
    public function test_a_place_that_may_be_two_is_shown_apart(): void
    {
        $this->assertCount(3, LegalDatumSite::of('<p>{{nombre}} Ana</p>', '<p>Club Ana</p><p>Socios Ana</p>', 'Ana'));
        $this->assertCount(3, LegalDatumSite::of('<p>{{nombre}} Ana</p><p>{{direccion}} Ana</p>', '<p>Club Ana</p>', 'Ana'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<array{0: ?string, 1: ?string}>}>
     */
    public static function paragraphsAlikeButForTheirLabels(): iterable
    {
        yield 'the same twice' => ['<p>{{nombre}}, atención de Ana</p><p>{{nombre}}, atención de Ana</p>', '<p>Club, atención de Ana</p><p>Club, atención de Ana</p>', [['{{nombre}}, atención de ', 'Club, atención de '], ['{{nombre}}, atención de ', 'Club, atención de ']]];
        yield 'another label' => ['<p>{{nombre}}, secretaría: Ana</p><p>{{direccion}}, secretaría: Ana</p>', '<p>Club, secretaría: Ana</p><p>Calle, secretaría: Ana</p>', [['{{nombre}}, secretaría: ', 'Club, secretaría: '], ['{{direccion}}, secretaría: ', 'Calle, secretaría: ']]];
        yield 'one of them is only the second' => ['<p>{{nombre}} Ana</p><p>Calle {{direccion}} Ana</p>', '<p>Club Ana</p><p>Calle Mayor Ana</p>', [['{{nombre}} ', 'Club '], ['Calle {{direccion}} ', 'Calle Mayor ']]];
        yield 'the order does not fit' => ['<p>Calle {{direccion}} Ana</p><p>{{nombre}} Ana</p>', '<p>Club Ana</p><p>Calle Mayor Ana</p>', [[null, 'Club '], [null, 'Calle Mayor '], ['Calle {{direccion}} ', null], ['{{nombre}} ', null]]];
        yield 'one is missing' => ['<p>{{nombre}}: Ana</p><p>{{direccion}}: Ana</p>', '<p>Club: Ana</p>', [[null, 'Club: '], ['{{nombre}}: ', null], ['{{direccion}}: ', null]]];
        yield 'a doubt does not spoil the others' => ['<p>{{nombre}}: Ana</p><p>{{direccion}}: Ana</p><p>Tel. {{telefono}} Ana</p>', '<p>Club: Ana</p><p>Tel. 5 Ana</p>', [[null, 'Club: '], ['Tel. {{telefono}} ', 'Tel. 5 '], ['{{nombre}}: ', null], ['{{direccion}}: ', null]]];
    }

    /**
     * @param  list<array{0: ?string, 1: ?string}>  $expected
     */
    #[DataProvider('paragraphsAlikeButForTheirLabels')]
    public function test_paragraphs_alike_but_for_their_labels_are_paired_in_order_or_not_at_all(string $written, string $shown, array $expected): void
    {
        $this->assertSame($expected, array_map(static fn (LegalDatumSite $site): array => [$site->written?->before, $site->shown?->before], LegalDatumSite::of($written, $shown, 'Ana')));
    }

    /** A datum that ends in a dash never takes what closes a comment */
    public function test_what_opens_and_closes_a_comment_is_never_touched(): void
    {
        foreach (['<!--600 001-->', '<!--600 001 >', '<![CDATA[600 001]]>', '<!600 001>'] as $comment) {
            foreach (['600 001-', '-600 001', '600 001]', '[600 001', '!600 001'] as $datum) {
                $this->assertContains($this->coverAll("<p>a{$comment}b</p>", $datum), ['<p>a'.str_replace('600 001', '[dato retirado]', $comment).'b</p>', "<p>a{$comment}b</p>"], $datum);
            }

            $this->assertCount(1, LegalDatumRedaction::find("<p>a{$comment}b</p>", '600 001-'));
        }

        $this->assertSame([], LegalDatumRedaction::find('<p>a<!-->b</p>', 'Ana'));
    }

    public function test_the_text_of_a_link_ends_where_the_link_does_and_only_links_have_one(): void
    {
        [$link] = LegalDatumRedaction::find('<p><a href="/ana">La <abbr>SEC</abbr> hoy</a >x</p>', 'Ana');
        $this->assertSame('La SEC hoy', $link->linkText);

        [$quote] = LegalDatumRedaction::find('<blockquote cite="/ana">Cita</blockquote><p><a href="/x">otro</a></p>', 'Ana');
        $this->assertSame([LegalDatumPlaceKind::Link, null], [$quote->kind, $quote->linkText]);
    }

    /** However many times an address says it, one place is made, and a label in any of them counts */
    public function test_an_address_that_says_it_many_times_is_one_place(): void
    {
        $started = memory_get_usage();
        memory_reset_peak_usage();
        $places = LegalDatumRedaction::find('<p><img src="data:image/png;base64,'.str_repeat('ana/', 200000).'"></p>', 'Ana');

        $this->assertCount(1, $places);
        $this->assertLessThan(40_000_000, memory_get_peak_usage() - $started);

        [$labelled] = LegalDatumRedaction::find('<p><a href="/ana/{{ana}}">x</a></p>', 'Ana');
        $this->assertSame(LegalDatumPlaceKind::Unsafe, $labelled->kind);
    }

    public function test_a_link_whose_text_is_filled_in_is_one_site(): void
    {
        $sites = LegalDatumSite::of('<p><a href="mailto:ana@x.es">{{nombre}}</a></p>', '<p><a href="mailto:ana@x.es" rel="noopener">Club</a></p>', 'ana@x.es');

        $this->assertCount(1, $sites);
        $this->assertSame('Club', $sites[0]->place()->linkText);
        $this->assertCount(2, LegalDatumSite::of('<p><a href="mailto:ana@x.es">{{nombre}} uno</a></p>', '<p><a href="mailto:ana@x.es">Club dos</a></p>', 'ana@x.es'));
    }

    /**
     * Any text and any choice: what is not chosen stays the same, character by character, and what goes is what was shown.
     */
    public function test_with_texts_at_random_only_the_chosen_places_change(): void
    {
        mt_srand(20261227);
        $forms = ['600 123 456', '600123456', '+34 600-123-456', '6<b>00</b> 123 456', '600&nbsp;123&#32;456', "600\u{2013}123<br>456", '1.600.123.456', '<a href="tel:600123456">llame</a>', '<i title="al 600 123 456">x</i>', '<!-- 600.123.456 -->'];
        $others = ['Texto', 'C/ Real, 4', '&amp;', 'más &lt;b&gt;', 'ñandú', '😀', '{{nombre}}', '981 222 333', '<br>', '</p><p>', ' · ', "\n", 'ES00 6001 2345', '[dato retirado]', 'e&#769;', 'straße', '<img src="a.png" alt="foto">', '&copy2', '<', '&'];

        for ($round = 0; $round < 1500; $round++) {
            $html = '<p>';

            for ($part = mt_rand(3, 14); $part > 0; $part--) {
                $html .= (mt_rand(0, 2) === 0 ? $forms[array_rand($forms)] : $others[array_rand($others)]).[' ', ', ', '', '; '][mt_rand(0, 3)];
            }

            $html .= '</p>';
            $places = LegalDatumRedaction::find($html, '600 123 456');
            $chosen = array_values(array_filter($places, static fn (LegalDatumPlace $place): bool => $place->kind->canBeCovered() && mt_rand(0, 1) === 1));
            $covered = LegalDatumRedaction::cover($html, $chosen);

            // Rebuilt apart, from the end to the start, with nothing but the places
            $expected = $html;

            foreach (array_reverse($chosen) as $place) {
                $piece = substr($html, $place->from, $place->to - $place->from);
                $tags = $place->kind === LegalDatumPlaceKind::Text ? implode('', array_filter(preg_match_all('/<[^<>]+>/', $piece, $found) > 0 ? $found[0] : [], static fn (string $tag): bool => $tag !== '<br>')) : '';
                $expected = substr($expected, 0, $place->from).($place->kind === LegalDatumPlaceKind::Link ? '' : '[dato retirado]'.$tags).substr($expected, $place->to);
                $this->assertSame('600123456', substr((string) preg_replace('/\D/', '', $place->match), -9), $html);
            }

            $this->assertSame($expected, $covered);
            $this->assertCount(count($places) - count($chosen), LegalDatumRedaction::find($covered, '600 123 456'), $html);
        }
    }
}
