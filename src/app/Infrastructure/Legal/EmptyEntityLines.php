<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

/**
 * Takes out of a legal text the lines that only give a datum of the association nobody filled in
 * (core#1307): «Teléfono: {{telefono}}» would be published as «Teléfono:» and nothing else.
 *
 * These texts are the association's and hold data the law makes it publish, so what people wrote by hand is
 * never lost. A line (a paragraph, a list item, a table row or what goes between two line breaks) goes whole
 * only when all that is left of it is a label of LABELS, or nothing. Otherwise the line stays, and only the
 * empty datum goes from it, with its separator and its own label («Correo: hola@example.org, teléfono:
 * {{telefono}}»). A datum in the middle of a sentence is left as written.
 *
 * It works on the text before the labels are filled in and before it is sanitized.
 *
 * @internal
 */
final class EmptyEntityLines
{
    /**
     * What names a datum: the labels of every version of the templates and the usual short forms. A closed
     * list on purpose: a label that is not here keeps its line, which is better than losing somebody's words.
     * The longer ones go first, so «CIF/NIF» is never read as «CIF».
     *
     * @var list<string>
     */
    private const array LABELS = [
        'titular', 'nombre',
        'cif/nif', 'nif/cif', 'cif', 'nif',
        'domicilio social', 'domicilio', 'dirección postal', 'dirección',
        'correo electrónico', 'correo', 'e-mail', 'email',
        'teléfono de contacto', 'teléfono', 'tlf.', 'tlf', 'tel.', 'tel', 'tfno.', 'tfno', 'móvil',
        'datos registrales', 'número de registro', 'registro',
        'datos de contacto', 'contacto',
        'dominio', 'sitio web', 'página web', 'web',
    ];

    /** The labels that name everything on their line, not only the datum next to them */
    private const array LINE_LABELS = ['datos de contacto', 'contacto'];

    /** What people see without being text: a line or a row that holds it never goes */
    private const string MEDIA = '(?:img|picture|svg|iframe|video|audio|object|embed|hr)\b';

    /** Format around the words, never what MEDIA names */
    private const string TAGS = '(?:<\/?(?!'.self::MEDIA.')[a-z][^>]*>|\s|&nbsp;)*';

    private const string SPACE = '(?:\s|&nbsp;)';

    /** A paragraph, item or division that holds no other block */
    private const string INNER_BLOCK = '/<(p|li|div)\b[^>]*>((?:(?!<\/?(?:p|li|div|ul|ol|table|h[1-6]|blockquote)\b).)*)<\/\1>/is';

    private const string ROW = '/<tr\b[^>]*>(?:(?!<tr\b).)*?<\/tr>/is';

    /** Stands for a block that went, until the blocks that only held it go too */
    private const string GONE = "\0";

    /**
     * @param  list<string>  $empty  the tokens with no value, as written: `{{telefono}}`
     */
    public function remove(string $html, array $empty): string
    {
        $empty = array_values(array_filter($empty, static fn (string $token): bool => str_contains($html, $token)));

        if ($empty === []) {
            return $html;
        }

        $result = preg_replace_callback(self::ROW, fn (array $match): string => $this->isEmptyRow($match[0], $empty) ? '' : $match[0], $html) ?? $html;
        $result = preg_replace_callback(self::INNER_BLOCK, fn (array $match): string => $this->block($match[0], $match[2], $empty), $result) ?? $result;

        do {
            $result = preg_replace('/<(li|div|ul|ol)\b[^>]*>\s*'.self::GONE.'[\s'.self::GONE.']*<\/\1>/i', self::GONE, $result, -1, $count) ?? $result;
        } while ($count > 0);

        return str_replace(self::GONE, '', $result);
    }

    /**
     * Only a row that is a label and empty data, or empty data alone: any other cell keeps it.
     *
     * @param  list<string>  $empty
     */
    private function isEmptyRow(string $row, array $empty): bool
    {
        if ($this->hasMedia($row) || preg_match_all('/<t[dh]\b[^>]*>(.*?)<\/t[dh]>/is', $row, $cells) < 2) {
            return false;
        }

        $texts = array_map($this->text(...), $cells[1]);
        $isEmpty = static fn (string $cell): bool => in_array($cell, $empty, true);

        return array_all(array_slice($texts, 1), $isEmpty) && ($isEmpty($texts[0]) || $this->isLabel($texts[0]));
    }

    /**
     * @param  list<string>  $empty
     */
    private function block(string $block, string $content, array $empty): string
    {
        // Odd entries are the line breaks that come before the next line
        $parts = preg_split('/(<br\s*\/?>\s*)/i', $content, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return $block;
        }

        $lines = [];
        $pending = '';
        $changed = false;

        foreach ($parts as $index => $line) {
            if ($index % 2 === 1) {
                continue;
            }

            $kept = $this->line($line, $empty);
            $changed = $changed || $kept !== $line;

            if ($kept !== null) {
                $lines[] = ($lines === [] ? '' : $parts[$index - 1]).$pending.$kept;
                $pending = '';

                continue;
            }

            // Tags opened or closed in the line that goes belong to the ones that stay
            $tags = $this->unbalancedTags($line);

            if ($lines === []) {
                $pending .= $tags;
            } else {
                $lines[count($lines) - 1] .= $tags;
            }
        }

        if (! $changed) {
            return $block;
        }

        return $lines === [] ? self::GONE : str_replace($content, implode('', $lines), $block);
    }

