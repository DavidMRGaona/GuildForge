# Retention policy

The privacy policy promises to keep personal data only as long as needed. How long is chosen by each site on the panel page *Sistema → Configuración → Privacidad* (core#1056), and the law or the association's own criteria may change it at any time. A module that anonymizes or deletes personal data after some time never hard-codes the period: it reads it from the core. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | What it gives |
|----------|---------------|
| `RetentionPolicyInterface` (to use, not to implement) | Each retention period in force, `null` when switched off, failing closed |

The reader lives in `App\Application\Privacy\Services`, the period keys and units in `App\Domain\Privacy\Enums` (`RetentionPeriodKey`, `RetentionUnit`), the period in `App\Domain\Privacy\ValueObjects\RetentionPeriod` and the exception in `App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException`.

## The periods

| Key | Method | Default | Bounds | May be switched off | Who reads it |
|-----|--------|---------|--------|---------------------|--------------|
| `guest_anonymization` | `guestAnonymization(): ?RetentionPeriod` | 90 days | 30–730 days | Yes | Modules that keep guests' data (registrations, tables, tournaments, surveys…): counted from the end of the activity, or its cancellation |
| `account_inactivity` | `accountInactivity(): ?RetentionPeriod` | 2 years | 1–10 years | Yes | The core (inactive accounts) |
| `inactivity_notice` | `inactivityNotice(): RetentionPeriod` | 30 days | 7–90 days | No | The core (inactive accounts) |
| `deletion_grace` | `deletionGrace(): RetentionPeriod` | 14 days | 7–30 days | No | The core (deleting one's own account) |
| `former_members` | `formerMembers(): RetentionPeriod` | 6 years | 1–15 years | No | The members module: counted from the day the person left |
| `email_log` | `period(RetentionPeriodKey::EmailLog)` | 90 days | 31–730 days | No | The core (`mail:prune-log`, core#1140): every mail in the log of mails sent, counted from the day it was written down. At least 31 days, since the mail quota and statistics count the current month |
| `cookie_consent_log` | `period(RetentionPeriodKey::CookieConsentLog)` | 3 years | 1–6 years | No | The cookies module (core#1141): every choice made in the cookie banner, counted from the moment it **expires** (`expires_at`), never from the moment it was made |

`period(RetentionPeriodKey $key): ?RetentionPeriod` answers any of them, and is the only way to read a key added later: a new method would break the modules' own test doubles. A site that saved its periods before a key existed reads that key's default. Defaults and bounds are fixed in `RetentionPeriodKey` (the same on every site); each site only chooses a value inside them. Until a site chooses, the defaults apply: no migration writes a value.

Years are calendar years and never spill into the next month: two years from the 29th of February is the 28th, never the 1st of March. A `RetentionPeriod` counts from a moment and keeps its time zone:

```php
$period = $this->retention->guestAnonymization();
if ($period === null) {
    return; // switched off on purpose: keep the data, erase nothing
}

// Activities that ended before this moment are past the period
$cutoff = $period->before(new DateTimeImmutable('now'));
```

`after($moment)` gives the day a period started at `$moment` ends (to tell a person when their data goes). Query bounds go through `TimezoneServiceInterface::toStorage()` like any other instant.

## Two answers that must never be confused

- **`null`**: the administration switched the period off, at its own risk. Keep the data; erase nothing for that reason. Only `guest_anonymization` and `account_inactivity` can be off: the typed methods of the others never answer `null`.
- **`RetentionPolicyUnavailableException`**: the policy cannot be read now (the database failed, or the stored value cannot be trusted: another version, a wrong type, a value out of bounds). Stop that run and erase nothing; the next run tries again. **Never fall back to a default**: erasing is not undone. The exception never carries its cause; `reason` is `unreadable` or `malformed`. The core logs a warning once a day (`The retention policy could not be read`, with the reason and, for `unreadable`, the failing class), so the module need not log it again.

## Reading it

Inject `RetentionPolicyInterface` and read it **when the decision is made** (in each run of the job), never once in a constructor or a singleton: an administrator may change it at any moment, and the reader reads the table on every call. A shorter period applies from the next run, to everything already past it, and so does one switched back on. The page makes whoever does it accept the loss in a dialog, checked again on the server (`RetentionPeriodKey::shorteningErases()`), except for `inactivity_notice` and `deletion_grace`, which erase nothing already kept.

```php
public function handle(RetentionPolicyInterface $retention): void
{
    try {
        $period = $retention->guestAnonymization();
    } catch (RetentionPolicyUnavailableException) {
        return; // nothing erased this time
    }

    if ($period === null) {
        return;
    }

    // … anonymize the guests of activities that ended before $period->before(now)
}
```

Say in the module's help guides that the period is chosen in «Privacidad», never a fixed number of days.

## Tests

`Tests\Support\Privacy\FakeRetentionPolicy` starts with every period at its default. `with($key, $amount)` changes one (bounds are not checked, so a test can use 1), `disabled($key)` switches off one of the two that may be, and `failing()` makes every read throw (a `RetentionPolicyUnavailableException` unless another failure is given). Bind it over the interface:

```php
$this->app->instance(
    RetentionPolicyInterface::class,
    FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization),
);
```

Cover at least: the period applied, the period switched off (nothing erased), and the policy failing (nothing erased).
