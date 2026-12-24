# Event participants

An event is a core record, but people take part in it through modules: they register for it, they play or run one of its game tables, and so on. This contract lets every module say who took part in an event through it, and lets any consumer (the event's surveys, first) read them all at once without knowing which modules are installed. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | Hook | What it gives |
|----------|------|---------------|
| `EventParticipantSourceInterface` | `registerEventParticipantSources()` | Who takes part in an event through the module |
| `EventParticipantsInterface` (to use, not to implement) | — | Everybody who took part, every source joined, failing closed |
| `ErasedEventGuestsInterface` (to use, not to implement) | — | Which guests a module erases count already through another registration |

Consumers in the core: the end surveys of an event and, since core#1027, the notice that tells whoever goes when an event's date, time or place change (`EventScheduleChangedNotification`). That notice reaches the accounts only, never the guests, and a `Failed` result sends nobody anything: it is tried again for about a week (core#1231, see [The core's event changes](./site-notifications.md#the-cores-event-changes)).

The contract lives in `App\Application\EventParticipants\Contracts`, its DTOs in `App\Application\EventParticipants\DTOs` and the services in `App\Application\EventParticipants\Services`. A module never asks another module who took part: it asks the reader.

## Offering participants

A source implements `EventParticipantSourceInterface::participantsOf(string $eventId): EventParticipantsDTO` and is returned from the provider:

```php
public function registerEventParticipantSources(): array
{
    return [TableEventParticipantSource::class];
}
```

- `EventParticipantsDTO` takes accounts by user id (UUIDs) and guests (`EventGuestDTO`: a reference, a display name and the email address they confirmed). An account listed twice counts once; a guest reference used twice, an id that is not a UUID or a guest without a valid email address throw, and the reader then fails.
- Report who took part, as it is now: a cancelled table or a withdrawn registration no longer counts. Report people who took part, never organizers for being organizers (whoever runs a table took part in the event; whoever manages the event did not, unless they also played).
- Only guests whose email address was confirmed. The reference must be stable and unique within the source (the participant id, say); the reader prefixes it with the module.
- **Guests who cannot be handed over still count** (core#1173). A guest with a confirmed place took part, whether or not there is an address to write to: it may never have been given (somebody added from the panel with only a name), be mistyped, or have been erased once the guest's retention period was over. Give how many there are in `EventParticipantsDTO::$unidentified` (last, optional, `0`; a negative number throws). **Count them from the start, not only once erased**, or the figure of an event jumps the day their data goes. Every guest with a confirmed place is either in `guests` or in this number, never in both. A place only held until the guest follows the link sent to them is not confirmed yet, and counts in neither. Never an account: those always go by id, whatever their state, and the reader sorts them out.
- A module that gives `unidentified` needs the core release with #1173: raise `requires.core`. On an earlier core the argument does not exist, the source throws, and the reader fails for every event, so no survey is offered or sent on any of them.
- The provider's hook is read before the module starts (core#1202), so a module that breaks while it starts is still known to offer participants: return class names only, and never depend there on something the module registers or boots.
- Answer the same for everybody: never read the signed-in user, the session or the request. The reader is asked from queued jobs and scheduled commands.
- An event the module knows nothing about has nobody: return an empty DTO, never throw.

### Erasing a guest's address

Two registrations are known to be one person by their address. Once it is erased each would count as somebody else, so an event with the same guest at four tables would go from one person to four (core#1281). Whoever erases the address of guests asks `ErasedEventGuestsInterface::countedAlready()` which of them count already, and marks those rows:

```php
// In the transaction that erases them, with what their rows held before
$guests = [new ErasedEventGuestDTO($participant->id, $eventId, $participant->email), /* … */];
// 1. Empty the rows. 2. Ask. 3. Mark the ones it answers
$counted = $this->erasedGuests->countedAlready($guests);
ParticipantModel::query()->whereKey($counted)->update(['counted_elsewhere' => true]);
```

- Pass only guests that were in the source's `guests` until then: a confirmed place in something that is neither a draft nor cancelled, past or still to come, with an address. Whoever has no place counts nowhere, and one with no address, or a mistyped one, counted on its own from the start.
- Ask **after** the rows are emptied, or each would find itself, and after giving up whatever places the erasure withdraws, or a place about to go would be taken for the one that counts.
- Leave the marked rows out of `unidentified`. They still count in the module's own figures (the players of that table).
- The mark is a yes or no. Never keep which other registration it was, nor anything that joins the rows of one person: they are nobody's any more.
- It compares every source, so it also covers a guest of two modules and one who came with their account elsewhere. It holds the event's row until the transaction ends: two modules erasing at once wait for each other.
- A figure never stops an erasure. When the participants cannot be read, or two erasures block each other, only the guests passed are compared. Whoever was also somewhere else then counts twice for good.
- It needs the core release with #1281: raise `requires.core`.

## Reading participants

Consumers inject `EventParticipantsInterface` and call `participantsOf($eventId)`. It never throws and returns an `EventParticipantsResultDTO`:

- `outcome` is `Read` when every source answered, `Failed` when any source could not be built, threw or broke the contract, or when [a module that should be running is not](#modules-that-are-not-running). **Only `Read` is an answer.** A `Failed` result has nobody in it and must never be taken as "nobody took part": do not offer, send or delete anything on it. A partial list would survey some participants and not others.
- `userIds`: accounts in lower case, each once, leaving out anonymized, deactivated, unknown and bot accounts. Sources are asked in the order of their class names, and accounts keep the order in which they first appear.
- `guests`: each email address once (compared without capitals), left out when it belongs to one of the accounts above, so a person is reached once. When two sources name the same address, which one keeps it (and so the module in the reference) is not guaranteed. References look like `game-tables:<participant id>` (`core:` for core sources).
- `unidentified`: how many people took part and are in neither list, because nobody can reach them any more: anonymized and deactivated accounts, accounts that no longer exist but are still named by a source, and the guests each source reports without naming them. Bots never count. A deactivated account with the address of one of the `guests` is the same person and counts once.
- `count()` is accounts plus guests, and `totalCount()` adds the unidentified ones. An id that cannot be an event (not a UUID) is read with nobody, without asking any source.

### Which count to use

| To | Use | Why |
|---|---|---|
| Tell, invite or survey people, or know whether there is anybody to do it for | `userIds`, `guests` and `count()` | Whoever cannot be reached is left out |
| Say how many people an event had (a report, a statistic) | `totalCount()` | It does not change when somebody deactivates their account, erases their data or a guest's period is over |

A figure split by kind of person keeps `unidentified` as «no data»: never add them to members nor to non-members. A deactivated account is among them here, unlike in [Period activities](./period-activities.md#the-people-a-consumer-gets), because this contract never hands over an id nobody may write to.

What a total cannot know:

- **It may count somebody twice.** Two records are taken for one person by their address or their account. A guest who never gave an address counts once per registration, from the start. So do the ones erased before their module marked them (core#1281), or while the participants could not be read: what they were cannot be known any more. And so does somebody who came with their account and as a guest, when the account is erased without its address being verified: the guest registration is not known to be theirs, and keeps its address until its own period is over.
- **It may lose somebody.** An erased guest counts through one registration, theirs or their account's. If it goes later (its table is deleted, cancelled or taken out of the event, its module is turned off, or another module withdraws it later in the same erasure), the total goes down by one, though they also were at another. A marked registration taken to another event is not counted in that one either.
- **A source can only report the rows it still has.** Participations deleted along with an account leave the figure.
- **A module turned off leaves its people out.** That is a `Read`, as said below. Whoever writes a report also looks at `inactiveModules` in the result of [`PeriodActivitiesInterface`](./period-activities.md#reading-activities), which names such modules, and says so next to the figure.

### Modules that are not running

| The module | Result |
|---|---|
| Is disabled, incompatible with this core or uninstalled | `Read`, without its people: it is not a failure |
| Is enabled and compatible but did not load, and its hook returned sources, even if they would answer | `Failed` |
| The same, but its hook had returned `[]` | `Read`: nobody took part through it |
| The same, but its hook was never read (its provider is missing or cannot be built) | `Failed`: nobody knows whether it offers participants |
| Is running, but its hook threw | `Failed` |

A module enabled after a process started (a queue worker) is not loaded in it, so the reads of that process are `Failed` until it starts again. When the list of modules itself cannot be read, the result is `Failed` too.

Failures are logged once a day per source and reason, with the source class, its module, the reason (`unbuildable`, `not_a_source`, `threw`, `accounts_unreadable`) and the exception class only, never its message. The ones about a whole module name it with `module_not_loaded` or `unreadable_hook`, and `modules_unreadable` is for the list of modules.

## Testing

`Tests\Support\EventParticipants\FakeEventParticipantSource` answers what it was given per event and records which events it was asked about. Register it (or a subclass) in the `EventParticipantSourceRegistryInterface` singleton to stand for another module's source.
