<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * One row of a person's inbox. Within their own inbox a line of the last message is shown; notices
 * never carry text.
 */
final readonly class ConversationSummaryDTO
{
    public const string PREVIEW_SHOWN = 'shown';

    public const string PREVIEW_DELETED = 'deleted';

    public const string PREVIEW_HIDDEN = 'hidden';

    public const string PREVIEW_NONE = 'none';

    /**
     * @param  list<string>  $people  public names of up to three other participants
     */
    public function __construct(
        public string $id,
        /** ConversationKind value */
        public string $kind,
        public ?string $title,
        public array $people,
        public int $morePeople,
        public ?string $preview,
        public string $previewState,
        public bool $previewMine,
        public ?string $lastActivityAt,
        public bool $unread,
        /** The kind of thing a context conversation is about («Solicitud de campaña», core#905) */
        public ?string $contextLabel = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'title' => $this->title,
            'people' => $this->people,
            'morePeople' => $this->morePeople,
            'preview' => $this->preview,
            'previewState' => $this->previewState,
            'previewMine' => $this->previewMine,
            'lastActivityAt' => $this->lastActivityAt,
            'unread' => $this->unread,
            'contextLabel' => $this->contextLabel,
            'url' => '/mensajes/'.$this->id,
        ];
    }
}
