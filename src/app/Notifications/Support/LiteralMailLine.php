<?php

declare(strict_types=1);

namespace App\Notifications\Support;

use Closure;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Notifications\Messages\MailMessage;
use JsonSerializable;
use Stringable;

/**
 * A fixed mail line holding values people wrote: names, titles, places, reasons, notes (core#1014).
 * The line itself is the mail's own Markdown; the values are text. In the HTML part they are escaped
 * with EscapesMarkdown, so they never open a link, an image or emphasis; in the plain text part, which
 * Laravel writes from the same Markdown without converting it, they show as written, with no
 * backslashes. When escaping changes nothing the line is a plain string, so the mail is the same,
 * byte for byte, as one written with the values as they are.
 *
 * Read as a string, or as JSON in MailMessage::toArray(), it is its Markdown: the line written with
 * EscapesMarkdown, as it read before.
 */
final readonly class LiteralMailLine implements Htmlable, JsonSerializable, Stringable
{
    private function __construct(
        private string $markdown,
        private string $text,
    ) {}

    /**
     * «**Label:** value», a data line. The label and what follows the value are the mail's own text.
     */
    public static function labelled(string $label, string $value, string $after = ''): string|self
    {
        return self::of(static fn (Closure $literal): string => '**'.$label.':** '.$literal($value).$after);
    }

    /**
     * A translated line whose replacements were all written by people.
     *
     * @param  array<string, string|int|float>  $values
     */
    public static function translated(string $key, array $values): string|self
    {
        return self::of(static fn (Closure $literal): string => (string) __($key, array_map($literal, $values)));
    }

    /**
     * The greeting, a translation whose replacements were written by people (the account's name).
     *
     * @param  array<string, string|int|float>  $values
     */
    public static function greeting(MailMessage $mail, string $key, array $values): MailMessage
    {
        // A greeting is a heading: a line break in a value would end it
        $line = self::pair(static fn (Closure $literal): string => (string) __($key, array_map(
            static fn (string|int|float $value): string => $literal(self::collapse((string) $value)),
            $values,
        )));

        // SimpleMessage::greeting() documents a string, yet the template prints it with {{ }}, which
        // takes an Htmlable as it takes the lines; the one place in the platform that passes one.
        return $mail->greeting($line); // @phpstan-ignore argument.type
    }

    /**
     * Any other line (a choice of plural, a link of the site's own): $line writes it, passing each
     * value a person wrote through the closure it gets. It runs twice, once per part.
     *
     * @param  Closure(Closure(string|int|float): string): string  $line
     */
    public static function of(Closure $line): string|self
    {
        $pair = self::pair($line);

        // As MailMessage::line() leaves a string, which it does not do with an Htmlable
        return is_string($pair) ? self::oneLine($pair) : new self(self::oneLine($pair->markdown), self::oneLine($pair->text));
    }

    /**
     * Meant for the mail's renders only (MailRenderPass): called outside one, after a plain text
     * render, it gives the text variant. To read the line in code, cast it to a string.
     */
    public function toHtml(): string
    {
        // Encoded as Blade's {{ }} encodes a line given as a string; the text render strips tags and
        // then decodes the entities, so the text comes out as written
        return e(MailRenderPass::isText() ? $this->text : $this->markdown);
    }

    public function __toString(): string
    {
        return $this->markdown;
    }

    public function jsonSerialize(): string
    {
        return $this->markdown;
    }

    /**
     * @param  Closure(Closure(string|int|float): string): string  $line
     */
    private static function pair(Closure $line): string|self
    {
        $markdown = $line(static fn (string|int|float $value): string => EscapesMarkdown::escape((string) $value));
        $text = $line(static fn (string|int|float $value): string => (string) $value);

        return $markdown === $text ? $text : new self($markdown, $text);
    }

    /** As MailMessage::formatLine() writes a string line: its lines trimmed and joined by a space */
    private static function oneLine(string $line): string
    {
        return trim(implode(' ', array_map(trim(...), preg_split('/\r\n|\r|\n/', $line) ?: [$line])));
    }

    /** A value on one line; one without line breaks is left as it is */
    private static function collapse(string $value): string
    {
        return preg_match('/[\r\n]/', $value) === 1 ? self::oneLine($value) : $value;
    }
}
