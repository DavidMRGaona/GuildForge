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

## The privacy policy follows the periods (core#1061)

The default privacy policy does not carry numbers: it holds labels that the public page fills in when it is shown, so the text follows what «Privacidad» says without anybody editing it.

| Label | Shows |
|---|---|
| `{{plazo_socios}}` | the former members' period as an amount («6 años») |
| `{{plazo_baja}}` | the grace period of «Darme de baja» as an amount («14 días») |
| `{{plazo_inactividad}}` | a whole clause about accounts without activity: the period, the warning beforehand and who is left out (current members and accounts with any role besides `member`); when the period is switched off it only says the data is kept while the account is active and until its owner asks to leave |
| `{{plazo_invitados}}` | a whole clause about guests' data; when switched off, "se conservan hasta que se solicite su supresión" |
| `{{plazo_correos}}` | how long the log of mails sent to people is kept, as an amount ("90 días") |
| `{{plazo_cookies}}` | how long the record of a cookie choice is kept once the choice expired, as an amount ("3 años") |

- `LegalPageServiceInterface::getPublishedPage()` fills them in (through `RetentionLabelsInterface`) before the placeholders like `{{nombre}}` and before the HTML is cleaned; the value is escaped. The search index reads the page through the same service, and the four legal texts (privacy, legal notice, cookies and terms, since a label may sit in any of them) are refreshed in the search index when the periods are saved. Code that shows `legal_*_content` any other way must call `RetentionLabelsInterface::resolve()`.
- The policy is read only when the text holds a label. If it cannot be read (`RetentionPolicyUnavailableException`, or any other failure) each label becomes a sentence with no number ("el que la asociación tiene establecido"…); the page keeps working and never shows the label as written.
- The text a site saved is its own and never changes by itself. The template lives in `App\Infrastructure\Legal\PrivacyPolicyTemplate` (`VERSION`, `content()`): raise `VERSION` when a change should be read again by every site. The legal pages settings then offer the newer template (the saved text stores the version it is based on in `legal_privacy_template_version`, none before there were versions; «Mantener mi texto» stores `legal_privacy_template_dismissed`), with a text-only comparison of the saved text against the template. Both settings are written by the server from the code's version, never from the form. Applying the template only fills the form; nothing is stored until «Guardar».

## Tests

`Tests\Support\Privacy\FakeRetentionPolicy` starts with every period at its default. `with($key, $amount)` changes one (bounds are not checked, so a test can use 1), `disabled($key)` switches off one of the two that may be, and `failing()` makes every read throw (a `RetentionPolicyUnavailableException` unless another failure is given). Bind it over the interface:

```php
$this->app->instance(
    RetentionPolicyInterface::class,
    FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization),
);
```

Cover at least: the period applied, the period switched off (nothing erased), and the policy failing (nothing erased).
