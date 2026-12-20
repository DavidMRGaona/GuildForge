<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Content;

use App\Application\Content\Services\RichTextSanitizerInterface;
use App\Application\Mail\Content\DTOs\MailContentBlock;
use App\Domain\Content\Enums\EditorImageOrigin;
use App\Domain\Mail\Content\ValueObjects\MailPlaceholderName;

/**
 * Turns what the panel stored into what a mail carries (core#1005). The block's merge tags become
 * markers, the HTML is sanitized as any editor text (only images of the mail folder stay), and the
 * markers are replaced by escaped values; the result is one line, so the mail's Markdown keeps it as
 * one HTML block, plus its plain text. Values are always text: never HTML, never Markdown.
 */
final readonly class MailContentRenderer
{
    private const string MERGE_TAG = '~<span\b[^>]*\bdata-type="mergeTag"[^>]*>.*?</span>~is';

    private const string MERGE_TAG_ID = '/\bdata-id="([a-z][a-z0-9_]*)"/';

    public function __construct(
        private RichTextSanitizerInterface $sanitizer,
    ) {}

    /**
     * @param  array<string, string|null>  $values
     */
    public function block(string $html, array $values): MailContentBlock
    {
        $html = (string) preg_replace_callback(self::MERGE_TAG, static function (array $tag): string {
            return preg_match(self::MERGE_TAG_ID, $tag[0], $id) === 1 ? '{{'.$id[1].'}}' : '';
        }, $html);

        $clean = $this->sanitizer->sanitize($html, EditorImageOrigin::Mail);
        $clean = (string) preg_replace_callback(
            MailPlaceholderName::MARKER,
            static fn (array $marker): string => e(self::value($values, $marker[1])),
            $clean,
        );

        // Images uploaded to a local disk have a path: a mail needs an absolute address
        $clean = (string) preg_replace_callback('~(<img\b[^>]*\bsrc=")(/[^/"][^"]*)"~i', static fn (array $src): string => $src[1].url($src[2]).'"', $clean);
        $clean = trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $clean));
        $text = self::toText($clean);

        if ($text === '' && ! str_contains($clean, '<img')) {
            return new MailContentBlock('', '');
        }

        return new MailContentBlock('<div class="mail-content">'.$clean.'</div>', $text);
    }

    /**
     * A plain text with its markers replaced, as one or more paragraphs.
     *
     * @param  array<string, string|null>  $values
     */
    public function paragraph(string $template, array $values): MailContentBlock
    {
        $text = trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace(["\r\n", "\r"], "\n", $this->text($template, $values, multiline: true))));

        if ($text === '') {
            return new MailContentBlock('', '');
        }

        $html = '<p>'.implode('<br>', array_map(static fn (string $line): string => e($line), explode("\n", $text))).'</p>';

        return new MailContentBlock($html, $text);
    }

    /**
     * A single line of plain text (a subject, a button label) with its markers replaced.
     *
     * @param  array<string, string|null>  $values
     */
    public function line(string $template, array $values): string
    {
        return $this->text($template, $values, multiline: false);
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function text(string $template, array $values, bool $multiline): string
    {
        $text = (string) preg_replace_callback(
            MailPlaceholderName::MARKER,
            static fn (array $marker): string => self::value($values, $marker[1]),
            $template,
        );

        if ($multiline) {
            return $text;
        }

        $text = (string) preg_replace('/\p{C}+/u', ' ', $text);

        return trim((string) preg_replace('/ {2,}/', ' ', $text));
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private static function value(array $values, string $name): string
    {
        $value = $values[$name] ?? null;

        return is_string($value) ? $value : '';
    }

    /** The plain text of clean HTML: one line per paragraph or item, links as «text (address)» */
    private static function toText(string $html): string
    {
        $text = (string) preg_replace_callback('~<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)</a>~is', static function (array $link): string {
            $href = html_entity_decode($link[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $label = trim(strip_tags($link[2]));

            return $label === '' || html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8') === $href
                ? e($href)
                : $link[2].' ('.e($href).')';
        }, $html);

        $text = (string) preg_replace('~<br\s*/?>~i', "\n", $text);
        $text = (string) preg_replace('~<li\b[^>]*>~i', "\n- ", $text);
        $text = (string) preg_replace('~</(p|li|h[1-6]|blockquote|pre|tr|ul|ol|table|div)>~i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(static fn (string $line): string => trim((string) preg_replace('/[ \t]+/', ' ', $line)), explode("\n", $text));

        return implode("\n", array_values(array_filter($lines, static fn (string $line): bool => $line !== '')));
    }
}
