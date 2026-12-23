<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Messaging\DTOs\ConversationHandleDTO;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\ConversationViewInterface;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Messaging\Realtime\MessagingRealtime;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The handle a module page embeds (core#905). Before anybody writes there is no conversation: the
 * viewer then gets a handle only if the thing counts them among its participants.
 */
final readonly class ConversationView implements ConversationViewInterface
{
    public function __construct(
        private ConversationContexts $contexts,
        private ConversationParties $parties,
        private ConversationReaders $readers,
        private ConversationAccessInterface $access,
        private ImpersonationContextInterface $impersonation,
        private MessagingRealtime $realtime,
    ) {}

    public function forContext(string $type, string $contextId, Authenticatable $viewer): ?ConversationHandleDTO
    {
        if (! $viewer instanceof UserModel || $this->impersonation->isActive()) {
            return null;
        }

        try {
            return $this->handle($type, $contextId, $viewer);
        } catch (Throwable $exception) {
            Log::warning('An embedded conversation could not be read.', [
                'context_type' => $type,
                'user_id' => (string) $viewer->id,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function handle(string $type, string $contextId, UserModel $viewer): ?ConversationHandleDTO
    {
        $contextId = ActivityIdentifierRule::stableId($contextId);
        if ($contextId === null || ! $this->contexts->isAvailable($type)) {
            return null;
        }

        $userId = strtolower((string) $viewer->id);
        $row = MessagingConversationModel::query()
            ->where('kind', ConversationKind::Context->value)
            ->where('context_type', $type)
            ->where('context_id', $contextId)
            ->first();
        $maxLength = $this->contexts->maxBodyLength($type);
        $remaining = ConversationAccess::roomLeft($this->contexts->maxMessages($type), $row?->id);

        if ($row instanceof MessagingConversationModel) {
            $readsAs = $this->readers->readAs($userId, $row->id);
            if (! $readsAs instanceof MessagingParticipantModel) {
                return null;
            }

            $refusal = $this->access->writeRefusal($userId, ConversationId::fromString($row->id));

            return new ConversationHandleDTO(
                conversationId: $row->id,
                contextType: $type,
                contextId: $contextId,
                signature: $this->signature($viewer, $readsAs->kind === ParticipantKind::Party ? $this->readers->refOf($readsAs) : null),
                canWrite: $refusal === null,
                refusal: $refusal === null ? null : (string) __('messaging.refusals.'.$refusal),
                maxLength: $maxLength,
                remaining: $remaining,
                unread: $this->unread($userId, $row->id, $readsAs),
                channel: $this->realtime->conversationChannel($row->id),
            );
        }

        // Nobody wrote yet: only somebody the thing counts may see the box
        $participants = $this->contexts->participants($type, $contextId) ?? [];
        $own = $this->ownSide($userId, $participants);
        if ($own === false) {
            return null;
        }

        $refusal = $this->firstMessageRefusal($type, $contextId, $userId, $own, $participants);

        return new ConversationHandleDTO(
            conversationId: null,
            contextType: $type,
            contextId: $contextId,
            signature: $this->signature($viewer, $own),
            canWrite: $refusal === null,
            refusal: $refusal === null ? null : (string) __('messaging.refusals.'.$refusal),
            maxLength: $maxLength,
            remaining: $remaining,
            unread: 0,
        );
    }

    /**
     * The participant the viewer would write as: null for their own account, the party they are a
     * member of, or false when the thing does not count them.
     *
     * @param  list<ParticipantRef>  $participants
     */
    private function ownSide(string $userId, array $participants): ParticipantRef|false|null
    {
        foreach ($participants as $ref) {
            if ($ref->isAccount() && $ref->id === $userId) {
                return null;
            }
        }

        foreach ($participants as $ref) {
            if (! $ref->isAccount() && $this->parties->isMember($userId, (string) $ref->partyType, $ref->id)) {
                return $ref;
            }
        }

        return false;
    }

    /**
     * @param  list<ParticipantRef>  $participants
     */
    private function firstMessageRefusal(string $type, string $contextId, string $userId, ?ParticipantRef $own, array $participants): ?string
    {
        $open = $this->contexts->isOpen($type, $contextId);
        if ($open === null) {
            return ConversationRefusedException::UNAVAILABLE;
        }
        if (! $open) {
            return ConversationRefusedException::CLOSED;
        }

        foreach ($participants as $ref) {
            if ($own instanceof ParticipantRef && $ref->equals($own)) {
                continue;
            }

            $readers = $ref->isAccount()
                ? ($ref->id === $userId ? [] : UserModel::query()->whereKey($ref->id)->whereNull('anonymized_at')->pluck('id')->all())
                : $this->parties->members((string) $ref->partyType, $ref->id);
            if (array_diff(array_map(strtolower(...), array_map(strval(...), $readers)), [$userId]) !== []) {
                return null;
            }
        }

        return ConversationRefusedException::NOBODY_TO_READ;
    }

    private function signature(UserModel $viewer, ?ParticipantRef $party): string
    {
        if ($party instanceof ParticipantRef && ! $party->isAccount()) {
            return $this->parties->label((string) $party->partyType, $party->id) ?? (string) __('messaging.context.party_unavailable');
        }

        return PublicName::isMissing($viewer->display_name) ? (string) __('messaging.people.unnamed') : (string) $viewer->display_name;
    }

    /**
     * Messages past the viewer's read mark that neither they nor their own party signed.
     */
    private function unread(string $userId, string $conversationId, MessagingParticipantModel $readsAs): int
    {
        $readThrough = (int) DB::table('messaging_reads')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->value('read_through');

        return MessagingEntryModel::query()
            ->where('conversation_id', $conversationId)
            ->where('kind', EntryKind::Message->value)
            ->where('number', '>', $readThrough)
            ->where(static fn ($author) => $author->whereNull('author_user_id')->orWhere('author_user_id', '!=', $userId))
            ->where(static fn ($signer) => $signer->whereNull('participant_id')->orWhere('participant_id', '!=', $readsAs->id))
            ->count();
    }
}
