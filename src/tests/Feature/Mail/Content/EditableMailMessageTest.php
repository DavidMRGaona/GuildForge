<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Content;

use App\Application\Mail\Content\DTOs\MailContentBlock;
use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Domain\Mail\Content\MailButton;
use App\Notifications\Support\EditableMailMessage;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

final class EditableMailMessageTest extends TestCase
{
    public function test_original_content_keeps_the_mail_as_it_was(): void
    {
        $edited = $this->build(ResolvedMailContentDTO::original());

        $original = (new MailMessage)
            ->subject('Asunto original')
            ->line('Línea genérica.')
            ->action('Ver', 'https://example.test/ver')
            ->line('Línea fija.')
            ->line('Despedida original.');

        $this->assertSame((string) $original->render(), (string) $edited->render());
        $this->assertSame($this->text($original), $this->text($edited));
    }

    public function test_customized_slots_replace_the_original(): void
    {
        $mail = $this->build(new ResolvedMailContentDTO(
            subject: 'Asunto nuevo',
            body: new MailContentBlock('<div class="mail-content"><p>Paga por <strong>transferencia</strong></p></div>', 'Paga por transferencia'),
            signOff: new MailContentBlock('<p>Un abrazo</p>', 'Un abrazo'),
            mainButton: new MailButton('Pagar', 'https://pagos.example.test'),
            extraButtons: [new MailButton('Normas', 'https://example.test/normas')],
            customized: true,
        ));

        $html = (string) $mail->render();

        $this->assertSame('Asunto nuevo', $mail->subject);
        $this->assertStringContainsString('<strong', $html);
        $this->assertStringNotContainsString('Línea genérica.', $html);
        $this->assertStringNotContainsString('Despedida original.', $html);
        $this->assertStringContainsString('Un abrazo', $html);
        $this->assertStringContainsString('href="https://pagos.example.test"', $html);
        $this->assertStringContainsString('href="https://example.test/normas"', $html);
        $this->assertStringContainsString('Línea fija.', $html);
    }

    public function test_extra_buttons_follow_the_main_one(): void
    {
        $html = (string) $this->build(new ResolvedMailContentDTO(
            extraButtons: [new MailButton('Normas', 'https://example.test/normas')],
            customized: true,
        ))->render();

        $this->assertLessThan(strpos($html, 'https://example.test/normas'), strpos($html, 'https://example.test/ver'));
        $this->assertLessThan(strpos($html, 'Línea fija.'), strpos($html, 'https://example.test/normas'));
    }

    public function test_an_empty_block_removes_the_lines(): void
    {
        $html = (string) $this->build(new ResolvedMailContentDTO(
            body: new MailContentBlock('', ''),
            signOff: new MailContentBlock('', ''),
            customized: true,
        ))->render();

        $this->assertStringNotContainsString('Línea genérica.', $html);
        $this->assertStringNotContainsString('Despedida original.', $html);
        $this->assertStringContainsString('Línea fija.', $html);
    }

    public function test_multi_paragraph_body_stays_html(): void
    {
        $html = (string) $this->build(new ResolvedMailContentDTO(
            body: new MailContentBlock('<div class="mail-content"><p>a</p><ul><li>b</li></ul></div>', "a\n- b"),
            customized: true,
        ))->render();

        $this->assertStringNotContainsString('&lt;p&gt;', $html);
        $this->assertMatchesRegularExpression('~<li[^>]*>b</li>~', $html);
    }

    public function test_text_part_shows_links_and_buttons_as_urls(): void
    {
        $text = $this->text($this->build(new ResolvedMailContentDTO(
            body: new MailContentBlock('<div class="mail-content"><p>Uno</p><p><a href="https://x.test/a">enlace</a></p></div>', "Uno\nenlace (https://x.test/a)"),
            signOff: new MailContentBlock('<p>Ana &lt;3</p>', 'Ana <3'),
            extraButtons: [new MailButton('Normas', 'https://example.test/normas')],
            customized: true,
        )));

        $this->assertStringContainsString("Uno\nenlace (https://x.test/a)", $text);
        $this->assertStringContainsString('Normas: https://example.test/normas', $text);
        $this->assertStringContainsString('Ana <3', $text);
    }

    public function test_html_part_is_right_after_a_text_render(): void
    {
        $mail = $this->build(new ResolvedMailContentDTO(
            body: new MailContentBlock('<div class="mail-content"><p>Uno</p></div>', 'Uno'),
            customized: true,
        ));

        $this->text($mail);

        $this->assertStringContainsString('class="mail-content"', (string) $mail->render());
    }

    private function build(ResolvedMailContentDTO $content): MailMessage
    {
        $mail = new MailMessage;
        EditableMailMessage::subject($mail, $content, 'Asunto original');
        EditableMailMessage::body($mail, $content, static fn (MailMessage $mail): MailMessage => $mail->line('Línea genérica.'));
        EditableMailMessage::action($mail, $content, 'Ver', 'https://example.test/ver');
        EditableMailMessage::extraButtons($mail, $content);
        $mail->line('Línea fija.');

        return EditableMailMessage::signOff($mail, $content, static fn (MailMessage $mail): MailMessage => $mail->line('Despedida original.'));
    }

    private function text(MailMessage $mail): string
    {
        return (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
    }
}
