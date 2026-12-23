<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * A conversation as a mail subject (core#904): what the mail's footer and the thread mute, and how
 * the person's muted list names it, by its title or by the public names of the people in it.
 */
final class ConversationMailSubject
{
    public const string TYPE = 'core.conversation';

    private const int NAMES = 4;

    public function of(string $conversationId): MailSubjectDTO
    {
        return new MailSubjectDTO(self::TYPE, $conversationId, $this->label($conversationId), 'messaging.notices.subject_type');
    }

    private function label(string $conversationId): string
    {
        return $this->labels([$conversationId])[$conversationId];
    }

    /**
     * How each conversation is named, by the id asked for; the same few queries however many.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, string>
     */
    public function labels(array $conversationIds): array
    {
        $rows = MessagingConversationModel::query()->whereKey($conversationIds)->get(['id', 'kind', 'title', 'context_type'])->keyBy('id');
        $untitled = $rows->filter(static fn (MessagingConversationModel $row): bool => $row->kind !== ConversationKind::Context && trim((string) $row->title) === '');
        $names = $this->namesIn(array_values(array_map(static fn (MessagingConversationModel $row): string => $row->id, $untitled->all())));
        $labels = [];

        foreach ($conversationIds as $id) {
            $row = $rows->get(strtolower($id));

            $labels[$id] = match (true) {
                // A context conversation is named by its kind of thing (core#905): its title is told per reader
                $row?->kind === ConversationKind::Context => app(ConversationContexts::class)->label((string) $row->context_type) ?? (string) __('messaging.notices.subject_type'),
                trim((string) $row?->title) !== '' => (string) $row?->title,
                isset($names[strtolower($id)]) => (string) __('messaging.notices.subject_with', ['names' => implode(', ', $names[strtolower($id)])]),
                default => (string) __('messaging.notices.subject_alone'),
            };
        }

        return $labels;
    }

    /**
     * The public names of the first people in each conversation, in order.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, non-empty-list<string>>
     */
    private function namesIn(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $conversationsOf = [];
        $participants = MessagingParticipantModel::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('kind', ParticipantKind::Account->value)
            ->get(['conversation_id', 'user_id']);

        foreach ($participants as $participant) {
            $conversationsOf[(string) $participant->user_id][] = (string) $participant->conversation_id;
        }

        $people = UserModel::query()
            ->whereKey(array_keys($conversationsOf))
            ->whereNull('anonymized_at')
            // PublicName::isMissing(), null included, so a blank one never takes the place of a name
            ->whereRaw('trim(display_name, ?) <> ?', [PublicName::BLANK_CHARACTERS, ''])
            ->orderBy('display_name')
            ->get(['id', 'display_name']);
        $names = [];

        foreach ($people as $person) {
            foreach ($conversationsOf[(string) $person->id] ?? [] as $conversationId) {
                if (count($names[$conversationId] ?? []) < self::NAMES) {
                    $names[$conversationId][] = (string) $person->display_name;
                }
            }
        }

        return $names;
    }
}
