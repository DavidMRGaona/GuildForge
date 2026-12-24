<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization\Services;

use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Authorization\Enums\RoleAuditEvent;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the old entries of the role history (core#1266), and only this does. The last entry about a role
 * somebody still holds stays, whatever its age: it is what explains the role. When it says the role was
 * taken, it was given again by hand, and without it the entry of the next time it is taken would pass for
 * the end of a role held all along.
 *
 * That history also says who was a member of the association in the past (AssociationRoleHistory), so
 * each batch writes down, in its own transaction, since when it can still tell it of each role
 * (`roles.history_known_since`): what a deleted entry said becomes unknown, never «not a member». It is
 * not worked out from the period in force: one made longer later does not bring anything back.
 */
final readonly class RoleHistoryPruner
{
    public const int BATCH = 500;

    private const array HOLDING_EVENTS = [RoleAuditEvent::Assigned->value, RoleAuditEvent::Removed->value];

    public function __construct(
        private RoleHoldingTimelines $timelines,
        private TimezoneServiceInterface $timezone,
    ) {}

    /** @return int how many entries were deleted */
    public function prune(DateTimeImmutable $before): int
    {
        $deleted = 0;

        do {
            [$read, $gone] = DB::transaction(fn (): array => $this->pruneBatch($before));
            $deleted += $gone;
        } while ($read === self::BATCH);

        return $deleted;
    }

    /** @return array{int, int} how many entries it read, and how many of them it deleted: another run may get there first */
    private function pruneBatch(DateTimeImmutable $before): array
    {
        /** @var Collection<int, object{id: string, user_id: string|null, role_id: string|null, event: string}> $entries */
        $entries = RoleAuditEntryModel::query()
            ->where('created_at', '<', $this->timezone->toStorage($before))
            ->whereNot($this->isTheLastOfARoleStillHeld(...))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::BATCH)
            ->toBase()
            ->get(['id', 'user_id', 'role_id', 'event']);

        if ($entries->isEmpty()) {
            return [0, 0];
        }

        // Where the history starts, for the roles that never lost an entry: about to be forgotten
        RoleModel::query()->toBase()->whereNull('history_known_since')->update(['history_known_since' => RoleAuditEntryModel::query()->toBase()->min('created_at')]);

        $now = now()->toImmutable();
        $holdings = $entries->filter(static fn (object $entry): bool => $entry->user_id !== null
            && $entry->role_id !== null
            && in_array($entry->event, self::HOLDING_EVENTS, true));

        foreach ($holdings->groupBy('role_id') as $roleId => $ofRole) {
            $since = $this->timelines->sameWithoutSince(
                (string) $roleId,
                array_values($ofRole->map(static fn (object $entry): string => $entry->id)->all()),
                array_values($ofRole->map(static fn (object $entry): string => strtolower((string) $entry->user_id))->unique()->all()),
                $now,
            );

            if ($since !== null) {
                $known = $this->timezone->toStorage($now->setTimestamp($since));
                RoleModel::query()->toBase()->where('id', $roleId)->where('history_known_since', '<', $known)->update(['history_known_since' => $known]);
            }
        }

        return [$entries->count(), RoleAuditEntryModel::query()->whereKey($entries->pluck('id')->all())->delete()];
    }

    /**
     * The last entry of an account about a role it holds.
     *
     * @param  Builder<RoleAuditEntryModel>  $query
     */
    private function isTheLastOfARoleStillHeld(Builder $query): void
    {
        $query
            ->whereIn('event', self::HOLDING_EVENTS)
            ->whereExists(static fn (QueryBuilder $held): QueryBuilder => $held
                ->from('user_role')
                ->whereColumn('user_role.user_id', 'role_audit_log.user_id')
                ->whereColumn('user_role.role_id', 'role_audit_log.role_id'))
            ->whereNotExists(static fn (QueryBuilder $later): QueryBuilder => $later
                ->from('role_audit_log as later')
                ->whereColumn('later.user_id', 'role_audit_log.user_id')
                ->whereColumn('later.role_id', 'role_audit_log.role_id')
                ->whereIn('later.event', self::HOLDING_EVENTS)
                ->where(static fn (QueryBuilder $after): QueryBuilder => $after
                    ->whereColumn('later.created_at', '>', 'role_audit_log.created_at')
                    ->orWhere(static fn (QueryBuilder $same): QueryBuilder => $same
                        ->whereColumn('later.created_at', 'role_audit_log.created_at')
                        ->whereColumn('later.id', '>', 'role_audit_log.id'))));
    }
}
