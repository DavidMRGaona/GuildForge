<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Messaging\Services\ConversationServiceInterface;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Infrastructure\Messaging\Realtime\MessagingRealtime;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Opening, closing and forgetting the conversations about modules' things (core#905). One
 * conversation per thing: two people writing first at once both end in the same one.
 */
final readonly class ConversationService implements ConversationServiceInterface
{
    public const int MAX_REASON_LENGTH = 64;

    public function __construct(
        private ConversationContexts $contexts,
        private ConversationParties $parties,
        private ImpersonationContextInterface $impersonation,
        private MailSubjectMuteServiceInterface $mutes,
        private MessagingRealtime $realtime,
        private UsagePublisherInterface $usage,
    ) {}

    public function open(string $type, string $contextId): ?ConversationId
    {
        if ($this->impersonation->isActive()) {
            return null;
        }

        try {
            return $this->openWith($type, $contextId, null);
        } catch (ConversationNotFoundException|ConversationRefusedException) {
            return null;
        }
    }

    /**
     * The conversation about the thing for somebody about to write in it: only one of the thing's
     * participants may open it, so a stranger never creates one.
     *
     * @throws ConversationNotFoundException When the person does not take part or the type is not offered.
     */
    public function openFor(string $userId, string $type, string $contextId): ConversationId
    {
        return $this->openWith($type, $contextId, strtolower($userId));
    }

    public function close(string $type, string $contextId, string $reason): void
    {
        if ($this->impersonation->isActive()) {
            return;
        }

        try {
            $reason = mb_substr(trim($reason), 0, self::MAX_REASON_LENGTH);
            $closed = DB::transaction(function () use ($type, $contextId, $reason): ?array {
                $row = $this->find($type, $contextId, lock: true);
                if (! $row instanceof MessagingConversationModel || $row->status === ConversationStatus::Closed) {
                    return null;
                }

                $now = Carbon::now();
                $number = $row->last_number + 1;
                MessagingEntryModel::query()->create([
                    'conversation_id' => $row->id,
                    'number' => $number,
                    'kind' => EntryKind::Closed,
                    'created_at' => $now,
                ]);
                $row->forceFill([
                    'status' => ConversationStatus::Closed,
                    'closed_reason' => $reason === '' ? null : $reason,
                    'closed_at' => $now,
                    'last_number' => $number,
                ])->save();

                return [$row->id, $number];
            });
            if ($closed !== null) {
                $this->realtime->entryCreated($closed[0], $closed[1]);
            }
        } catch (Throwable $exception) {
            Log::warning('A context conversation could not be closed.', [
                'context_type' => $type,
                'exception' => $exception::class,
            ]);
        }
    }

    public function forget(string $type, string $contextId): void
    {
        if ($this->impersonation->isActive()) {
            return;
        }

        $row = $this->find($type, $contextId);
        if ($row instanceof MessagingConversationModel) {
            $this->delete($row);
        }
    }

    public function forgetType(string $type): void
    {
        if ($this->impersonation->isActive()) {
            return;
        }

        MessagingConversationModel::query()
            ->where('kind', ConversationKind::Context->value)
            ->where('context_type', $type)
            ->select(['id'])
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    $this->delete($row);
                }
            });
    }

    /**
     * Deletes the conversation with its entries, participants and reads (cascades), and its
     * notices and mutes, which would lead nowhere.
     */
    public function delete(MessagingConversationModel $row): void
    {
        DB::transaction(function () use ($row): void {
            $this->mutes->forgetSubject(ConversationMailSubject::TYPE, $row->id);
            $row->delete();
        });
    }

    private function openWith(string $type, string $contextId, ?string $writerId): ConversationId
    {
        $contextId = ActivityIdentifierRule::stableId($contextId) ?? throw ConversationNotFoundException::make();
        if (! $this->contexts->isAvailable($type)) {
            throw ConversationNotFoundException::make();
        }

        $existing = $this->find($type, $contextId);
        if ($existing instanceof MessagingConversationModel) {
            return ConversationId::fromString($existing->id);
        }

        $participants = $this->contexts->participants($type, $contextId);
        if ($participants === null) {
            // To somebody about to write, an unknown thing reads like one they take no part in
            throw $writerId === null
                ? ConversationRefusedException::because(ConversationRefusedException::UNAVAILABLE)
                : ConversationNotFoundException::make();
        }

        // The thing decides who takes part, never whoever writes first
        if ($writerId !== null && ! $this->takesPart($writerId, $participants)) {
            throw ConversationNotFoundException::make();
        }

        try {
            return DB::transaction(function () use ($type, $contextId, $participants, $writerId): ConversationId {
                $now = Carbon::now();
                $row = MessagingConversationModel::query()->create([
                    'kind' => ConversationKind::Context,
                    'context_type' => $type,
                    'context_id' => $contextId,
                    'status' => ConversationStatus::Open,
                    'last_number' => 0,
                    'last_message_number' => 0,
                    'last_activity_at' => $now,
                ]);

                foreach ($participants as $ref) {
                    $this->addParticipant($row->id, $ref, $now);
                }

                // Only when a person's first message opens it, never a module opening it for the thing: a count,
                // never the thing, the conversation or who takes part (core#945)
                if ($writerId !== null) {
                    $this->usage->record('core.conversation.started', ['kind' => 'context']);
                }

                return ConversationId::fromString($row->id);
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody else opened it at the same moment: theirs is the one
            $winner = $this->find($type, $contextId) ?? throw ConversationNotFoundException::make();

            return ConversationId::fromString($winner->id);
        }
    }

    /**
     * @param  list<ParticipantRef>  $participants
     */
    private function takesPart(string $userId, array $participants): bool
    {
        return array_any($participants, fn ($ref) => $ref->isAccount() ? $ref->id === $userId : $this->parties->isMember($userId, (string) $ref->partyType, $ref->id));
    }

    private function addParticipant(string $conversationId, ParticipantRef $ref, Carbon $now): void
    {
        if ($ref->isAccount()) {
            // An account that is gone takes no part (and its row could not point to it)
            if (! UserModel::withTrashed()->whereKey($ref->id)->exists()) {
                return;
            }

            MessagingParticipantModel::query()->create([
                'conversation_id' => $conversationId,
                'kind' => ParticipantKind::Account,
                'user_id' => $ref->id,
                'joined_at' => $now,
            ]);

            return;
        }

        MessagingParticipantModel::query()->create([
            'conversation_id' => $conversationId,
            'kind' => ParticipantKind::Party,
            'party_type' => $ref->partyType,
            'party_id' => $ref->id,
            'joined_at' => $now,
        ]);
    }

    private function find(string $type, string $contextId, bool $lock = false): ?MessagingConversationModel
    {
        return MessagingConversationModel::query()
            ->where('kind', ConversationKind::Context->value)
            ->where('context_type', $type)
            ->where('context_id', $contextId)
            ->when($lock, static fn ($query) => $query->lockForUpdate())
            ->first();
    }
}
