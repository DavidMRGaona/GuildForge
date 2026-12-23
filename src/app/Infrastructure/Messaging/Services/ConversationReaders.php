<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use Illuminate\Database\Query\Builder;

/**
 * Who reads a conversation (core#905): each participant account, and each member now of each
 * participant party. The one place that turns participants into readers, for access, the inbox,
 * notices and the thread.
 */
final readonly class ConversationReaders
{
    public function __construct(
        private ConversationParties $parties,
    ) {}

    /**
     * The participant the person reads and writes as: their own account row, else the first party
     * they are a member of now; null when they do not read it.
     */
    public function readAs(string $userId, string $conversationId): ?MessagingParticipantModel
    {
        return array_first($this->readAsIn($userId, [$conversationId]));
    }

    /**
     * readAs() for many conversations at once, with one query; those the person does not read are
     * left out.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, MessagingParticipantModel> by conversation id, in lower case
     */
    public function readAsIn(string $userId, array $conversationIds): array
    {
        $userId = strtolower($userId);
        $rows = MessagingParticipantModel::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where(static fn ($query) => $query
                ->where(static fn ($account) => $account->where('kind', ParticipantKind::Account->value)->where('user_id', $userId))
                ->orWhere('kind', ParticipantKind::Party->value))
            ->orderBy('joined_at')
            ->get();

        $readAs = [];
        foreach ($rows->groupBy('conversation_id') as $conversationId => $participants) {
            $row = $participants->first(static fn (MessagingParticipantModel $row): bool => $row->kind === ParticipantKind::Account)
                ?? $participants->first(fn (MessagingParticipantModel $row): bool => $row->kind === ParticipantKind::Party
                    && $this->parties->isMember($userId, (string) $row->party_type, (string) $row->party_id));

            if ($row instanceof MessagingParticipantModel) {
                $readAs[(string) $conversationId] = $row;
            }
        }

        return $readAs;
    }

    /**
     * Every reader now, each once.
     *
     * @return list<string>
     */
    public function readers(string $conversationId): array
    {
        $readers = [];
        foreach ($this->participants($conversationId) as $row) {
            foreach ($this->accountsOf($row) as $userId) {
                $readers[$userId] = true;
            }
        }

        return array_keys($readers);
    }

    /**
     * The readers on the other sides from the writer's: neither the writer nor, when they write as a
     * party, the other members of that party.
     *
     * @return list<string>
     */
    public function othersThan(string $writerId, MessagingParticipantModel $writesAs): array
    {
        $own = $writesAs->kind === ParticipantKind::Party ? $this->accountsOf($writesAs) : [];
        $own[] = strtolower($writerId);

        return array_values(array_diff($this->readers($writesAs->conversation_id), $own));
    }

    /**
     * The accounts a participant row stands for now: the account, or the party's members.
     *
     * @return list<string>
     */
    public function accountsOf(MessagingParticipantModel $row): array
    {
        if ($row->kind === ParticipantKind::Account) {
            return $row->user_id === null ? [] : [strtolower($row->user_id)];
        }

        return $this->parties->members((string) $row->party_type, (string) $row->party_id);
    }

    public function refOf(MessagingParticipantModel $row): ?ParticipantRef
    {
        return $row->kind === ParticipantKind::Account
            ? ($row->user_id === null ? null : ParticipantRef::tryFromString('account:'.$row->user_id))
            : ParticipantRef::tryFromString('party:'.$row->party_type.':'.$row->party_id);
    }

    /**
     * Narrows a query of participants (`$alias`) to the rows the person reads through: their account
     * and every party they are a member of now.
     */
    public function whereReadBy(Builder $query, string $userId, string $alias): void
    {
        $userId = strtolower($userId);
        $parties = $this->parties->partiesOf($userId);

        $query->where(function (Builder $rows) use ($userId, $parties, $alias): void {
            $rows->where(static fn (Builder $account) => $account
                ->where($alias.'.kind', ParticipantKind::Account->value)
                ->where($alias.'.user_id', $userId));

            foreach ($this->byType($parties) as $type => $ids) {
                $rows->orWhere(static fn (Builder $party) => $party
                    ->where($alias.'.kind', ParticipantKind::Party->value)
                    ->where($alias.'.party_type', $type)
                    ->whereIn($alias.'.party_id', $ids));
            }
        });
    }

    /**
     * The person's parties now, grouped by type.
     *
     * @return array<string, list<string>>
     */
    public function partiesByType(string $userId): array
    {
        return $this->byType($this->parties->partiesOf($userId));
    }

    /**
     * @param  list<ParticipantRef>  $parties
     * @return array<string, list<string>>
     */
    private function byType(array $parties): array
    {
        $byType = [];
        foreach ($parties as $party) {
            $byType[(string) $party->partyType][] = $party->id;
        }

        return $byType;
    }

    /**
     * @return iterable<MessagingParticipantModel>
     */
    private function participants(string $conversationId): iterable
    {
        return MessagingParticipantModel::query()->where('conversation_id', $conversationId)->get();
    }
}
