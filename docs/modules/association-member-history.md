# Association member history

An activity report tells members from non-members **on the day of each activity**, and how many members the association had at the start of the year, joined, left and had at its close. A module can neither read the members module nor the role tables. This contract answers both questions with the same idea of a member as the [association member count](./association-member-count.md), which only counts today. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | Hook | What it gives |
|----------|------|---------------|
| `AssociationMemberHistoryProviderInterface` | `registerAssociationMemberHistoryProvider()` | What the module's members register knows about a day or a period |
| `AssociationMemberHistoryInterface` (to use, not to implement) | — | Which accounts were members on a day, and the movement of a period, from the register or the role, failing closed |

The provider lives in `App\Application\Authorization\Contracts`, the reader in `App\Application\Authorization\Services`, the results in `App\Application\Authorization\DTOs`, `MembershipDay`, `MembershipPeriod` and `AgeBands` in `App\Domain\Authorization\ValueObjects`, and the enums and the exception in `App\Domain\Authorization\Enums` and `…\Exceptions`.

## What the words mean

- **A day** is a calendar day of the display zone. Somebody is a member on a day when they are one as that day ends, or now when it is today.
- **Opening**: the members of the day before the period. The close of a year is the start of the next.
- **Joined**: who was not a member at the start and was one some day of the period.
- **Left**: who was a member at the start or some day of the period and is not at its close.
- **Closing**: the members of the last day of the period.

Each person counts once at most in each figure, and they always add up: opening + joined − left = closing. Somebody who joins and leaves within the period is one of each. Somebody who renews late, and is a member at the start and at the close, is neither.

## Reading the history

```php
$day = MembershipDay::of($this->timezone->toDisplay($activity->startsAt));
$answer = $this->memberHistory->membersOn($day, $accountIds);

foreach ($accountIds as $id) {
    match ($answer->statusOf($id)) {
        AssociationMembershipStatus::Member => $members++,
        AssociationMembershipStatus::NotMember => $nonMembers++,
        AssociationMembershipStatus::Unknown => $noData++,
    };
}

$year = new MembershipPeriod(MembershipDay::fromString('2026-01-01'), MembershipDay::fromString('2026-12-31'));
$movement = $this->memberHistory->movement($year, AgeBands::startingAt(0, 14, 31));
```

`membersOn()` takes 500 accounts at most (`MAX_ACCOUNTS`): more throws `InvalidArgumentException`, so split a longer list. It makes a constant number of queries per call.

`movement()` returns a `MemberMovementDTO`:

- `isMovementKnown()`: opening, joined and left are known, all three. `isClosingKnown()`: the closing is, maybe alone, which is enough for a report that only needs the members at the close.
- `closingDay`: the last day of the period, or **today while it has not ended**. Show it.
- `closingByAge`: the closing split into the bands asked for, plus `withoutBirthDate`. They add up to the closing. Only a register can give it: from the role it is always `null`.

Both answers carry:

- `source`: `AssociationMemberCountSource::Register` or `::Role`, or `null` when nobody could be asked.
- `approximate`: whether what it says may differ from what really was. Say so next to the figure.
- `gap`: why something is not known, to explain it. In a movement it is `null` when every figure is known. In `membersOn()` it is only set when **nothing** is known that day: it is `null` while some accounts alone are `Unknown`, so always read the status of each account.

| `MemberHistoryGap` | Meaning |
|---|---|
| `NotConfigured` | No register and no usable association member role |
| `RegisterWithoutHistory` | A module counts today's members but offers no history. The role never answers for it |
| `BeforeHistory` | The day is older than what the register or the role history can tell |
| `FutureDay` | The day has not come yet |
| `UntraceableAccounts` | Somebody's role was given or taken by hand, with no trace of when |

**Unknown is not «not a member» and `null` is not 0.** Show them apart.

A fault is something else: `AssociationMemberHistoryUnavailableException`, without a cause. The provider threw, cannot be built, has a rival or broke the contract, or the core's tables could not be read. Keep the figures of an earlier answer and say it could not be read. It never falls back to the role.

**Only totals leave this contract.** Never show, store or log which account was a member. `AccountMembershipsDTO` hides the accounts when dumped and refuses to be serialized or turned into JSON: a queued job asks again.

## Without a members register: the role

