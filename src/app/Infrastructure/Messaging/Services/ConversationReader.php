<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\DTOs\ConversationSummaryDTO;
use App\Application\Messaging\DTOs\EntryPageDTO;
use App\Application\Messaging\DTOs\InboxPageDTO;
use App\Application\Messaging\DTOs\PersonDTO;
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
 * A person's inbox and threads. The inbox lists the conversations the person reads: as a participant
 * account or as a member now of a participant party (core#905). A conversation has something unread
 * when a message lies past the person's read mark that neither they nor their own party signed.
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
        private ConversationReaders $readers,
        private ConversationContexts $contexts,
        private ConversationParties $parties,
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
        /** @var list<object{id: string, kind: string, title: string|null, context_type: string|null, context_id: string|null, last_activity_at: string|null, last_message_number: int|string}> $rows */
        $rows = $query
            ->select(['c.id', 'c.kind', 'c.title', 'c.context_type', 'c.context_id', 'c.last_activity_at', 'c.last_message_number'])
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
        $query = DB::table('messaging_participants as p');
        $this->readers->whereReadBy($query, (string) $viewer->getAuthIdentifier(), 'p');

        return $query->exists();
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

        $writesAs = $this->readers->readAs($userId, $row->id);
        $otherRows = array_values(MessagingParticipantModel::query()
            ->where('conversation_id', $row->id)
            ->where('id', '!=', $writesAs?->id)
            ->orderBy('joined_at')
            ->get()
            ->all());

        $refusal = $this->access->writeRefusal($userId, $conversation);
        $first = $entries->first();
        $isContext = $row->kind === ConversationKind::Context;
        $type = (string) $row->context_type;
        $described = $isContext ? $this->contexts->describe($type, (string) $row->context_id, $userId) : null;

        return new ThreadDTO(
            id: $row->id,
            kind: $row->kind->value,
            title: $isContext ? ($described->title ?? (string) __('messaging.context.unavailable')) : $row->title,
            others: $this->others($viewer, $otherRows),
            entries: $this->presenter->present($viewer, $entries),
            hasOlder: $first instanceof MessagingEntryModel && $first->number > 1,
            lastNumber: $row->last_number,
            write: new WriteStateDTO($refusal === null, $refusal, $isContext ? $this->contexts->maxBodyLength($type) : MessagingRules::MAX_BODY_LENGTH),
            canManagePeople: $row->kind === ConversationKind::Free,
            contextLabel: $isContext ? $this->contexts->label($type) : null,
            contextUrl: $described?->url,
            closedReason: $isContext && $row->closed_reason !== null ? $this->contexts->closedReasonLabel($type, $row->closed_reason) : null,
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
            // Through an EXISTS, so a person in two parties of one conversation sees it once
            ->whereExists(function (Builder $participants) use ($userId): void {
                $participants->selectRaw('1')
                    ->from('messaging_participants as p')
                    ->whereColumn('p.conversation_id', 'c.id');
                $this->readers->whereReadBy($participants, $userId, 'p');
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
            })
            // What the person's own party signed is theirs too (core#905)
            ->when($this->readers->partiesByType($userId), static function (Builder $query, array $parties): void {
                $query->whereNotExists(static function (Builder $signed) use ($parties): void {
                    $signed->selectRaw('1')
                        ->from('messaging_participants as sp')
                        ->whereColumn('sp.id', 'm.participant_id')
                        ->where('sp.kind', ParticipantKind::Party->value)
                        ->where(static function (Builder $own) use ($parties): void {
                            foreach ($parties as $type => $ids) {
                                $own->orWhere(static fn (Builder $party) => $party->where('sp.party_type', $type)->whereIn('sp.party_id', $ids));
                            }
                        });
                });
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
     * @param  list<object{id: string, kind: string, title: string|null, context_type: string|null, context_id: string|null, last_activity_at: string|null, last_message_number: int|string, has_unread?: int|string}>  $rows
     * @return list<ConversationSummaryDTO>
     */
    private function summaries(Authenticatable $viewer, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $userId = (string) $viewer->getAuthIdentifier();
        $ids = array_map(static fn (object $row): string => (string) $row->id, $rows);

        /** @var array<string, list<MessagingParticipantModel>> $others conversation id => participants on other sides, by joining order */
        $others = [];
        /** @var array<string, true> $ownRows participant rows the person reads through */
        $ownRows = [];
        $ownParties = $this->readers->partiesByType($userId);
        MessagingParticipantModel::query()
            ->whereIn('conversation_id', $ids)
            ->orderBy('joined_at')
            ->get()
            ->each(function (MessagingParticipantModel $participant) use (&$others, &$ownRows, $userId, $ownParties): void {
                $own = $participant->kind === ParticipantKind::Account
                    ? $participant->user_id === $userId
                    : in_array((string) $participant->party_id, $ownParties[(string) $participant->party_type] ?? [], true);
                if ($own) {
                    $ownRows[$participant->id] = true;
                } else {
                    $others[$participant->conversation_id][] = $participant;
                }
            });

        $named = [];
        foreach ($others as $list) {
            foreach (array_slice($list, 0, self::PEOPLE_IN_ROW) as $participant) {
                if ($participant->kind === ParticipantKind::Account && $participant->user_id !== null) {
                    $named[] = $participant->user_id;
                }
            }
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
            ->get(['conversation_id', 'number', 'participant_id', 'author_user_id', 'body', 'deleted_at', 'hidden_at'])
            ->each(function (MessagingEntryModel $entry) use (&$last): void {
                $last[$entry->conversation_id] = $entry;
            });

        return array_map(function (object $row) use ($others, $people, $last, $userId, $ownRows): ConversationSummaryDTO {
            $id = (string) $row->id;
            $list = $others[$id] ?? [];
            $message = $last[$id] ?? null;
            [$preview, $state] = $this->preview($message);

            $isContext = $row->kind === ConversationKind::Context->value;
            $type = (string) $row->context_type;

            return new ConversationSummaryDTO(
                id: $id,
                kind: (string) $row->kind,
                title: $isContext
                    ? ($this->contexts->describe($type, (string) $row->context_id, $userId)->title ?? (string) __('messaging.context.unavailable'))
                    : $row->title,
                people: array_map(fn (MessagingParticipantModel $other): string => $this->nameOf($other, $people), array_slice($list, 0, self::PEOPLE_IN_ROW)),
                morePeople: max(0, count($list) - self::PEOPLE_IN_ROW),
                preview: $preview,
                previewState: $state,
                // One's own, or one's party's (core#905)
                previewMine: $message instanceof MessagingEntryModel
                    && ($message->author_user_id === $userId || isset($ownRows[(string) $message->participant_id])),
                lastActivityAt: $row->last_activity_at === null ? null : Carbon::parse($row->last_activity_at)->toIso8601String(),
                unread: (int) ($row->has_unread ?? 0) > 0,
                contextLabel: $isContext ? $this->contexts->label($type) : null,
            );
        }, $rows);
    }

    /**
     * The other participants as people: accounts by their public name, parties by their label.
     *
     * @param  list<MessagingParticipantModel>  $rows
     * @return list<PersonDTO>
     */
    private function others(Authenticatable $viewer, array $rows): array
    {
        $accounts = array_values(array_filter(array_map(
            static fn (MessagingParticipantModel $row): ?string => $row->kind === ParticipantKind::Account ? $row->user_id : null,
            $rows,
        )));
        $people = $this->people->describe($viewer, $accounts);

        return array_map(fn (MessagingParticipantModel $row): PersonDTO => $row->kind === ParticipantKind::Account
            ? ($people[(string) $row->user_id] ?? $this->people->erased())
            : $this->party($row), $rows);
    }

    /**
     * @param  array<string, PersonDTO>  $people
     */
    private function nameOf(MessagingParticipantModel $row, array $people): string
    {
        return $row->kind === ParticipantKind::Account
            ? ($people[(string) $row->user_id] ?? $this->people->erased())->name
            : $this->party($row)->name;
    }

    /**
     * A party as the other side sees it: its label, no avatar and no profile.
     */
    private function party(MessagingParticipantModel $row): PersonDTO
    {
        $label = $this->parties->label((string) $row->party_type, (string) $row->party_id);

        return new PersonDTO($label ?? (string) __('messaging.context.party_unavailable'), null, null);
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
