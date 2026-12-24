<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization\Services;

use App\Domain\Authorization\Enums\AssociationMembershipStatus;

/**
 * When one account held the association member role (core#1022), worked out from its entries in the
 * role history, what it holds now and when it was deactivated or anonymized. Instants are Unix
 * timestamps.
 *
 * The history has gaps: accounts that held the role before it started, and roles given or taken
 * without an entry (seeders, by hand). What the role held now settles is settled; what nothing
 * settles is Unknown, never «not a member». One gap leaves no trace at all: who held the role before
 * the history started and lost it without an entry looks like somebody who never held it.
 */
final readonly class RoleHoldingTimeline
{
    /**
     * @param  list<array{int, AssociationMembershipStatus}>  $changes  instant => status from then on, in order
     */
    private function __construct(
        private AssociationMembershipStatus $before,
        private array $changes,
    ) {}

    /**
     * @param  list<array{at: int, given: bool, ...}>  $entries  given or taken, oldest first
     * @param  int|null  $heldSince  when the role held now was given, null when not held or not known
     * @param  int|null  $createdAt  when the account was created
     * @param  int|null  $endedAt  when the account was deactivated or anonymized, whichever came first
     */
    public static function of(array $entries, bool $holdsNow, ?int $heldSince, ?int $createdAt, ?int $endedAt, int $now): self
    {
        $member = AssociationMembershipStatus::Member;
        $notMember = AssociationMembershipStatus::NotMember;
        $unknown = AssociationMembershipStatus::Unknown;

        // Taken first: it was held before. Given first, or no entry at all: it was not
        $before = $entries !== [] && ! $entries[0]['given'] ? $member : $notMember;
        $changes = [];

        foreach ($entries as $index => $entry) {
            // Followed by another one alike: it changed in between without an entry, nobody knows when
            $changes[] = [$entry['at'], match (true) {
                isset($entries[$index + 1]) && $entries[$index + 1]['given'] === $entry['given'] => $unknown,
                $entry['given'] => $member,
                default => $notMember,
            }];
        }

        $last = $entries === [] ? null : $entries[count($entries) - 1];
        $heldByEntries = $last !== null && $last['given'];

        if ($holdsNow && $heldByEntries && $heldSince !== null && $heldSince > $last['at']) {
            // The role held now was given after the last entry: it was lost in between
            $changes[] = [$last['at'], $unknown];
            $changes[] = [$heldSince, $member];
        }

        if ($holdsNow && ! $heldByEntries) {
            if ($heldSince !== null && ($last === null || $heldSince >= $last['at'])) {
                // Given without an entry, and the role held says when
                $changes[] = [$heldSince, $member];
            } else {
                // Given without an entry, nobody knows when: only now is certain
                if ($last === null) {
                    $before = $unknown;
                } else {
                    $changes[] = [$last['at'], $unknown];
                }
                $changes[] = [$now, $member];
            }
        }

        if (! $holdsNow && $heldByEntries) {
            // Taken without an entry, nobody knows when: only now is certain
            $changes[] = [$last['at'], $unknown];
            $changes[] = [$now, $notMember];
        }

        // Nobody held it before their account existed
        if ($before !== $notMember && $createdAt !== null && ($changes === [] || $createdAt <= $changes[0][0])) {
            $changes = [[$createdAt, $before], ...$changes];
            $before = $notMember;
        }

        if ($endedAt !== null) {
            $changes = array_values(array_filter($changes, static fn (array $change): bool => $change[0] < $endedAt));
            $changes[] = [$endedAt, $notMember];
        }

        return new self($before, $changes);
    }

    /** The status as a day ends, given the instant the next one starts */
    public function statusBefore(int $instant): AssociationMembershipStatus
    {
        $status = $this->before;

        foreach ($this->changes as [$at, $next]) {
            if ($at >= $instant) {
                break;
            }

            $status = $next;
        }

        return $status;
    }

    /**
     * Since when it says the same as another one; null when it always does. Two that differ to this day
     * say the same from now on at the earliest.
     */
    public function sameAsSince(self $other, int $now): ?int
    {
        if ($this->statusBefore(PHP_INT_MAX) !== $other->statusBefore(PHP_INT_MAX)) {
            return $now;
        }

        $instants = array_unique([...array_column($this->changes, 0), ...array_column($other->changes, 0)]);
        rsort($instants);

        foreach ($instants as $at) {
            if ($this->statusBefore($at) !== $other->statusBefore($at)) {
                return $at;
            }
        }

        return null;
    }

    /**
     * @return list<int> the instants it changed at, from one instant and before another
     */
    public function changesBetween(int $from, int $before): array
    {
        return array_values(array_filter(
            array_column($this->changes, 0),
            static fn (int $at): bool => $at >= $from && $at < $before,
        ));
    }
}
