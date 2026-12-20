<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Notifications\Support\EscapesMarkdown;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Fixed mail lines holding values people wrote (core#1014): Markdown with the values escaped in
 * the HTML part, the values as written in the plain text part.
 */
final class LiteralMailLineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app('translator')->addLines([
            'literal.line' => 'La sala **:room** de :place',
            'literal.greeting' => '¡Hola, :name!',
            'literal.count' => '{1} :name escribió una vez|[2,*] :name escribió :count veces',
        ], 'es');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function values(): array
    {
        return [
            'tag' => ['<script>alert(1)</script>'],
            'ampersand' => ['D&D'],
            'entity' => ['Rol &amp; más'],
            'quotes' => ['Jane O\'Brien "JR"'],
            'line breaks' => ["Sala 1\n  planta baja\r\nala norte"],
            'backslash' => ['C:\\juegos\\rol'],
            'pipe' => ['Rol | Tablero'],
            'bare url' => ['https://example.test/a_b-c.html'],
            'autolink' => ['<https://example.test>'],
            'backticks' => ['`código` y ``más``'],
            'loose brackets' => ['[ abierto y ] cerrado'],
            'link' => ['[pulsa](https://evil.test)'],
            'image' => ['![i](https://evil.test/i.png)'],
            'heading' => ['# Título'],
            'strike' => ['~~tachado~~'],
            'emphasis' => ['*negrita* y _cursiva_'],
            'reference' => ['[x]: https://evil.test'],
            'punctuation' => ['Sala 1.2 (Ana-María) 50% +1 {x}'],
            'setext equals' => ['==='],
            'setext dashes' => ['---'],
            'setext under a break' => ["Título\n==="],
            'ordered list' => ['1. uno'],
            'quote' => ['> cita'],
        ];
    }

    #[DataProvider('values')]
    public function test_a_labelled_line_escapes_the_html_and_keeps_the_text_literal(string $value): void
    {
        $this->assertBothParts(
            static fn (MailMessage $mail): MailMessage => $mail->line(LiteralMailLine::labelled('Lugar', $value, ' (planta 2)')),
            static fn (string $value): string => '**Lugar:** '.$value.' (planta 2)',
            $value,
        );
    }

    #[DataProvider('values')]
    public function test_a_translated_line_escapes_every_value(string $value): void
    {
        $this->assertBothParts(
            static fn (MailMessage $mail): MailMessage => $mail->line(LiteralMailLine::translated('literal.line', ['room' => $value, 'place' => 'Casa '.$value])),
            static fn (string $value): string => (string) __('literal.line', ['room' => $value, 'place' => 'Casa '.$value]),
            $value,
        );
    }

    #[DataProvider('values')]
    public function test_the_greeting_escapes_the_name(string $value): void
    {
        $this->assertBothParts(
            static fn (MailMessage $mail): MailMessage => LiteralMailLine::greeting($mail, 'literal.greeting', ['name' => $value]),
            static fn (string $value): string => (string) __('literal.greeting', ['name' => self::oneLine($value)]),
            $value,
            greeting: true,
        );
    }

    #[DataProvider('values')]
    public function test_any_line_through_of(string $value): void
    {
        $line = static fn (Closure $literal): string => trans_choice('literal.count', 3, ['name' => $literal($value)]).' · [Abrir](https://example.test/a_b)';

        $this->assertBothParts(
            static fn (MailMessage $mail): MailMessage => $mail->line(LiteralMailLine::of($line)),
            static fn (string $value): string => trans_choice('literal.count', 3, ['name' => $value]).' · [Abrir](https://example.test/a_b)',
            $value,
        );
    }

    public function test_values_without_markdown_punctuation_leave_the_line_a_string(): void
    {
        $this->assertSame('**Lugar:** Sala grande', LiteralMailLine::labelled('Lugar', 'Sala grande'));
        $this->assertSame('La sala **D&D** de Casa <b>', LiteralMailLine::translated('literal.line', ['room' => 'D&D', 'place' => 'Casa <b>']));
        $this->assertSame('¡Hola, Jane O\'Brien!', LiteralMailLine::greeting(new MailMessage, 'literal.greeting', ['name' => 'Jane O\'Brien'])->greeting);
        $this->assertSame('3 veces: Ana', LiteralMailLine::of(static fn (Closure $literal): string => '3 veces: '.$literal('Ana')));
    }

    public function test_without_markdown_punctuation_the_mail_is_the_same_byte_for_byte(): void
    {
        $values = ['Sala grande', 'D&D', 'Rol &amp; más', 'Jane O\'Brien "JR"', '<script>x</script>', "Sala 1\n planta baja", 'Ana@example'];

        foreach ($values as $value) {
            $literal = LiteralMailLine::greeting(new MailMessage, 'literal.greeting', ['name' => $value])
                ->line(LiteralMailLine::labelled('Lugar', $value))
                ->line(LiteralMailLine::translated('literal.line', ['room' => $value, 'place' => $value]))
                ->action('Abrir', 'https://example.test')
                ->line(LiteralMailLine::of(static fn (Closure $literal): string => 'Por '.$literal($value)));
            $before = (new MailMessage)
                ->greeting(__('literal.greeting', ['name' => self::oneLine($value)]))
                ->line('**Lugar:** '.$value)
                ->line(__('literal.line', ['room' => $value, 'place' => $value]))
                ->action('Abrir', 'https://example.test')
                ->line('Por '.$value);

            $this->assertSame((string) $before->render(), (string) $literal->render(), $value);
            $this->assertSame($this->text($before), $this->text($literal), $value);
        }
    }

    public function test_nothing_is_escaped_twice(): void
    {
        $mail = (new MailMessage)->line(LiteralMailLine::labelled('Nota', '<b>Rol</b> & [más] &amp;'));

        $html = (string) $mail->render();
        $text = $this->text($mail);

        $this->assertStringContainsString('&lt;b&gt;Rol&lt;/b&gt; &amp; [más] &amp;amp;', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);
        $this->assertStringNotContainsString('&amp;amp;amp;', $html);
        $this->assertStringContainsString('**Nota:** <b>Rol</b> & [más] &amp;', $text);
        $this->assertStringNotContainsString('\\', $text);
    }

    public function test_links_images_and_formatting_never_reach_the_html(): void
    {
        $value = '[pulsa](https://evil.test) ![i](https://evil.test/i.png) <https://evil.test/x> *negrita* ~~t~~ `c`';
        $html = (string) (new MailMessage)->line(LiteralMailLine::labelled('Nota', $value))->render();

        $this->assertStringNotContainsString('href="https://evil.test', $html);
        $this->assertStringNotContainsString('<img src="https://evil.test', $html);
        $this->assertDoesNotMatchRegularExpression('/<(em|del|code)\b/', $html);
        $this->assertStringContainsString('[pulsa](https://evil.test)', html_entity_decode($html, ENT_QUOTES | ENT_HTML5));
    }

    public function test_a_line_reads_as_its_markdown(): void
    {
        $line = LiteralMailLine::labelled('Lugar', 'Sala *1*');

        $this->assertInstanceOf(Htmlable::class, $line);
        $this->assertSame('**Lugar:** Sala \*1\*', (string) $line);
        $this->assertSame('["**Lugar:** Sala \\\\*1\\\\*"]', json_encode([$line]));
    }

    public function test_the_part_it_gives_is_the_one_of_the_last_render(): void
    {
        $line = LiteralMailLine::labelled('Lugar', 'Sala *1*');
        $this->assertInstanceOf(LiteralMailLine::class, $line);
        $mail = (new MailMessage)->line($line);

        $this->assertSame('**Lugar:** Sala \\*1\\*', $line->toHtml());

        $this->text($mail);
        $this->assertSame('**Lugar:** Sala *1*', $line->toHtml());

        $mail->render();
        $this->assertSame('**Lugar:** Sala \\*1\\*', $line->toHtml());
        $this->assertSame('**Lugar:** Sala \\*1\\*', (string) $line);
    }

    /**
     * The literal mail renders, in HTML, as the line written with EscapesMarkdown always did, and in
     * plain text as the line written with the value as it is, without a single backslash added.
     *
     * @param  Closure(MailMessage): MailMessage  $build
     * @param  Closure(string): string  $line
     */
    private function assertBothParts(Closure $build, Closure $line, string $value, bool $greeting = false): void
    {
        $literal = $build(new MailMessage);
        $escaped = $greeting
            ? (new MailMessage)->greeting($line(EscapesMarkdown::escape(self::oneLine($value))))
            : (new MailMessage)->line($line(EscapesMarkdown::escape($value)));
        $plain = $greeting ? (new MailMessage)->greeting($line($value)) : (new MailMessage)->line($line($value));

        $this->assertSame((string) $escaped->render(), (string) $literal->render());
        $this->assertSame($this->text($plain), $this->text($literal));
    }

    private function text(MailMessage $mail): string
    {
        return (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
    }

    private static function oneLine(string $value): string
    {
        return trim(implode(' ', array_map(trim(...), preg_split('/\r\n|\r|\n/', $value) ?: [])));
    }
}
