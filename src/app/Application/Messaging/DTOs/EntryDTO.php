<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * One entry of a conversation as one reader sees it. A message has its text cut into lines of text
 * and links only while it is shown; a deleted or hidden one has none. A note names whom it is about.
 */
final readonly class EntryDTO
{
    public const string SHOWN = 'shown';

    public const string DELETED = 'deleted';

    public const string HIDDEN = 'hidden';

    /**
     * @param  list<list<array{text: string, href: string|null}>>  $lines
     */
    public function __construct(
        public string $id,
        public int $number,
        /** EntryKind value */
        public string $kind,
        /** shown, deleted or hidden; notes are always shown */
        public string $state,
        /** Written by the reader */
        public bool $mine,
        /** Who signs a message; null in notes */
        public ?PersonDTO $author,
        /** Whom a note is about; null in messages */
        public ?PersonDTO $subject,
        public array $lines,
        public ?string $createdAt,
        public bool $canDelete,
        /** The party a message signs as («La dirección de la campaña», core#905); null when an account signs */
        public ?string $party = null,
        /** Who of the party wrote it: only for the other members of that party */
        public ?PersonDTO $writtenBy = null,
        /** «Denunciar» (core#906): somebody else's message, shown, not reported yet by the reader */
        public bool $canReport = false,
        /** Why the moderation hid it: only its author is told */
        public ?string $hiddenReason = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'kind' => $this->kind,
            'state' => $this->state,
            'mine' => $this->mine,
            'author' => $this->author?->toArray(),
            'subject' => $this->subject?->toArray(),
            'lines' => $this->lines,
            'createdAt' => $this->createdAt,
            'canDelete' => $this->canDelete,
            'party' => $this->party,
            'writtenBy' => $this->writtenBy?->toArray(),
            'canReport' => $this->canReport,
            'hiddenReason' => $this->hiddenReason,
        ];
    }
}
