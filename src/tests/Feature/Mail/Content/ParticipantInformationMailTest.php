<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Content;

use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Domain\Text\ParticipantInformation;
use App\Notifications\Support\EditableMailMessage;
use App\Notifications\Support\ParticipantInformationMail;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

final class ParticipantInformationMailTest extends TestCase
{
    private const string TEXT = "Aula 3\nLlama al timbre <b>dos</b> veces & espera.\n\nNormas: https://example.test/normas?a=1&b=2.";

    private const string MARKDOWN = "Llama <b>dos</b> veces, *dos* _veces_ # no\n# Ni encabezado\n- ni lista";

    public function test_block_is_one_line_of_html_in_a_panel_with_paragraphs_and_safe_links(): void
    {
        $block = ParticipantInformationMail::block(self::TEXT);

        $this->assertStringNotContainsString("\n", $block->html);
        $this->assertStringStartsWith('<table class="panel"', $block->html);
        $this->assertStringContainsString('<p><strong>'.e(__('participant_information.title')).'</strong></p>', $block->html);
        $this->assertStringContainsString('<p>Aula 3<br>Llama al timbre &lt;b&gt;dos&lt;/b&gt; veces &amp; espera.</p><p>Normas: ', $block->html);
        $this->assertStringContainsString(
            '<a href="https://example.test/normas?a=1&amp;b=2" rel="nofollow noopener">https://example.test/normas?a=1&amp;b=2</a>.</p>',
            $block->html,
        );
        $this->assertStringNotContainsString('<b>', $block->html);
    }

    public function test_block_text_has_the_title_the_lines_and_links_as_addresses(): void
    {
        $block = ParticipantInformationMail::block(self::TEXT);

        $this->assertSame(
            __('participant_information.title')."\nAula 3\nLlama al timbre <b>dos</b> veces & espera.\n\nNormas: https://example.test/normas?a=1&b=2.",
            $block->text,
        );
    }

    public function test_title_can_be_named_by_the_module_or_left_out(): void
    {
        $named = ParticipantInformationMail::block('Hola', 'Mensaje de la organización');
        $untitled = ParticipantInformationMail::block('Hola', '');

        $this->assertStringContainsString('<strong>Mensaje de la organización</strong>', $named->html);
        $this->assertSame("Mensaje de la organización\nHola", $named->text);
        $this->assertStringNotContainsString('<strong>', $untitled->html);
        $this->assertSame('Hola', $untitled->text);
    }

    public function test_only_http_and_https_addresses_become_links(): void
    {
        $block = ParticipantInformationMail::block("javascript:alert(1) https://user@evil.test/x \u{202E}moc.live");

        $this->assertStringNotContainsString('<a ', $block->html);
        $this->assertStringNotContainsString("\u{202E}", $block->html);
    }

    public function test_block_is_cut_to_the_maximum_length(): void
    {
        $block = ParticipantInformationMail::block(str_repeat('a', ParticipantInformation::MAX_LENGTH + 10), '');

        $this->assertSame(ParticipantInformation::MAX_LENGTH, mb_strlen($block->text));
    }

    public function test_what_looks_like_markdown_stays_text_in_the_sent_mail(): void
    {
        $mail = (new MailMessage)->line('Tu plaza está confirmada.');
        ParticipantInformationMail::addTo($mail, self::MARKDOWN, '');

        $html = (string) $mail->render();
        $panel = (string) strstr($html, '<table class="panel"');

        $this->assertStringContainsString('Llama &lt;b&gt;dos&lt;/b&gt; veces, *dos* _veces_ # no<br># Ni encabezado<br>- ni lista', $html);
        foreach (['<em>', '<strong>', '<b>', '<h1', '<ul', '<li'] as $tag) {
            $this->assertStringNotContainsString($tag, $panel);
        }
    }

    public function test_no_text_gives_an_empty_block_and_adds_nothing(): void
    {
        $this->assertTrue(ParticipantInformationMail::block(null)->isEmpty());
        $this->assertTrue(ParticipantInformationMail::block(" \n\u{200F} ")->isEmpty());
        $this->assertTrue(ParticipantInformationMail::block("\u{00A0}\u{3000}")->isEmpty());

        $mail = (new MailMessage)->line('Hola');
        ParticipantInformationMail::addTo($mail, '   ');

        $this->assertSame(['Hola'], $mail->introLines);
    }

    public function test_added_before_the_association_text_in_both_parts(): void
    {
        $mail = (new MailMessage)->subject('Inscripción confirmada')->line('Tu plaza está confirmada.');
        ParticipantInformationMail::addTo($mail, self::TEXT);
        EditableMailMessage::body($mail, ResolvedMailContentDTO::original(), static fn (MailMessage $mail): MailMessage => $mail->line('Texto de la asociación.'));

        $html = (string) $mail->render();
        $text = (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());

        $this->assertMatchesRegularExpression('~class="panel".*Aula 3.*Texto de la asociación~s', $html);
        $this->assertStringContainsString('rel="nofollow noopener"', $html);
        $this->assertStringContainsString("Aula 3\nLlama al timbre <b>dos</b> veces & espera.", $text);
        $this->assertStringContainsString('Normas: https://example.test/normas?a=1&b=2.', $text);
        $this->assertLessThan(strpos($text, 'Texto de la asociación'), strpos($text, 'Aula 3'));
        $this->assertStringNotContainsString('<table', $text);
    }
}
