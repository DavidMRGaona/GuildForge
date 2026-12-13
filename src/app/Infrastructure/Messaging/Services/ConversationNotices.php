<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\ConversationNoticesInterface;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class ConversationNotices implements ConversationNoticesInterface
{
    public function __construct(
        private ConversationAccessInterface $access,
        private MailSubjectMuteServiceInterface $mutes,
        private ConversationMailSubject $subjects,
        private ConversationReaders $readers,
        private ConversationContexts $contexts,
        private MailCategoryRegistryInterface $categories,
    ) {}

    public function canMute(Authenticatable $viewer, ConversationId $conversation): bool
    {
        try {
            return $this->mutable($viewer, $this->readable($viewer, $conversation));
        } catch (Throwable $exception) {
            $this->warn($viewer, $conversation, $exception);

            return false;
        }
    }

    public function isMuted(Authenticatable $viewer, ConversationId $conversation): bool
    {
        try {
            $this->readable($viewer, $conversation);

            return $this->mutes->isMuted($viewer, $this->subjects->of($conversation->value));
        } catch (Throwable $exception) {
            $this->warn($viewer, $conversation, $exception);

            return false;
        }
    }

    public function mute(Authenticatable $viewer, ConversationId $conversation): void
    {
        if (! $this->mutable($viewer, $this->readable($viewer, $conversation))) {
            throw ConversationRefusedException::because(ConversationRefusedException::NOT_FREE);
        }

        $this->mutes->mute($viewer, $this->subjects->of($conversation->value));
    }

    public function unmute(Authenticatable $viewer, ConversationId $conversation): void
    {
        $this->readable($viewer, $conversation);
        $this->mutes->unmute($viewer, ConversationMailSubject::TYPE, $conversation->value);
    }

    /**
     * Whether the person's notices of it can be muted: a free conversation always; a context one
     * (core#905) only when the category its module gives for this reader is optional.
     */
    private function mutable(Authenticatable $viewer, MessagingConversationModel $row): bool
    {
        if ($row->kind === ConversationKind::Free) {
            return true;
        }

        $readsAs = $this->readers->readAs((string) $viewer->getAuthIdentifier(), $row->id);
        $ref = $readsAs instanceof MessagingParticipantModel ? $this->readers->refOf($readsAs) : null;
        $key = $ref instanceof ParticipantRef ? $this->contexts->mailCategory((string) $row->context_type, $ref) : null;
        $category = $key === null ? null : $this->categories->find($key);

        return $category instanceof MailCategoryDTO && $category->mandatoryReason === null;
    }

    private function readable(Authenticatable $viewer, ConversationId $conversation): MessagingConversationModel
    {
        $row = $this->access->canRead((string) $viewer->getAuthIdentifier(), $conversation)
            ? MessagingConversationModel::query()->find($conversation->value)
            : null;

        return $row instanceof MessagingConversationModel ? $row : throw ConversationNotFoundException::make();
    }

    private function warn(Authenticatable $viewer, ConversationId $conversation, Throwable $exception): void
    {
        if ($exception instanceof ConversationNotFoundException) {
            return;
        }

        Log::warning('Could not read whether a conversation is muted.', [
            'conversation_id' => $conversation->value,
            'user_id' => (string) $viewer->getAuthIdentifier(),
            'exception' => $exception::class,
        ]);
    }
}
