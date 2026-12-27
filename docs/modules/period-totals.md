# Period totals

A yearly report also tells how alive the association was inside: how many surveys were answered, how much was written in the forum, how often the venue was used. This contract lets each module say how much there was of what it keeps in a period, whole and without telling anything about anybody, and lets any consumer read every figure without knowing which modules are installed. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | Hook | What it gives |
|----------|------|---------------|
| `PeriodTotalsSourceInterface` | `registerPeriodTotalsSources()` | The module's figures for a period |
| `PeriodTotalsInterface` (to use, not to implement) | — | Every source's figures for a period, failing closed per source |

The contracts live in `App\Application\PeriodTotals\Contracts` and `…\Services`, and the DTOs in `App\Application\PeriodTotals\DTOs`. The period is the one of [Period activities](./period-activities.md), `App\Domain\PeriodActivities\ValueObjects\ActivityPeriod`. `requires.core` is mandatory for a module that offers or reads them: set it to the core release with #1333 or later. The core offers no source of its own.

## Which contract to use

| | [Activity sources](./activity-sources.md) | [Period activities](./period-activities.md) | Period totals |
|---|---|---|---|
| Tells | What each account did | Which activities the association held, one by one | How much there was of something |
| Asked by | Subject, or the whole history | Period | Period |
| Carries | Accounts, roles, dates | Titles, dates, places, accounts to work out figures with | A key, a name and a number |
| Leaves out | Whatever not every member can know exists | Drafts and what was cancelled | Only what does not count at all |
| For | Achievements | The list of activities of a report | The internal life in a report |

The first one cannot be added up for a report: it leaves out on purpose anonymous answers, restricted categories, shared characters and erased accounts, so its sum is not how much there was.

## What a source may count

**Everything there was**, also what no page shows to everybody: anonymous answers, surveys only some accounts could answer, restricted forum categories, what was written with a shared character and what erased accounts did. A figure says nothing about any of them.

It leaves out what never counted: drafts, previews, what was deleted, hidden by moderation or is still waiting for approval, and what the system itself writes.

In exchange, **only the figure leaves the module**:

- Never an id, a person's name, a title or a date, not even inside a key or a name. `PeriodTotalDTO` has nowhere to put them: never add a field to it.
- Never a name made from the data ("Messages, the last one: ..."). The core cannot see it, and only the module's test does (see [Testing](#testing)).
- Never one total per record ("answers to *this* survey") nor split by something that not every member can know exists ("messages in the board's category"). The list of totals is always the same one, written in the code.

## Offering totals

```php
public function registerPeriodTotalsSources(): array
{
    return [ForumPeriodTotalsSource::class];
}
```

A source implements three methods:

- `type()`: `<module>.<thing>` (`forum.activity`), the module name, a dot and a name in snake_case or kebab-case, 100 characters at most. Consumers store it, so it never changes.
- `label()`: a translated name ("Foro"), used as the heading of its figures and to say which ones could not be read. Always the same one, kept like the name of a total.
- `totals(ActivityPeriod $period)`: its figures for the period, in the order they are shown.

```php
public function totals(ActivityPeriod $period): array
{
    $from = $this->timezone->toStorage($period->start);
    $to = $this->timezone->toStorage($period->end);

    return [
        new PeriodTotalDTO('discussions', __('forum::totals.discussions'), $this->countedDiscussions()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count()),
        new PeriodTotalDTO('posts', __('forum::totals.posts'), $this->countedPosts()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count()),
    ];
}
```

`PeriodTotalDTO(key, label, count)`:

| Field | What it is |
|---|---|
| `key` | snake_case, 64 characters at most, unique in its source. Consumers store it, so it never changes |
| `label` | Translated name people read, always the same one. It is kept on one line of plain text, without control or format characters, and cut to 120 characters. Blank, or not UTF-8, it is refused |
| `count` | A whole number from 0 |

Anything else throws `InvalidPeriodTotalException`, and the source fails.

