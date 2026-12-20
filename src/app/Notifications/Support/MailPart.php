<?php

declare(strict_types=1);

namespace App\Notifications\Support;

use App\Application\Mail\Content\DTOs\MailContentBlock;
use App\Domain\Mail\Content\MailButton;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\View;
use Illuminate\View\FileViewFinder;

/**
 * A line of a mail with its own HTML and its own plain text (core#1005). Laravel renders the same
 * notification view twice, once with the `mail` components for HTML and once with those for text,
 * and strips the tags of the latter; this part gives the text render its plain text (links as
 * addresses) instead of HTML that would lose them. Its HTML is a single line, kept whole by Markdown.
 */
final readonly class MailPart implements Htmlable
{
    private function __construct(
        private string $html,
        private string $text,
    ) {}

    public static function of(MailContentBlock $block): self
    {
        return new self($block->html, $block->text);
    }

    /**
     * Buttons drawn like the mail's own, one after another; in plain text «label: address».
     *
     * @param  list<MailButton>  $buttons
     */
    public static function buttons(array $buttons): self
    {
        $html = '';
        $text = [];

        foreach ($buttons as $button) {
            $html .= '<table class="action" align="center" width="100%" cellpadding="0" cellspacing="0" role="presentation"><tr><td align="center">'
                .'<a href="'.e($button->url).'" class="button button-primary" target="_blank" rel="noopener">'.e($button->label).'</a>'
                .'</td></tr></table>';
            $text[] = $button->label.': '.$button->url;
        }

        return new self($html, implode("\n", $text));
    }

    public function toHtml(): string
    {
        // Escaped: the text render strips tags and then decodes entities
        return $this->renderingText() ? e($this->text) : $this->html;
    }

    /** Whether the `mail` components in use are the plain text ones (Markdown::renderText()) */
    private function renderingText(): bool
    {
        $finder = View::getFinder();
        $hints = $finder instanceof FileViewFinder ? $finder->getHints() : [];

        foreach ($hints['mail'] ?? [] as $path) {
            if (str_ends_with(rtrim((string) $path, '/'), '/text')) {
                return true;
            }
        }

        return false;
    }
}
