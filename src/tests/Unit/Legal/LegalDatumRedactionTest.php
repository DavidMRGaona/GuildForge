<?php

declare(strict_types=1);

namespace Tests\Unit\Legal;

use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Domain\Legal\Text\LegalDatumRedaction;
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

    private function assertRefused(LegalRedactionRefusal $reason, string $html, string $datum): void
    {
        try {
            LegalDatumRedaction::cover($html, $datum);
            $this->fail('It should refuse');
        } catch (LegalRedactionRefusedException $exception) {
            $this->assertSame($reason, $exception->reason);
        }
    }
}
