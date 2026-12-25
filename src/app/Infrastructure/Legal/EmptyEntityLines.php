<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

/**
 * Takes out of a legal text the lines that only give a datum of the association nobody filled in
 * (core#1307): «Teléfono: {{telefono}}» would be published as «Teléfono:» and nothing else.
 *
 * A line is what people see as one: a paragraph, a list item, a table row or what goes between two line
 * breaks. It goes whole when it is a short label and its data, all of them empty. With several data on
 * the line («{{email}} | {{telefono}}») only the empty ones go, each with its separator. A sentence is
 * never touched, whatever it holds: taking words out of it would say something else.
 *
 * It works on the text before the labels are filled in and before it is sanitized.
 *
 * @internal
 */
final class EmptyEntityLines
{
    private const string TOKEN = '\{\{[a-z_]+\}\}';

    private const string SPACE = '(?:\s|&nbsp;)*';

    private const string SEPARATOR = '(?:\s*[|,\/·–—-]\s*|\s+[yo]\s+)';

    /** The label may hold a full stop («Tel.») but never the start of another sentence */
    private const string DATA_LINE = '/^(?:(?!\.\s+\p{Lu})[^{}]){0,60}?'.self::TOKEN.'(?:'.self::SEPARATOR.self::TOKEN.')*\s*\.?$/u';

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
     * @param  list<string>  $empty
     */
    private function isEmptyRow(string $row, array $empty): bool
    {
        if (preg_match_all('/<t[dh]\b[^>]*>(.*?)<\/t[dh]>/is', $row, $cells) < 2) {
            return false;
        }

        $data = array_slice(array_map($this->text(...), $cells[1]), 1);

        return array_all($data, static fn (string $cell): bool => in_array($cell, $empty, true));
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
     * The line without its empty data, or null when nothing of it is left to say.
     *
     * @param  list<string>  $empty
     */
    private function line(string $line, array $empty): ?string
    {
        $text = $this->text($line);
        preg_match_all('/'.self::TOKEN.'/', $text, $tokens);
        $missing = array_values(array_intersect($empty, $tokens[0]));

        if ($missing === [] || preg_match(self::DATA_LINE, $text) !== 1) {
            return $line;
        }

        if (array_diff($tokens[0], $empty) === []) {
            return null;
        }

        foreach ($missing as $token) {
            $datum = '(?:<[a-z][^>]*>)*'.preg_quote($token, '/').'(?:<\/[^>]+>)*';
            $separator = '(?:'.self::SPACE.'[|,\/·–—-]'.self::SPACE.'|(?:\s|&nbsp;)+[yo](?:\s|&nbsp;)+)';

            $line = preg_replace('/'.$separator.$datum.'/u', '', $line, -1, $count) ?? $line;

            // The first of the line has its separator after it
            if ($count === 0) {
                $line = preg_replace('/'.$datum.$separator.'/u', '', $line) ?? $line;
            }
        }

        return $line;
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
