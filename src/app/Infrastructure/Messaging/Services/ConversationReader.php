<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\DTOs\ConversationSummaryDTO;
use App\Application\Messaging\DTOs\EntryPageDTO;
use App\Application\Messaging\DTOs\InboxPageDTO;
use App\Application\Messaging\DTOs\ThreadDTO;
use App\Application\Messaging\DTOs\WriteStateDTO;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\EntryKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A person's inbox and threads. The inbox lists the conversations where the person is a participant
 * account (parties join with core#905); a conversation has something unread when a message of
 * somebody else lies past the person's read mark.
 */
final readonly class ConversationReader implements ConversationReaderInterface
{
    /** Characters of the last message shown in the inbox */
    public const int PREVIEW_LENGTH = 140;

    /** Other participants named in an inbox row */
    public const int PEOPLE_IN_ROW = 3;

    public function __construct(
        private ConversationAccessInterface $access,
        private EntryPresenter $presenter,
        private MessagingPeopleDirectory $people,
    ) {}

    public function inbox(Authenticatable $viewer, int $page, bool $onlyUnread): InboxPageDTO
    {
        $userId = (string) $viewer->getAuthIdentifier();
        $page = max(1, $page);
        $perPage = MessagingRules::INBOX_PER_PAGE;

        $query = $this->conversationsOf($userId);
        if ($onlyUnread) {
            $this->whereUnread($query, $userId);
        }

        $total = (clone $query)->count();

        $unreadExpression = $this->unreadSubquery($userId);
        /** @var list<object{id: string, kind: string, title: string|null, last_activity_at: string|null, last_message_number: int|string}> $rows */
        $rows = $query
            ->select(['c.id', 'c.kind', 'c.title', 'c.last_activity_at', 'c.last_message_number'])
            ->selectSub($unreadExpression, 'has_unread')
            ->orderByDesc('c.last_activity_at')
            ->orderByDesc('c.id')
            ->forPage($page, $perPage)
            ->get()
            ->all();

        return new InboxPageDTO($this->summaries($viewer, $rows), $total, $page, $perPage);
    }

    public function unreadCount(Authenticatable $viewer): int
    {
        $userId = (string) $viewer->getAuthIdentifier();
        $query = $this->conversationsOf($userId);
        $this->whereUnread($query, $userId);

        return $query->count();
    }

    public function readsAny(Authenticatable $viewer): bool
    {
        return MessagingParticipantModel::query()
            ->where('kind', ParticipantKind::Account->value)
            ->where('user_id', (string) $viewer->getAuthIdentifier())
            ->exists();
    }

    public function thread(Authenticatable $viewer, ConversationId $conversation): ThreadDTO
    {
        $userId = (string) $viewer->getAuthIdentifier();
        $row = $this->readable($userId, $conversation);

        $entries = MessagingEntryModel::query()
            ->where('conversation_id', $row->id)
            ->where('number', '>', $row->last_number - MessagingRules::ENTRIES_PER_PAGE)
            ->orderBy('number')
            ->get();

        $otherIds = array_values(MessagingParticipantModel::query()
            ->where('conversation_id', $row->id)
            ->where('kind', ParticipantKind::Account->value)
            ->where('user_id', '!=', $userId)
            ->orderBy('joined_at')
            ->pluck('user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
        $people = $this->people->describe($viewer, $otherIds);

        $refusal = $this->access->writeRefusal($userId, $conversation);
        $first = $entries->first();

        return new ThreadDTO(
            id: $row->id,
            kind: $row->kind->value,
            title: $row->title,
            others: array_map(fn (string $id) => $people[$id] ?? $this->people->erased(), $otherIds),
            entries: $this->presenter->present($viewer, $entries),
            hasOlder: $first instanceof MessagingEntryModel && $first->number > 1,
            lastNumber: $row->last_number,
            write: new WriteStateDTO($refusal === null, $refusal, MessagingRules::MAX_BODY_LENGTH),
            canManagePeople: $row->kind === ConversationKind::Free,
        );
    }

    public function entries(Authenticatable $viewer, ConversationId $conversation, ?int $before, ?int $after): EntryPageDTO
    {
        $row = $this->readable((string) $viewer->getAuthIdentifier(), $conversation);

        $query = MessagingEntryModel::query()->where('conversation_id', $row->id);
        if ($after !== null) {
            $entries = $query->where('number', '>', max(0, $after))
                ->orderBy('number')
                ->limit(MessagingRules::ENTRIES_PER_PAGE)
                ->get();
        } else {
            $entries = $query->where('number', '<', $before ?? $row->last_number + 1)
                ->orderByDesc('number')
                ->limit(MessagingRules::ENTRIES_PER_PAGE)
                ->get()
                ->reverse()
                ->values();
        }

        $first = $entries->first();
        // What came after a number says nothing about older entries
        $hasOlder = $after === null && $first instanceof MessagingEntryModel && $first->number > 1;

        return new EntryPageDTO($this->presenter->present($viewer, $entries), $hasOlder, $row->last_number);
    }

    private function readable(string $userId, ConversationId $conversation): MessagingConversationModel
    {
        if (! $this->access->canRead($userId, $conversation)) {
            throw ConversationNotFoundException::make();
        }

        $row = MessagingConversationModel::query()->find($conversation->value);
        if (! $row instanceof MessagingConversationModel) {
            throw ConversationNotFoundException::make();
        }

        return $row;
    }

    /**
     * The conversations the person reads, aliased `c`, with their read mark joined as `r`.
     */
    private function conversationsOf(string $userId): Builder
    {
        return DB::table('messaging_conversations as c')
            ->join('messaging_participants as p', function ($join) use ($userId): void {
                $join->on('p.conversation_id', '=', 'c.id')
                    ->where('p.kind', '=', ParticipantKind::Account->value)
                    ->where('p.user_id', '=', $userId);
            })
            ->leftJoin('messaging_reads as r', function ($join) use ($userId): void {
                $join->on('r.conversation_id', '=', 'c.id')
                    ->where('r.user_id', '=', $userId);
            });
    }

    private function whereUnread(Builder $query, string $userId): void
    {
        $query->whereRaw('c.last_message_number > COALESCE(r.read_through, 0)')
            ->whereExists($this->unreadMessages($userId));
    }

    /**
     * Messages of others past the person's read mark, for the conversation `c` read through `r`.
     */
    private function unreadMessages(string $userId): Builder
    {
        return DB::table('messaging_entries as m')
            ->selectRaw('1')
            ->whereColumn('m.conversation_id', 'c.id')
            ->where('m.kind', EntryKind::Message->value)
            ->whereRaw('m.number > COALESCE(r.read_through, 0)')
            ->where(function (Builder $author) use ($userId): void {
                $author->whereNull('m.author_user_id')->orWhere('m.author_user_id', '!=', $userId);
            });
    }

    /**
     * How many of those there are, as a column (portable where EXISTS is not).
     */
    private function unreadSubquery(string $userId): Builder
    {
        return $this->unreadMessages($userId)->select(DB::raw('COUNT(*)'));
    }

    /**
     * @param  list<object{id: string, kind: string, title: string|null, last_activity_at: string|null, last_message_number: int|string, has_unread?: int|string}>  $rows
     * @return list<ConversationSummaryDTO>
     */
    private function summaries(Authenticatable $viewer, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $userId = (string) $viewer->getAuthIdentifier();
        $ids = array_map(static fn (object $row): string => (string) $row->id, $rows);

        /** @var array<string, list<string>> $others conversation id => other participants, by joining order */
        $others = [];
        MessagingParticipantModel::query()
            ->whereIn('conversation_id', $ids)
            ->where('kind', ParticipantKind::Account->value)
            ->where('user_id', '!=', $userId)
            ->orderBy('joined_at')
            ->get(['conversation_id', 'user_id'])
            ->each(function (MessagingParticipantModel $participant) use (&$others): void {
                $others[$participant->conversation_id][] = (string) $participant->user_id;
            });

        $named = [];
        foreach ($others as $list) {
            $named = [...$named, ...array_slice($list, 0, self::PEOPLE_IN_ROW)];
        }
        $people = $this->people->describe($viewer, $named);

        /** @var array<string, MessagingEntryModel> $last conversation id => its last message */
        $last = [];
        MessagingEntryModel::query()
            ->where(function ($query) use ($rows): void {
                foreach ($rows as $row) {
                    $query->orWhere(function ($pair) use ($row): void {
                        $pair->where('conversation_id', $row->id)->where('number', (int) $row->last_message_number);
                    });
                }
            })
            ->get(['conversation_id', 'number', 'author_user_id', 'body', 'deleted_at', 'hidden_at'])
            ->each(function (MessagingEntryModel $entry) use (&$last): void {
                $last[$entry->conversation_id] = $entry;
            });

        return array_map(function (object $row) use ($others, $people, $last, $userId): ConversationSummaryDTO {
            $id = (string) $row->id;
            $list = $others[$id] ?? [];
            $message = $last[$id] ?? null;
            [$preview, $state] = $this->preview($message);

            return new ConversationSummaryDTO(
                id: $id,
                kind: (string) $row->kind,
                title: $row->title,
                people: array_map(fn (string $other): string => ($people[$other] ?? $this->people->erased())->name, array_slice($list, 0, self::PEOPLE_IN_ROW)),
                morePeople: max(0, count($list) - self::PEOPLE_IN_ROW),
                preview: $preview,
                previewState: $state,
                previewMine: $message?->author_user_id === $userId,
                lastActivityAt: $row->last_activity_at === null ? null : Carbon::parse($row->last_activity_at)->toIso8601String(),
                unread: (int) ($row->has_unread ?? 0) > 0,
            );
        }, $rows);
    }

    /**
     * @return array{0: string|null, 1: string}
     */
    private function preview(?MessagingEntryModel $message): array
    {
        if (! $message instanceof MessagingEntryModel) {
            return [null, ConversationSummaryDTO::PREVIEW_NONE];
        }

        if ($message->hidden_at !== null) {
            return [null, ConversationSummaryDTO::PREVIEW_HIDDEN];
        }

        if ($message->deleted_at !== null || $message->body === null) {
            return [null, ConversationSummaryDTO::PREVIEW_DELETED];
        }

        $line = trim((string) preg_replace('/\s+/u', ' ', $message->body));

        return [mb_strlen($line) > self::PREVIEW_LENGTH ? rtrim(mb_substr($line, 0, self::PREVIEW_LENGTH - 1)).'…' : $line, ConversationSummaryDTO::PREVIEW_SHOWN];
    }
}
