<?php

declare(strict_types=1);

namespace App\Notifications\Messaging;

/**
 * Somebody added the person to a free conversation (core#904).
 */
final class ConversationAddedNotification extends ConversationNotification
{
    protected function title(bool $escaped): string
    {
        $name = $this->escape($this->actorName() ?? (string) __('messaging.notices.someone'), $escaped);
        $title = $this->conversationTitle();

        return $title === null || trim($title) === ''
            ? (string) __('messaging.notices.added_untitled', ['name' => $name])
            : (string) __('messaging.notices.added', ['name' => $name, 'title' => $this->escape($title, $escaped)]);
    }
}
