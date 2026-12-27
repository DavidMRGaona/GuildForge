# Period activities

An association has to tell what it did: a yearly report for the assembly, the town hall or the register of associations lists its events, games, campaign sessions and tournaments, with how many people attended each. Every module keeps its own, and no module reads another. This contract lets each module (and the core, for its events) say which activities it held in a period, and lets any consumer read them all without knowing which modules are installed. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | Hook | What it gives |
|----------|------|---------------|
| `PeriodActivitySourceInterface` | `registerPeriodActivitySources()` | The activities the module held in a period |
| `PeriodActivitiesInterface` (to use, not to implement) | — | Every source's activities for a period, failing closed per source |

The contracts live in `App\Application\PeriodActivities\Contracts` and `…\Services`, the DTOs in `App\Application\PeriodActivities\DTOs`, and the period and the enums in `App\Domain\PeriodActivities`. `requires.core` is mandatory for a module that offers or reads them: set it to the core release with #1021 or later.

It is not the contract of [Activity sources](./activity-sources.md), which tells what each account did, for achievements. This one tells what the association held: it is asked by date, counts guests, and knows place, price and access. Something that is only counted (surveys answered, forum posts) goes in [Period totals](./period-totals.md) instead.

## Only totals leave this contract

**Consumers never show nor store the account ids this contract gives.** They are there only to work out figures: who was a member on that day, and how many different people there were.

A source reports only activities any signed-in member can know exist (published, never a draft or something cancelled) and never a person's name. The people are the exception to «only what any member can know»:

- **Attendees**: who played or registered is public nowhere.
- **Volunteers**: whoever organized or ran the activity counts **even when their name is not public**. A tournament's organizers appear on no page, and a director may hide their name. Leaving them out would give a false figure of volunteers, so sources report them, and in exchange only the figure is ever shown («12 volunteers»).

So a report says «85 people, 12 volunteers» and never who, and its stored copy holds numbers, never ids.

`ActivityPeopleDTO` helps to keep it: dumping it hides the ids, and serializing it or turning it into JSON throws a `LogicException`, also inside an activity or a whole result. So an answer cannot go into a queued job, the cache or a log: the job asks for the period itself. `$userIds` can still be read, and not showing it is up to the consumer.

## Offering activities

```php
public function registerPeriodActivitySources(): array
{
    return [TablePeriodActivitySource::class, CampaignSessionPeriodActivitySource::class];
}
```

A source implements three methods:

- `type()`: `<module>.<thing>` (`game-tables.campaign_session`), the module name, a dot and a name in snake_case or kebab-case, 100 characters at most. It starts with the module that registers it (`core.` for the core). Consumers store it with each activity, so it never changes.
- `label()`: a translated plural name («Sesiones de campaña»), used to say which activities could not be read.
- `activities(ActivityPeriod $period)`: every activity that **starts** in the period, each once, in one list without pages.

```php
public function activities(ActivityPeriod $period): array
{
    $tables = GameTableModel::query()
        ->where('is_published', true)
        ->where('status', '!=', TableStatus::Cancelled)
        ->whereNull('campaign_id')
        ->where('starts_at', '>=', $this->timezone->toStorage($period->start))
        ->where('starts_at', '<', $this->timezone->toStorage($period->end))
        ->with(['participants', 'gameMasters', 'gameSystem'])
        ->orderBy('starts_at')
        ->get();

    return array_values($tables->map(fn (GameTableModel $table) => PeriodActivityDTO::locate($table->id, fn () => new PeriodActivityDTO(
        id: $table->id,
        kind: PeriodActivityKind::GameSession,
        title: $table->title,
        startsAt: $table->starts_at->toDateTimeImmutable(),
        endsAt: $table->starts_at->toDateTimeImmutable()->modify("+{$table->duration_minutes} minutes"),
        attendance: ActivityAttendanceDTO::actual($this->playersOf($table)),
        volunteers: $this->directorsOf($table),
        place: $table->location,
        eventId: $table->event_id,
        gameSystem: new ActivityGameSystemDTO($table->game_system_id, $table->gameSystem->name),
        access: $this->accessOf($table->registration_type),
    )))->all());
}
```

