<?php

declare(strict_types=1);

namespace App\Notifications\Support;

use App\Application\Mail\Content\DTOs\MailContentBlock;
use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Domain\Mail\Content\MailButton;
use Closure;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Applies the content of an editable mail to its MailMessage, slot by slot, in the mail's own
 * order (core#1005). Wherever nothing was changed the mail's own text goes in: the closures write
 * it exactly as before. Lines carrying data stay in the mail, between these calls.
 */
final class EditableMailMessage
{
    public static function subject(MailMessage $mail, ResolvedMailContentDTO $content, string $original): MailMessage
    {
        return $mail->subject($content->subject ?? $original);
    }

    /**
     * @param  Closure(MailMessage): MailMessage  $original  writes the module's generic lines
     */
    public static function body(MailMessage $mail, ResolvedMailContentDTO $content, Closure $original): MailMessage
    {
        return self::block($mail, $content->body, $original);
    }

    public static function action(MailMessage $mail, ResolvedMailContentDTO $content, string $label, string $url): MailMessage
    {
        $button = $content->mainButton;

        return $button instanceof MailButton ? $mail->action($button->label, $button->url) : $mail->action($label, $url);
    }

    public static function extraButtons(MailMessage $mail, ResolvedMailContentDTO $content): MailMessage
    {
        return $content->extraButtons === [] ? $mail : $mail->line(MailPart::buttons($content->extraButtons));
    }

    /**
     * @param  Closure(MailMessage): MailMessage  $original  writes the module's closing line
     */
    public static function signOff(MailMessage $mail, ResolvedMailContentDTO $content, Closure $original): MailMessage
    {
        return self::block($mail, $content->signOff, $original);
    }

    /**
     * @param  Closure(MailMessage): MailMessage  $original
     */
    private static function block(MailMessage $mail, ?MailContentBlock $block, Closure $original): MailMessage
    {
        if (! $block instanceof MailContentBlock) {
            return $original($mail);
        }

        return $block->isEmpty() ? $mail : $mail->line(MailPart::of($block));
    }
}
