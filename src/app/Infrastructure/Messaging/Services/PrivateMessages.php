<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Messaging\DTOs\EntryDTO;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\MessagingPeopleInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\ConversationStatus;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\Events\ConversationEntryPosted;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Messaging\ValueObjects\ConversationTitle;
use App\Domain\Messaging\ValueObjects\MessageBody;
use App\Infrastructure\Messaging\Jobs\NotifyConversationEntryJob;
use App\Infrastructure\Messaging\Realtime\MessagingRealtime;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Messaging\ConversationAddedNotification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every write of a conversation takes the conversation's row lock first, so entry numbers follow
 * the order in which entries were written, even within the same second. Opening one takes the
 * writer's `users` row lock to count today's starts.
 */
final readonly class PrivateMessages implements PrivateMessagesInterface
{
    public function __construct(
        private ConversationAccessInterface $access,
        private MessagingSettingsServiceInterface $settings,
        private MessagingPeopleInterface $people,
        private RecipientRule $rule,
        private EntryPresenter $presenter,
        private MessagingReads $reads,
        private SiteNotificationServiceInterface $notices,
        private MailSubjectMuteServiceInterface $mutes,
        private ConversationReaders $readers,
        private ConversationContexts $contexts,
        private ConversationService $conversations,
        private MessagingRealtime $realtime,
        private UsagePublisherInterface $usage,
    ) {}

    public function start(Authenticatable $author, ?string $title, array $handles, string $body): ConversationId
    {
        $writer = $this->writer($author);
        $refusal = $this->rule->writerRefusal($writer, $this->settings->openTo());
        if ($refusal !== null) {
            throw ConversationRefusedException::because($refusal);
        }

        $title = ConversationTitle::fromInput($title);
        $body = MessageBody::fromInput($body);

        $handles = array_values(array_unique(array_map(static fn (string $handle): string => strtolower(trim($handle)), $handles)));
        $people = count($handles) + 1;
        if ($people < MessagingRules::MIN_PARTICIPANTS || $people > MessagingRules::MAX_PARTICIPANTS) {
            throw ConversationRefusedException::because(ConversationRefusedException::PARTICIPANTS);
        }

        if ($this->startsLeft($writer) === 0) {
            throw ConversationRefusedException::because(ConversationRefusedException::DAILY_LIMIT);
        }

        $recipients = $this->people->recipients($writer, $handles);
        if ($recipients === null) {
            throw ConversationRefusedException::because(ConversationRefusedException::UNAVAILABLE_PEOPLE);
        }

        $writerId = (string) $writer->id;

        $id = DB::transaction(function () use ($writerId, $title, $body, $recipients): ConversationId {
            $this->takeStart($writerId);

            $now = Carbon::now();
            $conversation = MessagingConversationModel::query()->create([
                'kind' => ConversationKind::Free,
                'title' => $title?->value,
                'status' => ConversationStatus::Open,
                'last_number' => 1,
                'last_message_number' => 1,
                'last_activity_at' => $now,
                'created_by' => $writerId,
            ]);

            $own = null;
            foreach ([$writerId, ...$recipients] as $userId) {
                $participant = $this->addAccount($conversation->id, $userId, $now);
                $own ??= $participant;
            }

            MessagingEntryModel::query()->create([
                'conversation_id' => $conversation->id,
                'number' => 1,
                'kind' => EntryKind::Message,
                'participant_id' => $own->id,
                'author_user_id' => $writerId,
                'body' => $body->text,
                'created_at' => $now,
            ]);

            $this->reads->markRead($conversation->id, $writerId, 1);

            // A count: never the conversation, its title, its text or who takes part (core#945)
            $this->usage->record('core.conversation.started', ['kind' => 'free']);

            return ConversationId::fromString($conversation->id);
        });

        $this->notifyMessage($id->value, 1, $writerId);
        $this->realtime->entryCreated($id->value, 1);

        return $id;
    }

    public function post(Authenticatable $author, ConversationId $conversation, string $body): EntryDTO
    {
        $writer = $this->writer($author);
        $writerId = (string) $writer->id;
        $this->assertReadable($writerId, $conversation);
        $this->assertMayWrite($writerId, $conversation);

        $current = $this->readable($writerId, $conversation);
        $type = $current->kind === ConversationKind::Context ? (string) $current->context_type : null;
        $body = MessageBody::fromInput($body, $type === null ? MessagingRules::MAX_BODY_LENGTH : max(1, $this->contexts->maxBodyLength($type)));

        $caughtUp = false;
        $entry = DB::transaction(function () use ($writerId, $conversation, $body, $type, &$caughtUp): MessagingEntryModel {
            $row = $this->locked($conversation);
            // Leaving, being removed or leaving the party between the check and the lock
            $participant = $this->readers->readAs($writerId, $row->id);
            if (! $participant instanceof MessagingParticipantModel) {
                throw ConversationNotFoundException::make();
            }
            // Somebody else leaving between the check and the lock
            if ($this->readers->othersThan($writerId, $participant) === []) {
                throw ConversationRefusedException::because($type === null ? ConversationRefusedException::ALONE : ConversationRefusedException::NOBODY_TO_READ);
            }
            // Closed between the check and the lock (a module's close(), or its isOpen() turning false)
            if ($row->status === ConversationStatus::Closed
                || ($type !== null && $this->contexts->isOpen($type, (string) $row->context_id) !== true)) {
                throw ConversationRefusedException::because(ConversationRefusedException::CLOSED);
            }
            // Another message taking the last room between the check and the lock
            if ($type !== null && ConversationAccess::roomLeft($this->contexts->maxMessages($type), $row->id) === 0) {
                throw ConversationRefusedException::because(ConversationRefusedException::LIMIT);
            }

            // Whether the writer had read everything before writing: only then is the conversation
            // read up to the new message; messages of others they have not seen stay unread
            $caughtUp = $this->reads->readThrough($row->id, $writerId) >= $row->last_number;
            $now = Carbon::now();
            $number = $row->last_number + 1;
            $row->forceFill([
                'last_number' => $number,
                'last_message_number' => $number,
                'last_activity_at' => $now,
            ])->save();

            $entry = MessagingEntryModel::query()->create([
                'conversation_id' => $row->id,
                'number' => $number,
                'kind' => EntryKind::Message,
                'participant_id' => $participant->id,
                'author_user_id' => $writerId,
                'body' => $body->text,
                'created_at' => $now,
            ]);

            if ($caughtUp) {
                $this->reads->markRead($row->id, $writerId, $number);
            }

            return $entry;
        });

        $this->notifyMessage($entry->conversation_id, $entry->number, $writerId);
        $this->realtime->entryCreated($entry->conversation_id, $entry->number);
        $contextId = $type === null ? null : (string) $current->context_id;
        DB::afterCommit(static fn () => event(new ConversationEntryPosted($entry->conversation_id, $entry->number, $type, $contextId)));
        // Replying having read everything reads its notices in the writer's bell too
        if ($caughtUp) {
            $this->markNoticesRead($writerId, $entry->conversation_id);
        }

        return $this->presenter->present($writer, [$entry])[0];
    }

    public function postInContext(Authenticatable $author, string $type, string $contextId, string $body): EntryDTO
    {
        $writer = $this->writer($author);
        // The text first: a refused message never leaves an empty conversation behind
        MessageBody::fromInput($body, max(1, $this->contexts->maxBodyLength($type)));

        // Opening and writing go together: any refusal of the message takes the new conversation back
        return DB::transaction(function () use ($writer, $type, $contextId, $body): EntryDTO {
            $conversation = $this->conversations->openFor((string) $writer->id, $type, $contextId);

            return $this->post($writer, $conversation, $body);
        });
    }

    public function addPeople(Authenticatable $actor, ConversationId $conversation, array $handles): void
    {
        $writer = $this->writer($actor);
        $writerId = (string) $writer->id;
        $row = $this->readable($writerId, $conversation);

        if ($row->kind !== ConversationKind::Free) {
            throw ConversationRefusedException::because(ConversationRefusedException::NOT_FREE);
        }

        $refusal = $this->rule->writerRefusal($writer, $this->settings->openTo());
        if ($refusal !== null) {
            throw ConversationRefusedException::because($refusal);
        }

        // Adding somebody is what a conversation left alone needs, but filling it again is opening a
        // new one: it takes one of the day's starts, or leaving and refilling would get round them
        $refusal = $this->access->writeRefusal($writerId, $conversation);
        if ($refusal !== null && $refusal !== ConversationRefusedException::ALONE) {
            throw ConversationRefusedException::because($refusal);
        }
        $refills = $refusal === ConversationRefusedException::ALONE;
        if ($refills && $this->startsLeft($writer) === 0) {
            throw ConversationRefusedException::because(ConversationRefusedException::DAILY_LIMIT);
        }

        $handles = array_values(array_unique(array_map(static fn (string $handle): string => strtolower(trim($handle)), $handles)));
        if ($handles === []) {
            throw ConversationRefusedException::because(ConversationRefusedException::PARTICIPANTS);
        }

        $recipients = $this->people->recipients($writer, $handles);
        if ($recipients === null) {
            throw ConversationRefusedException::because(ConversationRefusedException::UNAVAILABLE_PEOPLE);
        }

        $last = DB::transaction(function () use ($writerId, $conversation, $recipients, $refills): int {
            if ($refills) {
                $this->takeStart($writerId);
            }

            $row = $this->locked($conversation);
            $current = $this->accountIds($row->id);
            if (! in_array($writerId, $current, true)) {
                throw ConversationNotFoundException::make();
            }

            if (array_intersect($recipients, $current) !== []) {
                throw ConversationRefusedException::because(ConversationRefusedException::ALREADY_IN);
            }

            if (count($current) + count($recipients) > MessagingRules::MAX_PARTICIPANTS) {
                throw ConversationRefusedException::because(ConversationRefusedException::FULL);
            }

            $now = Carbon::now();
            $own = $this->accountParticipant($row->id, $writerId);
            $number = $row->last_number;
            foreach ($recipients as $userId) {
                $this->addAccount($row->id, $userId, $now);
                $number++;
                MessagingEntryModel::query()->create([
                    'conversation_id' => $row->id,
                    'number' => $number,
                    'kind' => EntryKind::Added,
                    'participant_id' => $own?->id,
                    'author_user_id' => $writerId,
                    'subject_user_id' => $userId,
                    'created_at' => $now,
                ]);
                // They read it from the start, with nothing of it unread
                $this->reads->markRead($row->id, $userId, $number);
            }

            $row->forceFill(['last_number' => $number])->save();

            return $number;
        });
        $this->realtime->entryCreated($conversation->value, $last);

        // Each person added hears of it, after the commit
        Notification::send(
            UserModel::query()->whereKey($recipients)->get(),
            new ConversationAddedNotification($conversation->value, $writerId),
        );
    }

    public function leave(Authenticatable $actor, ConversationId $conversation): void
    {
        $userId = (string) $this->writer($actor)->id;
        $row = $this->readable($userId, $conversation);

        if ($row->kind !== ConversationKind::Free) {
            throw ConversationRefusedException::because(ConversationRefusedException::NOT_FREE);
        }

        $this->leaveAs($userId, $conversation);

        // Nothing of it stays unread in their bell (after the commit: a failing bell never undoes leaving)
        $this->markNoticesRead($userId, $conversation->value);
    }

    /**
     * Takes an account out of a free conversation: the others see a note, and the last one out
     * deletes it. Used by leaving and by anonymizing.
     */
    public function leaveAs(string $userId, ConversationId $conversation): void
    {
        $note = DB::transaction(function () use ($userId, $conversation): ?int {
            $row = MessagingConversationModel::query()->lockForUpdate()->find($conversation->value);
            if (! $row instanceof MessagingConversationModel) {
                return null;
            }

            $left = MessagingParticipantModel::query()
                ->where('conversation_id', $row->id)
                ->where('kind', ParticipantKind::Account->value)
                ->where('user_id', $userId)
                ->delete();
            $this->reads->forget($row->id, $userId);
            // Leaving twice (a second click, a race) leaves no second note
            if ($left === 0) {
                return null;
            }

            if ($this->accountIds($row->id) === []) {
                $row->delete();
                // Its notices and mutes would lead nowhere
                $this->mutes->forgetSubject(ConversationMailSubject::TYPE, $row->id);

                return 0;
            }

            $number = $row->last_number + 1;
            MessagingEntryModel::query()->create([
                'conversation_id' => $row->id,
                'number' => $number,
                'kind' => EntryKind::Left,
                'subject_user_id' => $userId,
                'created_at' => Carbon::now(),
            ]);
            $row->forceFill(['last_number' => $number])->save();

            return $number;
        });

        // The others see the note; whoever left sees the conversation go from their inbox
        if ($note > 0) {
            $this->realtime->entryCreated($conversation->value, $note, [$userId]);
        } elseif ($note === 0) {
            $this->realtime->inboxChanged([$userId]);
        }
    }

    public function deleteMessage(Authenticatable $actor, string $entryId): EntryDTO
    {
        $writer = $this->writer($actor);
        $writerId = (string) $writer->id;

        $entry = Str::isUuid($entryId) ? MessagingEntryModel::query()->find(strtolower($entryId)) : null;
        if (! $entry instanceof MessagingEntryModel) {
            throw ConversationNotFoundException::make();
        }

        $this->assertReadable($writerId, ConversationId::fromString($entry->conversation_id));

        if ($entry->kind !== EntryKind::Message
            || $entry->author_user_id !== $writerId
            || $entry->deleted_at !== null
            || $entry->hidden_at !== null) {
            throw ConversationRefusedException::because(ConversationRefusedException::NOT_OWN);
        }

        $entry->forceFill(['body' => null, 'deleted_at' => Carbon::now()])->save();
        $this->realtime->entryChanged($entry->conversation_id, $entry->number);

        return $this->presenter->present($writer, [$entry])[0];
    }

    public function markRead(Authenticatable $reader, ConversationId $conversation, int $through): void
    {
        $userId = (string) $this->writer($reader)->id;
        $row = $this->readable($userId, $conversation);

        $this->reads->markRead($row->id, $userId, max(0, min($through, $row->last_number)));
        // Reading the conversation reads its notices in the person's bell
        $this->markNoticesRead($userId, $row->id);
        // The envelope of the person's other tabs and devices follows
        $this->realtime->inboxChanged([$userId]);
    }

    public function startRefusal(Authenticatable $author): ?string
    {
        return $author instanceof UserModel
            ? $this->rule->writerRefusal($author, $this->settings->openTo())
            : ConversationRefusedException::BARRED;
    }

    public function startsLeft(Authenticatable $author): int
    {
        return max(0, MessagingRules::STARTS_PER_DAY - $this->startsSince((string) $author->getAuthIdentifier()));
    }

    /**
     * Counts one of the day's starts under the writer's `users` row lock, so two requests at once
     * never both get the fifth. Call it inside the transaction that opens or refills.
     */
    /**
     * Tell the readers about message $number once it is saved (a queued job, after the commit).
     */
    private function notifyMessage(string $conversationId, int $number, string $authorId): void
    {
        dispatch(new NotifyConversationEntryJob($conversationId, $number, $authorId))->afterCommit();
    }

    /**
     * A failing bell never costs reading or leaving the conversation.
     */
    private function markNoticesRead(string $userId, string $conversationId): void
    {
        try {
            $this->notices->markSubjectReadFor($userId, ConversationMailSubject::TYPE, $conversationId);
        } catch (Throwable $exception) {
            Log::warning('Could not mark the notices of a conversation as read.', [
                'conversation_id' => $conversationId,
                'user_id' => $userId,
                'exception' => $exception::class,
            ]);
        }
    }

    private function takeStart(string $userId): void
    {
        UserModel::query()->whereKey($userId)->lockForUpdate()->first(['id']);
        if ($this->startsSince($userId) >= MessagingRules::STARTS_PER_DAY) {
            throw ConversationRefusedException::because(ConversationRefusedException::DAILY_LIMIT);
        }

        DB::table('messaging_starts')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $userId,
            'created_at' => Carbon::now(),
        ]);
    }

    private function startsSince(string $userId): int
    {
        return DB::table('messaging_starts')
            ->where('user_id', $userId)
            ->where('created_at', '>', Carbon::now()->subHours(MessagingRules::STARTS_WINDOW_HOURS))
            ->count();
    }

    private function writer(Authenticatable $author): UserModel
    {
        if (! $author instanceof UserModel) {
            throw ConversationRefusedException::because(ConversationRefusedException::BARRED);
        }

        return $author;
    }

    private function assertReadable(string $userId, ConversationId $conversation): void
    {
        if (! $this->access->canRead($userId, $conversation)) {
            throw ConversationNotFoundException::make();
        }
    }

    private function readable(string $userId, ConversationId $conversation): MessagingConversationModel
    {
        $this->assertReadable($userId, $conversation);

        $row = MessagingConversationModel::query()->find($conversation->value);
        if (! $row instanceof MessagingConversationModel) {
            throw ConversationNotFoundException::make();
        }

        return $row;
    }

    private function assertMayWrite(string $userId, ConversationId $conversation): void
    {
        $refusal = $this->access->writeRefusal($userId, $conversation);
        if ($refusal !== null) {
            throw ConversationRefusedException::because($refusal);
        }
    }

    private function locked(ConversationId $conversation): MessagingConversationModel
    {
        $row = MessagingConversationModel::query()->lockForUpdate()->find($conversation->value);
        if (! $row instanceof MessagingConversationModel) {
            throw ConversationNotFoundException::make();
        }

        return $row;
    }

    private function addAccount(string $conversationId, string $userId, Carbon $now): MessagingParticipantModel
    {
        return MessagingParticipantModel::query()->create([
            'conversation_id' => $conversationId,
            'kind' => ParticipantKind::Account,
            'user_id' => $userId,
            'joined_at' => $now,
        ]);
    }

    private function accountParticipant(string $conversationId, string $userId): ?MessagingParticipantModel
    {
        return MessagingParticipantModel::query()
            ->where('conversation_id', $conversationId)
            ->where('kind', ParticipantKind::Account->value)
            ->where('user_id', $userId)
            ->first();
    }

    /**
     * @return list<string>
     */
    private function accountIds(string $conversationId): array
    {
        return array_values(MessagingParticipantModel::query()
            ->where('conversation_id', $conversationId)
            ->where('kind', ParticipantKind::Account->value)
            ->pluck('user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