- **The period is half-open**: from `$period->start`, included, to `$period->end`, left out. An activity that starts when the period ends belongs to the next one, and one that began earlier and goes on into the period belongs to the earlier one. Whether an activity is over by now does not matter: whoever asks chooses the period.
- **Instants are stored in the storage zone.** `ActivityPeriod` and `PeriodActivityDTO` keep theirs in it whatever zone they were given, and query bounds go through `TimezoneServiceInterface::toStorage()`.
- **The same answer for everybody**: never read the signed-in user, the session or the request. The reader is asked from queued jobs, where a query scoped to «what the current user may see» finds nothing.
- **Read people in batches** (eager loading): a year may hold hundreds of activities.
- **Wrap each activity in `PeriodActivityDTO::locate($id, fn () => …)`**, with everything it is built from inside. One broken row fails the whole source, and this is what puts its id in the log (see [Problems in the log](#problems-in-the-log)).
- A period without activities is an empty list, never an exception. A failure is an exception, never an empty list: let it go up.
- Sources are built from the container in each call: keep no state in static properties.

### An activity

`PeriodActivityDTO` and what it is made of check what they are given and throw `InvalidPeriodActivityException` when it breaks a rule (`PeriodActivityRule`); the reader then takes the whole source as failed, since a figure that silently misses an activity reads as exact.

| Field | What it is |
|---|---|
| `id` | Stable and unique within the source: the record's own id (letters, digits, `.`, `_`, `:` and `-`, 191 characters at most). A UUID is kept in lower case |
| `kind` | `PeriodActivityKind`: `Event`, `Tournament`, `CampaignSession` or `GameSession`. A campaign is not an activity: each of its sessions is one |
| `title` | Its public title, never blank |
| `startsAt` | An instant |
| `endsAt` | An instant, or `null` when it is not known. It may end when it starts, never before (see [An end before the start](#an-end-before-the-start)) |
| `attendance` | `ActivityAttendanceDTO`, see [People](#people) |
| `volunteers` | `ActivityPeopleDTO` with whoever organized or ran it, or `null` when the source does not know. Has no default on purpose: decide it |
| `place` | Optional; blank becomes `null` |
| `eventId` | Optional: UUID of the event it was held in. Always `null` for an event |
| `campaign` | Optional: `ActivityCampaignDTO` (`id`, `title`), so its sessions can be grouped |
| `gameSystem` | Optional: `ActivityGameSystemDTO` (`id`, `name`), so games can be counted by system |
| `price` | Optional: `ActivityPriceDTO`, see [Price and access](#price-and-access) |
| `access` | Optional: `PeriodActivityAccess` |

### An end before the start

A site that stores dates in Madrid keeps no offset with them, and in the hour that is lived twice when the clocks go back, an activity from 02:30 (summer time) to 02:15 (winter time) reads back as ending before it starts. The row is right, and only its end can no longer be told, so a source that reads both instants from columns gives it as unknown instead of failing for the whole year:

```php
endsAt: $endsAt < $startsAt ? null : $endsAt,
```

A source that works the end out from a duration needs nothing. A tournament takes its dates from its event, so it does need it.

### People

`ActivityPeopleDTO(userIds, guests, unidentified)` tells how many people had one part in an activity:

- `userIds`: accounts by UUID, kept in lower case, each once.
- `guests`: how many people without an account.
- `unidentified`: how many people of whom only that they took part is known (a participant whose account reference was emptied, say).
- `count()` adds the three.

Whoever runs an activity goes in `volunteers`, not among the attendees, unless they also took part as one more.

The attendance says how it was counted:

| Built with | `basis` | When |
|---|---|---|
| `ActivityAttendanceDTO::actual($people)` | `Actual` | Who came: a check-in, or the players without the no-shows |
| `ActivityAttendanceDTO::confirmedRegistrations($people)` | `ConfirmedRegistrations` | Who had a confirmed place, when nobody noted who came |
| `ActivityAttendanceDTO::unknown()` | `Unknown` | The source does not know |

**An unknown attendance has no people at all**: `people` is `null`, so there is no number to mistake for a real 0. A known 0 is `actual(new ActivityPeopleDTO)`. The same goes for `volunteers`: `null` is «not known», an empty `ActivityPeopleDTO` is «nobody».

### Price and access

`ActivityPriceDTO(memberCents, nonMemberCents)` holds two amounts in cents. `0` is free and `null` is a price nobody can tell; both unknown is refused (give no price instead). `ActivityPriceDTO::free()` is free for everybody, and `isFree()` is true only when both are known to be 0. Give what the site shows, and `null` for what it does not say.

`PeriodActivityAccess` tells who could take part:

| Case | Who |
|---|---|
| `Open` | Anybody, with or without an account |
| `AccountOnly` | Anybody with an account, association member or not (a tournament that does not admit guests) |
| `MembersOnly` | Only members of the association |
| `InviteOnly` | Only whoever was invited |

## Reading activities

Consumers inject `PeriodActivitiesInterface` and ask for a period. «2026» is what people see on their clocks, so it is built from wall times:

```php
$year = new ActivityPeriod(
    $this->timezone->fromDisplayWallTime('2026-01-01 00:00'),
    $this->timezone->fromDisplayWallTime('2027-01-01 00:00'),
);

$result = $this->periodActivities->activities($year);

foreach ($result->sources as $source) {
    if (! $source->isRead()) {
        // «Partidas» could not be read: say so, and keep what was read before
        continue;
    }

    foreach ($source->activities as $activity) {
        // …
    }
}
```

It never throws. `PeriodActivitiesResultDTO` has:

- `sources`: one `PeriodActivitySourceResultDTO` per type, sorted by type, with its `type`, `label`, `outcome` (`Read` or `Failed`) and `activities`. One that fails never touches the others.
- `unavailableModules`: modules (`core` for the core) with a registered source that cannot even be asked, because it does not build, has an invalid type or the module's hook threw, and modules that are broken: enabled and compatible, but not loaded (`InactiveModulesInterface`), so whatever they offered never registered. Their types are not known, so they are not in `sources`; what a broken module did register before it broke is still asked and may be `Read`.
- `modulesUnreadable`: which modules should be running could not be read, so any of them may be broken.
- `outcomeOf($type)`: `Read`, `Failed` or `Missing`, also for a type kept from an earlier reading that no longer comes. `Missing` means that nobody registers it: the module is not installed, is disabled or refused as incompatible, or no longer offers it. While its module is among the unavailable ones, or while the modules cannot be read, it is `Failed`, since it may be that source.
- `find($type)`: the result of one type, or `null`.
- `inactiveModules`: installed modules that do not run, because they are disabled or refused as incompatible. Whether they had activities is not known, and many never did (a cookie banner), so a report says «these modules are not running» rather than that activities are missing. Empty while `modulesUnreadable`.
- `uninstalledModules`: modules uninstalled without deleting their data, by the name people read (core#1070): what they held before is counted nowhere, so a report says «these modules were uninstalled, and what they held is not counted», never that they are not running. Only those that may have left something about people, and only until they are installed and turned on again or their data is deleted. Empty while `modulesUnreadable`.
- `isComplete()`: whether everything that should have answered did: false with a failed source, an unavailable module or `modulesUnreadable`. **Inactive and uninstalled modules do not make it false**: they are not failing, and a site with any module turned off would never be complete. Show `inactiveModules` and `uninstalledModules` next to it. It is true on a site without sources.

**Only `Read` is an answer.** Never take `Failed` as «there were none», nor withdraw what was kept from a source unless it was read.

Call it outside a database transaction: on PostgreSQL a query that fails aborts the transaction it runs in, and the sources asked afterwards would fail with it.

A source is `Failed` when it throws, breaks the contract, repeats an id, answers an activity that does not start in the period, has a blank label (it is then named by its type), shares its type with another one (neither is asked) or its accounts cannot be checked.

### The people a consumer gets

The reader looks every account up again (in batches), so a figure is right and nothing erased comes back:

| Account | What the reader does | Why |
|---|---|---|
| Active or deactivated | Keeps its id | Whether they were a member that day can still be told |
| Anonymized | Takes its id away and counts one more in `unidentified` | They took part: the figure does not change, only who they were is gone |
| Deleted for good, still counted by its source | The same | The same |
| Bot | Leaves it out | It was never a person |

A source can only report the rows it still has. In a module whose participations are deleted with the account (a foreign key that cascades), somebody deleted for good is no longer in what the source answers, and the figure of a period already read goes down when it is read again. Anonymizing keeps the rows, so it keeps the figure.

`unidentified` people are «no data»: never add them to members nor to non-members. `guests` have no account, and cannot be told apart from one activity to another, so a count of different people is always «at least».

### Without counting twice

- **The attendance of an event is not here.** The core's source leaves it unknown; read it with [`EventParticipantsInterface`](./event-participants.md), which joins its registrations and tables without repeating anybody. The figure is its `totalCount()`, never `count()`: the second one leaves out whoever cannot be reached any more, so it goes down when somebody deactivates their account or erases their data (core#1173). Its `unidentified` are «no data», like the ones here. A `Failed` read is an unknown attendance, never 0.
- An activity with an `eventId` is part of that event, whose participants already include its own. When the event is not among the activities read (a draft, another period), it stands on its own.

## The core's own source

`core.event`: the published events that start in the period, with their hours, place and price, open to everybody. The attendance is unknown on purpose (see above): there is one place to ask for it, so nobody adds it twice, and a report asks it event by event, so one that cannot be read is told apart from the rest. So are the volunteers, since an event does not record who organizes it. An end stored before the start is unknown too. An event without any price is free, as its page says. With a price only for non-members, members pay nothing; with a price only for members, the other one is unknown.

## Problems in the log

Each problem is logged once a day per source, reason, rule and activity, with the source class, its type (when it is a valid one), its module, the reason, the exception class and, when one activity is at fault, its id (`activity`) and the rule it breaks (`rule`). Never an exception's message, a title or an account id. The first broken activity is the one named; once it is mended, the next one is told the same day. Reasons: `unbuildable`, `not_a_source`, `invalid_type`, `unreadable_hook`, `duplicate_type`, `no_label`, `threw`, `broke_contract`, `repeated_id`, `outside_period`, `accounts_unreadable`, `module_not_loaded` (the module, without a class) and `modules_unreadable`. Rules (`PeriodActivityRule`): `unstable_id`, `blank_title`, `ends_before_start`, `invalid_event_id`, `event_inside_event`, `invalid_account_id`, `negative_people`, `negative_price`, `no_known_price`, `unstable_campaign_id`, `blank_campaign_title`, `unstable_game_system_id`, `blank_game_system_name`.

`activity` is there when the source wraps its rows in `PeriodActivityDTO::locate()`, and for a repeated id or an activity outside the period. An id that is not stable is left out, since it may be a title. Something else that fails while an activity is built (a relation that is not there) is `threw`, with its id and the class of what was thrown.

The hook is read as soon as the module's provider is built, before the module boots, so a module that fails further on still counts as offering its sources. A module that is enabled and never gets there (its provider is missing, or its constructor throws) registers nothing, but it is unavailable, so its types are `Failed`. A worker started before a module was enabled does not have it loaded either, and answers the same until it restarts. Only a disabled or incompatible module leaves its types `Missing`.

## Testing

The support is in `Tests\Support\PeriodActivities`:

- **Modules that offer activities** extend `PeriodActivitySourceTestCase` (a `ModuleTestCase` that enables the module) with `$moduleName`, and say how to build the source, an activity that counts and one that does not (`periodActivitySource()`, `createPeriodActivity($startsAt)`, `createUncountedPeriodActivity($startsAt)`). The checks, in the trait `PeriodActivitySourceContractTests`, make sure the core reads the source, both ends of the period, the edges of the year people see, that activities come whether they are over or still to come, that nothing uncounted appears or comes twice, that more activities take no more queries, and that the answer is the same for nobody, a signed-in account and an administrator. Run them on PostgreSQL too. What they cannot check: that the people, price and access are right, and that no name is in a title.
- **Consumers** bind `FakePeriodActivities` as `PeriodActivitiesInterface` and say what each source answers with `read($type, $label, $activities)`, `failed($type, $label)`, `unavailable($module)`, `inactive($module)`, `uninstalled($label)` and `modulesUnreadable()`. It gives only the activities that start in the period asked for, and keeps the periods in `$asked`.
- `FakePeriodActivitySource` is a source that answers the activities it holds or throws the failure it was given; register it in `PeriodActivitySourceRegistryInterface` to stand for another module's source with the real reader.