- **The period is half-open**: from `$period->start`, included, to `$period->end`, left out. Bounds go through `TimezoneServiceInterface::toStorage()`. For a column that holds a day, see [Columns that hold a day](#columns-that-hold-a-day).
- **The same answer for everybody**: never read the signed-in user, the session or the request. The reader is asked from queued jobs, where a query limited to what the current user may see finds nothing.
- **A period with nothing in it gives zeros**, one per total, never an empty list: a source without totals fails.
- **What cannot be worked out is an exception**, and it goes up. Never a 0, nor the other totals without it: whoever reads a report cannot see that something is missing. A module with parts that fail apart offers a source for each.
- **Count in the database**: a year may hold thousands of posts.
- Sources are built from the container in each call: keep no state in static properties.

### Columns that hold a day

A `date` column (the day an anonymous answer came in, the day the venue is booked) has no hour and no zone, so it is never compared with an instant. On a site in Madrid that stores in UTC, 2026 starts at 23:00 of 31 December 2025: compared with that, a column of days takes in 31 December 2025 and leaves out 31 December 2026. Compare days with days, the ones the period has on the clocks people see:

```php
$firstDay = $this->timezone->toDisplay($period->start)->format('Y-m-d');
$dayAfter = $this->timezone->toDisplay($period->end)->format('Y-m-d');

return $this->countedBookings()->where('date', '>=', $firstDay)->where('date', '<', $dayAfter);
```

- The end stays left out: the report of a year ends at midnight of 1 January, a day that belongs to the next one.
- A period that does not start and end at midnight cannot be told from a column of days: whole days are counted, and the day it ends is left out.
- A day written in another zone (the venue's) is counted as it is written. It is the day people see, so never convert it.
- Bind the text of the day, as above, also when the model casts the column to a date.

### Rows that go away

A source counts the rows it still has. When a module deletes rows, the figure of a period already read goes down when it is read again, so say so in the module's documentation if it happens.

## Reading totals

Consumers inject `PeriodTotalsInterface`, ask for a period (see [Reading activities](./period-activities.md#reading-activities) for how to build "2026") and draw the names they are given:

```php
$result = $this->periodTotals->totals($year);

foreach ($result->sources as $source) {
    if (! $source->isRead()) {
        // "Foro" could not be read: say so, and keep what was read before
        continue;
    }

    foreach ($source->totals as $total) {
        // $total->label, $total->count
    }
}
```

It never throws. `PeriodTotalsResultDTO` has one `PeriodTotalsSourceResultDTO` per type in `sources`, sorted by type, with its `type`, `label`, `outcome` and `totals` in the order its source gives them. The rest means the same as in [Period activities](./period-activities.md#reading-activities): `unavailableModules`, `modulesUnreadable`, `inactiveModules`, `uninstalledModules`, `find($type)`, `outcomeOf($type)` (`Read`, `Failed` or `Missing`) and `isComplete()`.

**Only `Read` is an answer.** Never take `Failed` for 0, nor withdraw what was kept from a source unless it was read. `inactiveModules` and `uninstalledModules` do not make the answer incomplete: name them next to the figures.

Call it outside a database transaction: on PostgreSQL a query that fails aborts the transaction it runs in, and the sources asked afterwards would fail with it.

A source is `Failed` when it throws, breaks the contract, gives no totals, repeats a key, has a blank label (it is then named by its type) or shares its type with another one (neither is asked). When it cannot even be asked (it does not build, is not a source, or its type is invalid or somebody else's), its module is in `unavailableModules` instead, like one whose hook threw or that is enabled and did not load.

## Problems in the log

Each problem is logged once a day per source and reason, with the source class, its type (when it is a valid one), its module, the reason and the exception class. Never an exception's message, a key or a name. Reasons: `unbuildable`, `not_a_source`, `invalid_type`, `unreadable_hook`, `duplicate_type`, `no_label`, `threw`, `broke_contract`, `no_totals`, `repeated_key`, `invalid_key`, `blank_label`, `negative_count`, `module_not_loaded` (the module, without a class) and `modules_unreadable`.

The hook is read as soon as the module's provider is built, before the module boots, so a module that fails further on still counts as offering its sources.

## Testing

The support is in `Tests\Support\PeriodTotals`:

- **Modules that offer totals** extend `PeriodTotalsSourceTestCase` (a `ModuleTestCase` that enables the module) with `$moduleName`, and say how to build the source, something that counts in every one of its totals and one of each thing it does not count (`periodTotalsSource()`, `createCountedInPeriodTotals($at)`, `createUncountedInPeriodTotals($at)`). Run it on PostgreSQL too. The checks, in the trait `PeriodTotalsSourceContractTests`, make sure that:
  - the module registers the source, and the core reads it and gives what it answers.
  - the totals, their names and the name of the source are the same before there is anything to count, afterwards and for an empty period, which gives zeros. This is what keeps a title, a person's name or a date out of them, so give what the test creates a title of its own.
  - each total counts what happens at the first instant and in the last hour of the year people see, and nothing at the instant it ends.
  - nothing uncounted appears, more things take no more queries, and the answer is the same for nobody, a signed-in account and an administrator.

  The clock is set after the year they use, so a source that only counts up to now gives the same result whatever day they run.

  **What they cannot check**, and a review has to: that each figure counts what its name says, that a failure is not turned into a 0 (a `rescue()` or a `catch` around a query), that the request or the session is not read for something other than who is signed in, and that the rows are counted in the database and not loaded to count them. Nor do they see a name made from something the test does not create, or that only appears in some cases: a room that was already there, a setting, something recent, or a name that changes from a certain amount on. Read how every key and name is written.
- **Consumers** bind `FakePeriodTotals` as `PeriodTotalsInterface` and say what each source answers with `read($type, $label, $totals)`, `failed($type, $label)`, `unavailable($module)`, `inactive($module)`, `uninstalled($label)` and `modulesUnreadable()`. It keeps the periods in `$asked`, and refuses with a `LogicException` what the core never answers: no totals, a key twice, or a type or a name that is not one.
- `FakePeriodTotalsSource` is a source that answers the totals it was given or throws the failure it was given. Register it in `PeriodTotalsSourceRegistryInterface` to stand for another module's source with the real reader.
