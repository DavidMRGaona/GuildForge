<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\DTOs\EntryDTO;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\ValueObjects\MessageBody;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Entries as one reader sees them: who signs, in which state, and the text cut into lines of text
 * and links on the server only while the message is shown.
 */
final readonly class EntryPresenter
{
    public function __construct(private MessagingPeopleDirectory $people) {}

    /**
     * @param  iterable<MessagingEntryModel>  $entries
     * @return list<EntryDTO>
     */
    public function present(Authenticatable $viewer, iterable $entries): array
    {
        $rows = [];
        $ids = [];
        foreach ($entries as $entry) {
            $rows[] = $entry;
            foreach ([$entry->author_user_id, $entry->subject_user_id] as $id) {
                if ($id !== null) {
                    $ids[] = $id;
                }
            }
        }

        $people = $this->people->describe($viewer, $ids);
        $viewerId = (string) $viewer->getAuthIdentifier();

        return array_map(function (MessagingEntryModel $entry) use ($people, $viewerId): EntryDTO {
            $isMessage = $entry->kind === EntryKind::Message;
            $state = match (true) {
                ! $isMessage => EntryDTO::SHOWN,
                $entry->hidden_at !== null => EntryDTO::HIDDEN,
                $entry->deleted_at !== null || $entry->body === null => EntryDTO::DELETED,
                default => EntryDTO::SHOWN,
            };
            $mine = $isMessage && $entry->author_user_id === $viewerId;

            return new EntryDTO(
                id: $entry->id,
                number: $entry->number,
                kind: $entry->kind->value,
                state: $state,
                mine: $mine,
                author: $isMessage ? ($people[$entry->author_user_id ?? ''] ?? $this->people->erased()) : null,
                subject: $isMessage || $entry->subject_user_id === null ? null : ($people[$entry->subject_user_id] ?? $this->people->erased()),
                lines: $isMessage && $state === EntryDTO::SHOWN ? MessageBody::linesOf((string) $entry->body) : [],
                createdAt: $entry->created_at?->toIso8601String(),
                canDelete: $mine && $state === EntryDTO::SHOWN,
            );
        }, $rows);
    }
}