    /**
     * The line without its empty data, or null when only a label is left of it.
     *
     * @param  list<string>  $empty
     */
    private function line(string $line, array $empty): ?string
    {
        $inLine = array_filter($empty, static fn (string $token): bool => str_contains($line, $token));

        if ($inLine === []) {
            return $line;
        }

        foreach ($inLine as $token) {
            $line = $this->withoutDatum($line, $token);
        }

        if (! $this->isLabel($this->text(str_replace($empty, '', $line)))) {
            return $line;
        }

        if (! $this->hasMedia($line)) {
            return null;
        }

        // The image stays without the label of a datum that is not there
        foreach ($inLine as $token) {
            $line = $this->cut($line, '/()('.$this->labelPattern(self::LABELS).'?'.preg_quote($token, '/').'\.?)/iu');
        }

        return $line;
    }

    /**
     * Takes a datum out of a list of data, with its separator and its own label: after a separator when the
     * datum ends there, and at the start of the line with the separator that follows.
     */
    private function withoutDatum(string $line, string $token): string
    {
        $label = $this->labelPattern(self::LABELS);
        $lineLabel = $this->labelPattern(self::LINE_LABELS);
        $datum = preg_quote($token, '/');
        $comma = ','.self::SPACE.'*';
        // A bar or a dash separates only with spaces around, or a bar between two data: «CIF/NIF» is one word
        $mark = '(?:'.self::SPACE.'*[|·]'.self::SPACE.'*|'.self::SPACE.'+[\/–—-]'.self::SPACE.'+|(?<=\}\})\/)';
        $and = self::SPACE.'+[yo]'.self::SPACE.'+';
        $next = self::TAGS.'(?:'.$label.'|\{\{)';
        $end = '(?='.self::TAGS.'(?:$|[|·,.]|[\/–—-]'.self::SPACE.'|\/\{\{|[yo]'.self::SPACE.'+'.$next.'))';
        $separator = self::TAGS.'(?:'.$mark.'|'.$comma.')';

        // «…, teléfono: {{telefono}}»
        $line = $this->cut($line, '/()((?:'.$mark.'|'.$comma.'|'.$and.')'.self::TAGS.$label.'?'.$datum.'(?:<\/(?!'.self::MEDIA.')[a-z][^>]*>)*)'.$end.'/iu');
        // «Contacto: {{telefono}} | hola@example.org»: the label names what is left too, unless that has its own
        $line = $this->cut($line, '/^('.self::TAGS.$lineLabel.')('.$datum.$separator.')(?!'.self::TAGS.$label.')/iu');
        // «Teléfono: {{telefono}} | hola@example.org»: this one would call it a telephone
        $line = $this->cut($line, '/^()('.self::TAGS.$label.$datum.$separator.')/iu');

        // «{{telefono}} | …», and before a comma only in a list of data, never at the start of a sentence
        return $this->cut($line, '/^()('.self::TAGS.$datum.self::TAGS.'(?:'.$mark.'|'.$comma.'(?='.$next.')))/iu');
    }

    /**
     * @param  list<string>  $labels
     */
    private function labelPattern(array $labels): string
    {
        $names = implode('|', array_map(static fn (string $label): string => preg_quote($label, '/'), $labels));

        return '(?:(?:'.$names.')'.self::TAGS.':?'.self::TAGS.')';
    }

    private function hasMedia(string $html): bool
    {
        return preg_match('/<'.self::MEDIA.'/i', $html) === 1;
    }

    /**
     * Drops the second group of the pattern, but the tags it opens or closes for the rest of the line.
     */
    private function cut(string $line, string $pattern): string
    {
        return preg_replace_callback($pattern, fn (array $match): string => $match[1].$this->unbalancedTags($match[2]), $line) ?? $line;
    }

    /**
     * Nothing at all, or a label of LABELS, whatever its capitals and what is around it.
     */
    private function isLabel(string $text): bool
    {
        $label = mb_strtolower((string) preg_replace('/^[\s:.,|\/·–—-]+|[\s:.,|\/·–—-]+$/u', '', $text));

        return $label === '' || in_array($label, self::LABELS, true);
    }

    private function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(['&nbsp;', "\u{00A0}"], ' ', strip_tags($html))));
    }

    private function unbalancedTags(string $line): string
    {
        preg_match_all('/<\/?([a-z][a-z0-9]*)\b[^>]*>/i', $line, $tags, PREG_SET_ORDER);
        $open = [];
        $left = [];

        foreach ($tags as $position => $tag) {
            if (! str_starts_with($tag[0], '</')) {
                $open[$position] = strtolower($tag[1]);
                $left[$position] = $tag[0];

                continue;
            }

            $opener = array_search(strtolower($tag[1]), array_reverse($open, true), true);

            if ($opener === false) {
                $left[$position] = $tag[0];
            } else {
                unset($open[$opener], $left[$opener]);
            }
        }

        return implode('', $left);
    }
}
