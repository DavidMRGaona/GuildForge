<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads: a participant account of the conversation; party members join with core#905. Nobody else,
 * whatever their role. Writes, in a free conversation: a participant, active, with a public name
 * and somebody else left to read it, none of whom blocked them (core#903). Context conversations take
 * messages only once their module says so (core#905). Every failure reads as «no».
 */
final readonly class ConversationAccess implements ConversationAccessInterface
{
    public function __construct(
        private MessagingBlocks $blocks,
        private LoggerInterface $logger,
    ) {}

    public function canRead(string $userId, ConversationId $conversation): bool
    {
        try {
            return MessagingParticipantModel::query()
                ->where('conversation_id', $conversation->value)
                ->where('kind', ParticipantKind::Account->value)
                ->where('user_id', strtolower($userId))
                ->exists();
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
        if (! $user instanceof UserModel || $user->trashed() || $user->anonymized_at !== null) {
            return ConversationRefusedException::BARRED;
        }

        $row = MessagingConversationModel::query()->find($conversation->value, ['id', 'kind', 'status']);
        if (! $row instanceof MessagingConversationModel || ! $this->canRead($userId, $conversation)) {
            return ConversationRefusedException::CANNOT_WRITE;
        }

        if ($row->status === ConversationStatus::Closed || $row->kind === ConversationKind::Context) {
            return ConversationRefusedException::CLOSED;
        }

        if (trim((string) $user->display_name) === '') {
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
}