This is also what it answers when the module that kept the register stops running. Who must not take that for a no, because what comes next cannot be undone, asks `MembersRegisterMemoryInterface::isMissing()` first (core#1260), as the core does before deactivating the [accounts nobody uses](./personal-data.md#who-is-a-member).

The reader uses the configured association member role and the role history (`role_audit_log`), and leaves out the same accounts as today's count, so the close of today is always `AssociationMemberCountInterface::current()`.

It knows a day when that day ends after the latest of these three moments:

- the first entry of the whole role history or, once old entries were deleted from it, the moment written down for the role (`roles.history_known_since`, see below),
- the creation of the role (one deleted and created again is another role),
- the last time another role was chosen in the settings, since nothing keeps which it was before. Renaming the role counts too: the setting names it, so it has to change with it. When the setting holds another role than the default and has no dates, only today is known.

**Old entries are deleted** after the period `internal_logs` of the [retention policy](./retention-policy.md#internal-logs), except the last one about a role still held. What they said becomes unknown (`BeforeHistory`), for every account alike: a kept entry older than that does not make its days known again. The rest of the answers stay as they were. The moment is usually the last role given or taken that was deleted. It is later when a deleted entry left days unknown after it, as with a role taken by hand: without the entry those days would pass for days without the role. A deactivated account counts as if it were restored too.

Today is always known. From then on:

| Account | What is said |
|---|---|
| Held the role before the history starts | A member since it starts (or since the account was created, if later), until its first entry takes the role away |
| Given the role without an entry (seeders, by hand) | A member since the role was given (`user_role.created_at`). Without that date, unknown until today |
| Lost the role without an entry | Unknown since its last entry until today |
| Two entries alike in a row, or a role held since after its last entry | It changed in between without an entry: unknown from the first of them to the second |
| Deactivated | A member until that day |
| Anonymized | In the figures until that day. Unknown when asked about it |
| A bot | Never a member |
| Deleted by hand from the database | Left out of the figures. Unknown when asked about it |

When one account is unknown at the close, the whole period is (`UntraceableAccounts`). When it is unknown some other day of the period, only the closing is known.

Every past day is `approximate`, since some things leave no trace and cannot be told apart:

- An account deactivated and restored later: told as a member all along.
- Whoever held the role before the history starts and lost it without an entry: told as not a member. If the role is given again with an entry, they are not a member until that entry.
- Whoever was given the role without an entry once the history had started, and lost it with one: that entry is the only one, so they are told as a member since the history starts, or since the account was created if later. An account whose entries were all deleted is one more of these: it had lost the role, was given it by hand afterwards and lost it with an entry.

Only today is exact. A role that requires two-factor authentication makes the reader throw, as in the count.

## Offering the history

Only the module that keeps the members register implements the provider, next to the count provider it already offers. One module at most: with two, neither is asked and the reader throws.

```php
public function registerAssociationMemberHistoryProvider(): ?string
{
    return MembersRegisterHistory::class;
}
```

- **Count who left.** Somebody who is no longer a member still was one on the days they were. Read the records of former members too, whatever the module does with them when they leave (inactive, blocked, deleted, anonymized), or the figures of past years shrink with every leave. A query that only sees current records, or that filters by today's status, is wrong here.
- **One person, one record.** Several membership periods of one person are the same person: a gap between two of them inside the period is neither a leave nor a join when they are a member at the start and at the close.
- Members without an account count in the movement. `membersOn()` only answers for accounts.
- `membersOn()` answers a `ProvidedAccountMembershipsDTO` with every account asked about and no other. One without a record is `NotMember`, said so.
- `movement()` answers a `ProvidedMemberMovementDTO`. When bands are given, place each member at the close with `$bands->indexOf($bornOn, $period->lastDay)`: `null` counts in `withoutBirthDate`. Answer one count per band, in their order: start from `array_fill(0, count($bands->starts), 0)`. A date of birth never leaves the module.
- What the register does not reach is `null`: opening, joined and left together, or `ProvidedMemberMovementDTO::unknown()`. For a day, `Unknown`.
- `approximate: true` when the register can only tell the past roughly, for instance because a member's status keeps no history.
- The core never asks about a day still to come, bots, anonymized accounts or ones that do not exist. It does ask about deactivated ones: leaving the site is not leaving the association.
- Use a constant number of queries, never one per member or account.
- Answer the same for everybody: never read the signed-in user, the session or the request.
- Throw when it cannot be read.

The reader checks each answer. A broken one throws and is logged once a day with the provider class, its module and the reason only: `negative_figure`, `partial_movement`, `does_not_add_up`, `age_bands_missing`, `age_bands_not_a_list`, `age_bands_do_not_add_up`, `unasked_account`, `missing_account` or `not_a_status`. The other reasons are the ones of the count (`several_providers`, `unbuildable`, `not_a_provider`, `threw`, `role_requires_two_factor`), plus `history_unreadable` for the core's own tables. Never a message, an account or a figure.

## Testing

- **A module that uses the history**: bind `Tests\Support\Authorization\FakeAssociationMemberHistory` over `AssociationMemberHistoryInterface`: `->member($id, from: '2026-01-15', until: '2026-06-30')`, `->unknown($id)`, `$movement`, `gap` and `failure`. Any other account is not a member. It ignores what is not an account id and gives the `source` the reader would. It keeps what it was asked.
- **The reader with a register**: the trait `FakesAssociationMemberHistoryProvider` gives `fakeAssociationMemberHistoryProvider()`, a register in memory (`members`, a list of `FakeRegisterMember`), and `withoutAssociationMemberHistoryProvider()`.
- **The module that keeps the register**: extend `AssociationMemberHistoryProviderTestCase` (set `$moduleName`, build the provider and create a member between two days, with or without an account). Its checks (`AssociationMemberHistoryProviderContractTests`) make sure the module registers the history with the count, former members count on the days they were members, members without an account count, the close of a year is the start of the next, the close of today is today's count, the ages add up on the closing day, the past is marked as approximate (override `associationMemberHistoryIsExact()` when the module keeps enough to tell it exactly), the queries do not grow with the members, and the answer is the same for everybody. Late renewals and the module's own statuses are for the module to test.
