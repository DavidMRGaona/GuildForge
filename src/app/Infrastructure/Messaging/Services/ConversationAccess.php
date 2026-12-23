<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads: a participant account of the conversation, or a member now of a participant party
 * (core#905). Nobody else, whatever their role. Writes, in a free conversation: a participant,
 * active, with a public name and somebody else left to read it, none of whom blocked them (core#903).
 * In a context conversation: a reader, active, while it is open, its module says it takes messages,
 * it has room for one more and somebody on another side could read it; blocks and public names do
 * not apply there. Every failure reads as «no».
 */
final readonly class ConversationAccess implements ConversationAccessInterface
{
    public function __construct(
        private MessagingBlocks $blocks,
        private LoggerInterface $logger,
        private ConversationReaders $readers,
        private ConversationContexts $contexts,
        private MessagingRestrictions $restrictions,
    ) {}

    public function canRead(string $userId, ConversationId $conversation): bool
    {
        try {
            return $this->readers->readAs($userId, $conversation->value) instanceof MessagingParticipantModel;
        } catch (Throwable $e) {
            $this->logger->warning('Messaging access could not be checked', ['conversation_id' => $conversation->value, 'user_id' => $userId, 'exception' => $e::class]);

            return false;
        }
    }

    public function writeRefusal(string $userId, ConversationId $conversation): ?string
    {
        try {
            return $this->refusal(strtolower($userId), $conversation);
        } catch (Throwable $e) {
            $this->logger->warning('Messaging write access could not be checked', ['conversation_id' => $conversation->value, 'user_id' => $userId, 'exception' => $e::class]);

            return ConversationRefusedException::CANNOT_WRITE;
        }
    }

    private function refusal(string $userId, ConversationId $conversation): ?string
    {
        $user = UserModel::withTrashed()->find($userId, ['id', 'display_name', 'deleted_at', 'anonymized_at']);
        // Private messages withdrawn by the moderation stop every write, free or context (core#906)
        if (! $user instanceof UserModel || $user->trashed() || $user->anonymized_at !== null || $this->restrictions->isRestricted($userId)) {
            return ConversationRefusedException::BARRED;
        }

        $row = MessagingConversationModel::query()->find($conversation->value, ['id', 'kind', 'status', 'context_type', 'context_id']);
        $writesAs = $row instanceof MessagingConversationModel ? $this->readers->readAs($userId, $row->id) : null;
        if (! $row instanceof MessagingConversationModel || ! $writesAs instanceof MessagingParticipantModel) {
            return ConversationRefusedException::CANNOT_WRITE;
        }

        if ($row->status === ConversationStatus::Closed) {
            return ConversationRefusedException::CLOSED;
        }

        if ($row->kind === ConversationKind::Context) {
            return $this->contextRefusal($userId, $row, $writesAs);
        }

        if (PublicName::isMissing($user->display_name)) {
            return ConversationRefusedException::NO_PUBLIC_NAME;
        }

        $others = array_values(MessagingParticipantModel::query()
            ->where('conversation_id', $conversation->value)
            ->where('kind', ParticipantKind::Account->value)
            ->where('user_id', '!=', $userId)
            ->pluck('user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());

        if ($others === []) {
            return ConversationRefusedException::ALONE;
        }

        // Somebody in it blocked the writer (core#903): said like any other refusal
        return $this->blocks->blockersOf($userId, $others) === [] ? null : ConversationRefusedException::CANNOT_WRITE;
    }

    /**
     * Whether a reader may write in a context conversation now: what its module says, its room and
     * whether anybody on another side could read it.
     */
    private function contextRefusal(string $userId, MessagingConversationModel $row, MessagingParticipantModel $writesAs): ?string
    {
        $type = (string) $row->context_type;
        $open = $this->contexts->isOpen($type, (string) $row->context_id);
        if ($open === null) {
            return ConversationRefusedException::UNAVAILABLE;
        }

        if (! $open) {
            return ConversationRefusedException::CLOSED;
        }

        if (self::roomLeft($this->contexts->maxMessages($type), $row->id) === 0) {
            return ConversationRefusedException::LIMIT;
        }

        return $this->readers->othersThan($userId, $writesAs) === [] ? ConversationRefusedException::NOBODY_TO_READ : null;
    }

    /**
     * Messages a context conversation still takes; null for no limit.
     */
    public static function roomLeft(?int $maxMessages, ?string $conversationId): ?int
    {
        if ($maxMessages === null) {
            return null;
        }

        $written = $conversationId === null ? 0 : MessagingEntryModel::query()
            ->where('conversation_id', $conversationId)
            ->where('kind', EntryKind::Message->value)
            ->count();

        return max(0, $maxMessages - $written);
    }
}
