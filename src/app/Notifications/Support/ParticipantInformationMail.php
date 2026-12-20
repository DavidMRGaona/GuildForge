<?php

declare(strict_types=1);

namespace App\Notifications\Support;

use App\Application\Mail\Content\DTOs\MailContentBlock;
use App\Domain\Text\ParticipantInformation;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * «Información para los inscritos» of a record in its mails (core#1006): a highlighted block, drawn
 * the same by every module, that goes right before the association's text (EditableMailMessage::body()).
 * Built from what was written with the rules of ParticipantInformation: paragraphs and http/https links,
 * everything else escaped; in plain text, links as their address.
 */
final class ParticipantInformationMail
{
    /**
     * Adds the block to the mail where it is called; nothing when there is nothing to draw.
     *
     * @param  string|null  $title  heading of the block: null for «Información para los inscritos», '' for none
     */
    public static function addTo(MailMessage $mail, ?string $text, ?string $title = null): MailMessage
    {
        $block = self::block($text, $title);

        return $block->isEmpty() ? $mail : $mail->line(MailPart::of($block));
    }

    /**
     * The block on a single line of HTML (a panel of the mail theme) and its plain text; empty when
     * there is nothing to draw.
     *
     * @param  string|null  $title  heading of the block: null for «Información para los inscritos», '' for none
     */
    public static function block(?string $text, ?string $title = null): MailContentBlock
    {
        $lines = ParticipantInformation::lines($text);

        if ($lines === []) {
            return new MailContentBlock('', '');
        }

        $title = trim($title ?? __('participant_information.title'));
        $html = $title === '' ? '' : '<p><strong>'.e($title).'</strong></p>';
        $plain = $title === '' ? [] : [$title];

        foreach (self::paragraphs($lines) as $paragraph) {
            $html .= '<p>'.implode('<br>', array_map(self::htmlLine(...), $paragraph)).'</p>';
            $plain[] = implode("\n", array_map(self::textLine(...), $paragraph));
        }

        $html = '<table class="panel" width="100%" cellpadding="0" cellspacing="0" role="presentation"><tr><td class="panel-content">'
            .'<table width="100%" cellpadding="0" cellspacing="0" role="presentation"><tr><td class="panel-item">'.$html.'</td></tr></table>'
            .'</td></tr></table>';

        return new MailContentBlock($html, self::joinText($plain, $title !== ''));
    }

    /**
     * Lines grouped in paragraphs: a blank line (an empty list) ends one.
     *
     * @param  list<list<array{text: string, href: string|null}>>  $lines
     * @return list<list<list<array{text: string, href: string|null}>>>
     */
    private static function paragraphs(array $lines): array
    {
        $paragraphs = [];
        $current = [];

        foreach ($lines as $line) {
            if ($line === []) {
                $paragraphs[] = $current;
                $current = [];

                continue;
            }

            $current[] = $line;
        }

        $paragraphs[] = $current;

        return array_values(array_filter($paragraphs, static fn (array $paragraph): bool => $paragraph !== []));
    }

    /**
     * @param  list<array{text: string, href: string|null}>  $line
     */
    private static function htmlLine(array $line): string
    {
        return implode('', array_map(
            static fn (array $segment): string => $segment['href'] === null
                ? e($segment['text'])
                : '<a href="'.e($segment['href']).'" rel="nofollow noopener">'.e($segment['text']).'</a>',
            $line,
        ));
    }

    /**
     * A link's text is its address (LinkedPlainText never names one otherwise), so the line is kept as written.
     *
     * @param  list<array{text: string, href: string|null}>  $line
     */
    private static function textLine(array $line): string
    {
        return implode('', array_column($line, 'text'));
    }

    /**
     * The title on its own line, then the paragraphs separated by a blank line.
     *
     * @param  list<string>  $parts
     */
    private static function joinText(array $parts, bool $titled): string
    {
        if (! $titled) {
            return implode("\n\n", $parts);
        }

        $title = array_shift($parts);

        return $title."\n".implode("\n\n", $parts);
    }
}
