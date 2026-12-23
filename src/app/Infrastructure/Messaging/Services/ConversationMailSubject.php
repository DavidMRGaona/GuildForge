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
        $row = MessagingConversationModel::query()->find($conversationId, ['id', 'kind', 'title', 'context_type']);
        // A context conversation is named by its kind of thing (core#905): its title is told per reader
        if ($row?->kind === ConversationKind::Context) {
            return app(ConversationContexts::class)->label((string) $row->context_type) ?? (string) __('messaging.notices.subject_type');
        }

        $title = $row?->title;
        if (is_string($title) && trim($title) !== '') {
            return $title;
        }

        $names = UserModel::query()
            ->whereIn('id', MessagingParticipantModel::query()
                ->where('conversation_id', $conversationId)
                ->where('kind', ParticipantKind::Account->value)
                ->select('user_id'))
            ->whereNull('anonymized_at')
            // PublicName::isMissing(), null included, so a blank one never takes the place of a name
            ->whereRaw('trim(display_name, ?) <> ?', [PublicName::BLANK_CHARACTERS, ''])
            ->orderBy('display_name')
            ->limit(self::NAMES)
            ->pluck('display_name')
            ->all();

        return $names === []
            ? (string) __('messaging.notices.subject_alone')
            : (string) __('messaging.notices.subject_with', ['names' => implode(', ', $names)]);
    }
}
