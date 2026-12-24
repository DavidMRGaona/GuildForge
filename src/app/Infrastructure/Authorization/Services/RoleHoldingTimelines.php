<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization\Services;

use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Authorization\Enums\RoleAuditEvent;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Reads when each account held a role (core#1022), from the role history, the roles held now and the
 * accounts themselves.
 */
final readonly class RoleHoldingTimelines
{
    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * Every account that holds or ever held the role, or the ones asked about, in two queries. An
     * account that no longer exists is not among them.
     *
     * @param  list<string>|null  $accountIds
     * @return array<string, array{timeline: RoleHoldingTimeline, bot: bool, anonymized: bool}>
     */
    public function of(string $roleId, DateTimeImmutable $now, ?array $accountIds = null): array
    {
        $entries = $this->entries($roleId, $accountIds);

        return array_map(
            fn (object $account): array => [
                'timeline' => $this->timeline($account, $entries[strtolower((string) $account->id)] ?? [], $now),
                'bot' => $account->bot_key !== null,
                'anonymized' => $account->anonymized_at !== null,
            ],
            $this->accounts($roleId, $accountIds),
        );
    }

    /**
     * From when on the history would say the same of everybody without some of its entries, which are about
     * to be deleted (core#1266); null when it would say the same always. What is told is compared, not
     * the dates of the entries: a role taken by hand leaves the days after its last entry unknown, and
     * without that entry they would pass for days without the role. A deactivated account is compared as if
     * it were restored too, since then everything it held counts again.
     *
     * @param  list<string>  $entryIds
     * @param  list<string>  $accountIds  the accounts they are about
     */
    public function sameWithoutSince(string $roleId, array $entryIds, array $accountIds, DateTimeImmutable $now): ?int
    {
        $entries = $this->entries($roleId, $accountIds);
        $gone = array_fill_keys($entryIds, true);
        $since = null;

        foreach ($this->accounts($roleId, $accountIds) as $id => $account) {
            $all = $entries[$id] ?? [];
            $left = array_values(array_filter($all, static fn (array $entry): bool => ! isset($gone[$entry['id']])));

            foreach ($account->deleted_at === null ? [false] : [false, true] as $restored) {
                $since = max($since, $this->timeline($account, $all, $now, $restored)->sameAsSince($this->timeline($account, $left, $now, $restored), $now->getTimestamp()));
            }
        }

        return $since;
    }

    /** A stored wall time read in the storage zone, as columns keep them */
    public function timestamp(mixed $stored): ?int
    {
        return is_string($stored) && $stored !== ''
            ? (new DateTimeImmutable($stored, $this->timezone->storageTimezone()))->getTimestamp()
            : null;
    }

    /**
     * @param  list<string>|null  $accountIds
     * @return array<string, list<array{id: string, at: int, given: bool}>> by account, oldest first
     */
    private function entries(string $roleId, ?array $accountIds): array
    {
        $entries = [];
        $history = RoleAuditEntryModel::query()
            ->where('role_id', $roleId)
            ->whereNotNull('user_id')
            ->whereIn('event', [RoleAuditEvent::Assigned->value, RoleAuditEvent::Removed->value])
            ->when($accountIds !== null, static fn (Builder $query): Builder => $query->whereIn('user_id', $accountIds))
            ->orderBy('created_at')
            // UUIDv7: the order of the entries written in the same second
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'user_id', 'event', 'created_at']);

        foreach ($history as $entry) {
            $entries[strtolower((string) $entry->user_id)][] = [
                'id' => (string) $entry->id,
                'at' => (int) $this->timestamp($entry->created_at),
                'given' => $entry->event === RoleAuditEvent::Assigned->value,
            ];
        }

        return $entries;
    }

    /**
     * @param  list<string>|null  $accountIds
     * @return array<string, object{id: string, bot_key: string|null, created_at: string|null, deleted_at: string|null, anonymized_at: string|null, held_role: string|null, held_since: string|null}>
     */
    private function accounts(string $roleId, ?array $accountIds): array
    {
        /** @var array<string, object{id: string, bot_key: string|null, created_at: string|null, deleted_at: string|null, anonymized_at: string|null, held_role: string|null, held_since: string|null}> */
        return UserModel::query()
            ->withBots()
            ->withTrashed()
            ->leftJoin('user_role', static fn (JoinClause $join): JoinClause => $join
                ->on('user_role.user_id', '=', 'users.id')
                ->where('user_role.role_id', $roleId))
            ->when(
                $accountIds !== null,
                static fn (Builder $query): Builder => $query->whereIn('users.id', $accountIds),
                static fn (Builder $query): Builder => $query->where(static fn (Builder $either): Builder => $either
                    ->whereNotNull('user_role.role_id')
                    ->orWhereIn('users.id', RoleAuditEntryModel::query()->select('user_id')->where('role_id', $roleId)->whereNotNull('user_id'))),
            )
            ->toBase()
            ->get(['users.id', 'users.bot_key', 'users.created_at', 'users.deleted_at', 'users.anonymized_at', 'user_role.role_id as held_role', 'user_role.created_at as held_since'])
            ->keyBy(static fn (object $account): string => strtolower((string) $account->id))
            ->all();
    }

    /**
     * @param  object{created_at: string|null, deleted_at: string|null, anonymized_at: string|null, held_role: string|null, held_since: string|null}  $account
     * @param  list<array{id: string, at: int, given: bool}>  $entries
     * @param  bool  $restored  as if the account were not deactivated
     */
    private function timeline(object $account, array $entries, DateTimeImmutable $now, bool $restored = false): RoleHoldingTimeline
    {
        $ends = array_filter(
            [$restored ? null : $this->timestamp($account->deleted_at), $this->timestamp($account->anonymized_at)],
            static fn (?int $end): bool => $end !== null,
        );

        return RoleHoldingTimeline::of(
            $entries,
            $account->held_role !== null,
            $this->timestamp($account->held_since),
            $this->timestamp($account->created_at),
            $ends === [] ? null : min($ends),
            $now->getTimestamp(),
        );
    }
}
