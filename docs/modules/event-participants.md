# Event participants

An event is a core record, but people take part in it through modules: they register for it, they play or run one of its game tables, and so on. This contract lets every module say who took part in an event through it, and lets any consumer (the event's surveys, first) read them all at once without knowing which modules are installed. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | Hook | What it gives |
|----------|------|---------------|
| `EventParticipantSourceInterface` | `registerEventParticipantSources()` | Who takes part in an event through the module |
| `EventParticipantsInterface` (to use, not to implement) | — | Everybody who took part, every source joined, failing closed |

Consumers in the core: the end surveys of an event and, since core#1027, the notice that tells whoever goes when an event's date, time or place change (`EventScheduleChangedNotification`). That notice reaches the accounts only, never the guests, and a `Failed` result sends nobody anything (the change waits for the next notice).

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
- **Guests whose data was erased still count** (core#1173). Once a guest's retention period is over the source has no email address to give, but the person took part: give how many there are in `EventParticipantsDTO::$unidentified` (last, optional, `0`; a negative number throws). Only the ones who would have been in `guests` before: a confirmed place and, if it can still be known, a confirmed email address. Never an account: those always go by id, whatever their state, and the reader sorts them out.
- Answer the same for everybody: never read the signed-in user, the session or the request. The reader is asked from queued jobs and scheduled commands.
- An event the module knows nothing about has nobody: return an empty DTO, never throw.

## Reading participants

Consumers inject `EventParticipantsInterface` and call `participantsOf($eventId)`. It never throws and returns an `EventParticipantsResultDTO`:

- `outcome` is `Read` when every source answered, `Failed` when any source could not be built, threw or broke the contract. **Only `Read` is an answer.** A `Failed` result has nobody in it and must never be taken as "nobody took part": do not offer, send or delete anything on it. A partial list would survey some participants and not others.
- `userIds`: accounts in lower case, each once, leaving out anonymized, deactivated, unknown and bot accounts. Sources are asked in the order of their class names, and accounts keep the order in which they first appear.
- `guests`: each email address once (compared without capitals), left out when it belongs to one of the accounts above, so a person is reached once. When two sources name the same address, which one keeps it (and so the module in the reference) is not guaranteed. References look like `game-tables:<participant id>` (`core:` for core sources).
- `unidentified`: how many people took part and are in neither list, because nobody can reach them any more: anonymized and deactivated accounts, accounts that no longer exist but are still named by a source, and the erased guests each source reports. Bots never count. A deactivated account with the address of one of the `guests` is the same person and counts once.
- `count()` is accounts plus guests, and `totalCount()` adds the unidentified ones. An id that cannot be an event (not a UUID) is read with nobody, without asking any source.

### Which count to use

| To | Use | Why |
|---|---|---|
| Tell, invite or survey people, or know whether there is anybody to do it for | `userIds`, `guests` and `count()` | Whoever cannot be reached is left out |
| Say how many people an event had (a report, a statistic) | `totalCount()` | It stays the same when somebody deactivates their account, erases their data or a guest's period is over |

A figure split by kind of person keeps `unidentified` as «no data»: never add them to members nor to non-members. A deactivated account is among them here, unlike in [Period activities](./period-activities.md#the-people-a-consumer-gets), because this contract never hands over an id nobody may write to.

Two things a total cannot know. Somebody who signed up as a guest at two tables counts once while their address is kept, and twice after it is erased, since nothing tells the two apart any more. And a source can only report the rows it still has: participations deleted along with an account leave the figure.

Failures are logged once a day per source and reason, with the source class, its module, the reason (`unbuildable`, `not_a_source`, `threw`, `accounts_unreadable`) and the exception class only, never its message.

## Testing

`Tests\Support\EventParticipants\FakeEventParticipantSource` answers what it was given per event and records which events it was asked about. Register it (or a subclass) in the `EventParticipantSourceRegistryInterface` singleton to stand for another module's source.
