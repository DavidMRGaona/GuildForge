<?php

declare(strict_types=1);

namespace Tests\Unit\Filament\Support;

use App\Filament\Support\SentenceCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A label in the middle of a sentence loses its capital, unless it starts with an acronym (core#1034).
 */
final class SentenceCaseTest extends TestCase
{
    #[DataProvider('labels')]
    public function test_a_label_in_the_middle_of_a_sentence(string $label, string $expected): void
    {
        $this->assertSame($expected, SentenceCase::lowerFirst($label));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function labels(): iterable
    {
        yield 'a word' => ['Título', 'título'];
        yield 'several words' => ['Elementos de menú', 'elementos de menú'];
        yield 'an accented capital' => ['Ítem del inventario', 'ítem del inventario'];
        yield 'a one-letter word' => ['A qué hora', 'a qué hora'];
        yield 'a hyphenated word' => ['E-mail de contacto', 'e-mail de contacto'];
        yield 'an acronym and words' => ['URL externa', 'URL externa'];
        yield 'a two-letter acronym' => ['ID del chat', 'ID del chat'];
        yield 'an acronym and an English word' => ['API key', 'API key'];
        yield 'an acronym alone' => ['GTM', 'GTM'];
        yield 'acronyms joined by a slash' => ['NIF/CIF', 'NIF/CIF'];
        yield 'an acronym with an accented capital' => ['ÍNDICE general', 'ÍNDICE general'];
        yield 'already in lower case' => ['iCal', 'iCal'];
        yield 'one capital letter' => ['X', 'x'];
        yield 'nothing' => ['', ''];
    }
}
