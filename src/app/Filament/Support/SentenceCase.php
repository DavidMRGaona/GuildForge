<?php

declare(strict_types=1);

namespace App\Filament\Support;

/**
 * Spanish sentence case for a label placed in the middle of a sentence («El campo título es obligatorio»,
 * «Borrar elementos de menú seleccionados»): the first capital goes, unless the label starts with an
 * acronym, which keeps its capitals («El campo URL externa…», never «uRL externa», core#1034).
 */
final class SentenceCase
{
    public static function lowerFirst(string $label): string
    {
        if (self::startsWithAcronym($label)) {
            return $label;
        }

        return mb_lcfirst($label);
    }

    /**
     * Two capitals in a row open an acronym (URL, ID, NIF); one capital followed by anything else is a word.
     */
    private static function startsWithAcronym(string $label): bool
    {
        return preg_match('/^\p{Lu}\p{Lu}/u', $label) === 1;
    }
}
