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
| `account_inactivity` | `accountInactivity(): ?RetentionPeriod` | 2 years | 1–10 years | Yes | The core ([accounts nobody uses](./personal-data.md#accounts-nobody-uses)): counted from the last use of the account, never from the warning. Also the [accounts the administration deactivated](./personal-data.md#accounts-the-administration-deactivated): counted from the day they were deactivated, or last kept |
| `inactivity_notice` | `inactivityNotice(): RetentionPeriod` | 30 days | 7–90 days | No | The core: how long before that day the account, or the administration if it is deactivated, is warned. Changing it brings no deletion forward |
| `deletion_grace` | `deletionGrace(): RetentionPeriod` | 14 days | 7–30 days | No | The core (deleting one's own account) |
| `former_members` | `period(RetentionPeriodKey::FormerMembers)`, not `formerMembers()` (see [below](#former-members)) | 6 years | 1–15 years | Yes (core#1236) | The members module: counted from the day the person left. Also any module that keeps other data of former members, such as the names of people who held a position and whose account was deleted: the panel tells the administration so without naming a module (core#1340) |
| `email_log` | `period(RetentionPeriodKey::EmailLog)` | 90 days | 31–730 days | No | The core (`mail:prune-log`, core#1140): every mail in the log of mails sent, counted from the day it was written down. At least 31 days, since the mail quota and statistics count the current month |
| `cookie_consent_log` | `period(RetentionPeriodKey::CookieConsentLog)` | 3 years | 1–6 years | No | The cookies module (core#1141): every choice made in the cookie banner, counted from the moment it **expires** (`expires_at`), never from the moment it was made |
| `archived_contacts` | `period(RetentionPeriodKey::ArchivedContacts)` | 2 years | 1–6 years | No | Whichever module keeps the contact people of other organizations (core#1194): counted from the moment the organization was archived, from the last note in its history or from the last person added, whichever is **latest**. An organization in use again stops it. When it is not known since when an organization is archived, count from a later moment, never an earlier one |
| `data_requests` | `period(RetentionPeriodKey::DataRequests)` | 3 years | 1–6 years | No | The core (`personal-data:prune-requests`, core#1059): what the administration did with somebody's data, counted from the day it did it ([answering somebody](./personal-data.md#answering-somebody-from-the-panel)) |
| `internal_logs` | `period(RetentionPeriodKey::InternalLogs)` | 3 years | 1–6 years | Yes (core#1266) | The core (`internal-logs:prune`) for the role history and the impersonations, and any module that keeps a log of what its own administration does, such as a moderation log: counted from the date of each entry ([below](#internal-logs)) |
| `accounting_records` | `period(RetentionPeriodKey::AccountingRecords)` | 10 years | 6–15 years | Yes (core#1387) | The treasury module: who paid or was paid, the notes and the vouchers of a fiscal year, counted from the moment its accounts are marked as approved ([below](#accounting-records)) |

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

- **`null`**: the administration switched the period off, at its own risk. Keep the data; erase nothing for that reason. Only `guest_anonymization`, `account_inactivity`, `former_members`, `internal_logs` and `accounting_records` can be off: `period()` never answers `null` for the others.
- **`RetentionPolicyUnavailableException`**: the policy cannot be read now (the database failed, or the stored value cannot be trusted: another version, a wrong type, a value out of bounds). Stop that run and erase nothing; the next run tries again. **Never fall back to a default**: erasing is not undone. The exception never carries its cause; `reason` is `unreadable` or `malformed` (or `switched_off`, only from `formerMembers()`: see [below](#former-members)). The core logs a warning once a day (`The retention policy could not be read`, with the reason and, for `unreadable`, the failing class), so the module need not log it again.

## Former members

The period of former members can be switched off since core#1236, for an association that wants to keep the name of everybody who was in its members' register. **Read it with `period(RetentionPeriodKey::FormerMembers)`**, like any period that can be off:

| | `period(RetentionPeriodKey::FormerMembers)` | `formerMembers()` |
|---|---|---|
| On | the period | the same period |
| Off on purpose | `null`: keep the records, erase nothing | throws `RetentionPolicyUnavailableException`, reason `switched_off` |
| Cannot be read | throws, reason `unreadable` or `malformed` | the same |

`formerMembers()` stays only for modules released before the period could be off: its return type has no room for `null`, and they rely on it. They already stop at that exception and erase nothing, so no record is lost. But erasing an account reads the period too when the account has a member record, current or former, so **the accounts of members and former members cannot be deleted until the members module reads `period()`** (the others can): the page says so before switching it off. Being off is not a failure: the core logs no warning for it.

When somebody's data is erased while the period is off, their record is kept with no day to give: answer [`PersonalDataErasureDTO::retainedIndefinitely($reason)`](./personal-data.md#erasing). Switched back on, the period applies from the next run to every record already past it.

## Internal logs

One period for every record of what the administration does (core#1266). A module that keeps one deletes its own entries, daily and in batches, by the date of each entry, and reads `period(RetentionPeriodKey::InternalLogs)` like any period that can be off: `null` keeps them. What the core does with its own:

- **Role history** (`role_audit_log`): the last entry about a role an account still holds stays, whatever its age and whether it says the role was given or taken (then it was given again by hand). It goes on the first run after another entry follows it.
- **What the role history tells about the past.** Without a members register it also says [who was a member on a day](./association-member-history.md#without-a-members-register-the-role). Each batch writes down in `roles.history_known_since`, in the transaction that deletes it, since when it still tells the same of everybody. Before that moment the answer is «unknown», never «not a member», and a longer period chosen later does not bring it back. Only `RoleHistoryPruner` deletes from that table: a row deleted any other way makes the figures of the past wrong.
- **Impersonations** (`impersonation_log`): counted from when each one ended. One without an end counts from its start: it is a session that expired, since none lasts the year the shortest period does.

## Accounting records

For whoever keeps the association's books (core#1387). What goes is what may name somebody and only proves an entry: who paid or was paid, the notes and the vouchers, wherever they are copied. The amounts, the dates, the concepts and the approved accounts stay as they were.

- **Counted from the moment the accounts of the year are marked as approved** on the site, never from the day of the assembly, which may be typed years later: accounts of the past approved today would lose their vouchers the same night. A year that is not approved keeps everything.
- **What may still have to be proved waits longer.** What a grant paid for, and the other expenses of its activity, wait until it is closed and the same period has passed since its justification was due. What is of a loan, a deposit or money of others waits until nothing is left to give back.
- **The minimum is six years**, not one, since what is deleted may be asked for by law: article 30 of the Commercial Code, in case it applies, and the four years of article 66 of Ley 58/2003 and of article 39 of Ley 38/2003.
- `null` is also how a site stops the deletion while somebody looks into its accounts.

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
| `{{plazo_socios}}` | a whole clause about the record of a former member: the period and what happens when it ends (anonymized, only the membership periods and fees stay). Read with `period()`, since the period can be switched off: then it says the blocked record is kept without an end date |
| `{{plazo_baja}}` | the grace period of «Darme de baja» as an amount («14 días») |
| `{{plazo_inactividad}}` | a whole clause about accounts without activity: the period, the warning beforehand, that an account is not deactivated if the warning does not reach the person, who is left out (current members and accounts with any role besides `member`) and that accounts the administration deactivates are kept the same period and then anonymized; when the period is switched off it only says the data is kept while the account is active and until its owner asks to leave, and that accounts the administration deactivates have no end date |
| `{{plazo_invitados}}` | a whole clause about guests' data; when switched off, "se conservan hasta que se solicite su supresión" |
| `{{plazo_correos}}` | how long the log of mails sent to people is kept, as an amount ("90 días") |
| `{{plazo_cookies}}` | how long the record of a cookie choice is kept once the choice expired, as an amount ("3 años") |
| `{{plazo_contactos}}` | how long the contact people of an archived organization are kept, as an amount ("2 años") |
| `{{plazo_peticiones}}` | how long it is kept that the administration answered somebody about their personal data, as an amount ("3 años") |
| `{{plazo_registros}}` | a whole clause about the records of what the administration does (role history, impersonations and the forum's moderation log): the period counted from the date of each entry, or "sin fecha de fin" when it is switched off. Read with `period()` |
| `{{plazo_contabilidad}}` | a whole clause about who paid or was paid, the notes and the vouchers of the books: the period since the accounts are approved and what waits longer, or "sin fecha de fin" when it is switched off. Read with `period()`. Only the pieces of the treasury use it |

- `LegalPageServiceInterface::getPublishedPage()` fills them in (through `RetentionLabelsInterface`) before the placeholders like `{{nombre}}` and before the HTML is cleaned; the value is escaped. The search index reads the page through the same service, and the four legal texts (privacy, legal notice, cookies and terms, since a label may sit in any of them) are refreshed in the search index when the periods are saved. Code that shows `legal_*_content` any other way must call `RetentionLabelsInterface::resolve()`.
- The policy is read only when the text holds a label. If it cannot be read (`RetentionPolicyUnavailableException`, or any other failure) each label becomes a sentence with no number ("el plazo que la asociación tiene establecido"…); the page keeps working and never shows the label as written.
- The text a site saved is its own and never changes by itself. The template lives in `App\Infrastructure\Legal\PrivacyPolicyTemplate` (`VERSION`, `content()`): raise `VERSION` when a change should be read again by every site. The legal pages settings then offer the newer template (the saved text stores the version it is based on in `legal_privacy_template_version`, none before there were versions; «Mantener mi texto» stores `legal_privacy_template_dismissed`), with a text-only comparison of the saved text against the template. Both settings are written by the server from the code's version, never from the form. Applying the template only fills the form; nothing is stored until «Guardar».

## Tests

`Tests\Support\Privacy\FakeRetentionPolicy` starts with every period at its default. `with($key, $amount)` changes one (bounds are not checked, so a test can use 1), `disabled($key)` switches off one of the five that may be (`formerMembers()` then throws as on a site), and `failing()` makes every read throw (a `RetentionPolicyUnavailableException` unless another failure is given). Bind it over the interface:

```php
$this->app->instance(
    RetentionPolicyInterface::class,
    FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization),
);
```

Cover at least: the period applied, the period switched off (nothing erased), and the policy failing (nothing erased).
