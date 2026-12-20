<?php

declare(strict_types=1);

namespace App\Notifications\Messaging;

use Closure;

/**
 * Somebody added the person to a free conversation (core#904).
 */
final class ConversationAddedNotification extends ConversationNotification
{
    /**
     * @param  Closure(string): string  $literal
     */
    protected function title(object $notifiable, Closure $literal): string
    {
        $name = $this->signer($notifiable, $literal) ?? (string) __('messaging.notices.someone');
        $title = $this->conversationTitle();

        return $title === null || trim($title) === ''
            ? (string) __('messaging.notices.added_untitled', ['name' => $name])
            : (string) __('messaging.notices.added', ['name' => $name, 'title' => $literal($title)]);
    }
}
