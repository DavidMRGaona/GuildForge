<?php

declare(strict_types=1);

namespace App\Notifications\Support;

use Illuminate\Support\Facades\View;
use Illuminate\View\FileViewFinder;

/**
 * Which of its two renders a mail is going through. Laravel renders a notification's view once
 * with the `mail` components for HTML and once with those for plain text (Markdown::renderText(),
 * which strips the tags and then decodes the entities), so a line that must read differently in
 * each part asks here. Shared by MailPart and LiteralMailLine (core#1014).
 *
 * The answer only holds while Markdown::render() or Markdown::renderText() is rendering: each of them
 * points the `mail` namespace at its components and leaves it there. Outside a render it tells the
 * last one, so after a renderText() it says text until the next render().
 *
 * @internal
 */
final class MailRenderPass
{
    /** Whether the `mail` components in use are the plain text ones */
    public static function isText(): bool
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
