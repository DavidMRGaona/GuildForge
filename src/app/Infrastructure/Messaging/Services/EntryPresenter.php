<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\DTOs\EntryDTO;
use App\Application\Messaging\DTOs\PersonDTO;
use App\Application\Messaging\Services\MessageReportsInterface;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\ValueObjects\MessageBody;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Entries as one reader sees them: who signs, in which state, and the text cut into lines of text
 * and links on the server only while the message is shown. A message a party signs (core#905) shows
 * the party's label; only the other members of that party see who of them wrote it, never the
 * other side.
 */
final readonly class EntryPresenter
{
    public function __construct(
        private MessagingPeopleDirectory $people,
        private ConversationParties $parties,
        private MessageReportsInterface $reports,
    ) {}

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
        $signers = $this->signers($rows);
        // What the reader reported already and is still open (core#906)
        $reported = array_flip($this->reports->reportedBy($viewerId, array_map(static fn (MessagingEntryModel $entry): string => $entry->id, $rows)));

        return array_map(function (MessagingEntryModel $entry) use ($people, $viewerId, $signers, $reported): EntryDTO {
            $isMessage = $entry->kind === EntryKind::Message;
            $state = match (true) {
                ! $isMessage => EntryDTO::SHOWN,
                $entry->hidden_at !== null => EntryDTO::HIDDEN,
                $entry->deleted_at !== null || $entry->body === null => EntryDTO::DELETED,
                default => EntryDTO::SHOWN,
            };
            $mine = $isMessage && $entry->author_user_id === $viewerId;
            $signer = $isMessage && $entry->participant_id !== null ? ($signers[$entry->participant_id] ?? null) : null;
            $author = $isMessage ? ($people[$entry->author_user_id ?? ''] ?? $this->people->erased()) : null;
            $party = null;
            $writtenBy = null;
            if ($signer instanceof MessagingParticipantModel) {
                $party = $this->parties->label((string) $signer->party_type, (string) $signer->party_id) ?? (string) __('messaging.context.party_unavailable');
                // Only the party's own members learn who wrote it
                $writtenBy = ! $mine && $this->parties->isMember($viewerId, (string) $signer->party_type, (string) $signer->party_id) ? $author : null;
                $author = new PersonDTO($party, null, null);
            }

            return new EntryDTO(
                id: $entry->id,
                number: $entry->number,
                kind: $entry->kind->value,
                state: $state,
                mine: $mine,
                author: $author,
                subject: $isMessage || $entry->subject_user_id === null ? null : ($people[$entry->subject_user_id] ?? $this->people->erased()),
                lines: $isMessage && $state === EntryDTO::SHOWN ? MessageBody::linesOf((string) $entry->body) : [],
                createdAt: $entry->created_at?->toIso8601String(),
                canDelete: $mine && $state === EntryDTO::SHOWN,
                party: $party,
                writtenBy: $writtenBy,
                canReport: $isMessage && ! $mine && $state === EntryDTO::SHOWN && $entry->author_user_id !== null && ! isset($reported[$entry->id]),
                hiddenReason: $mine && $state === EntryDTO::HIDDEN ? $entry->hidden_reason : null,
            );
        }, $rows);
    }

    /**
     * The party rows that sign these entries.
     *
     * @param  list<MessagingEntryModel>  $entries
     * @return array<string, MessagingParticipantModel>
     */
    private function signers(array $entries): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (MessagingEntryModel $entry): ?string => $entry->participant_id, $entries))));
        if ($ids === []) {
            return [];
        }

        return MessagingParticipantModel::query()
            ->whereKey($ids)
            ->where('kind', ParticipantKind::Party->value)
            ->get()
            ->keyBy('id')
            ->all();
    }
}
