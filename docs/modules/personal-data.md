# Personal data sources

Every module that keeps personal data says what it keeps, hands it over and erases it through one contract, so a person can download their data and leave, the administration can answer a request about any email (with an account or without one), and anonymizing an account reaches every module. A source exports and erases the same data: nothing is ever handed over that is not also erased. For the rest of the module SDK, see the [module development guide](./README.md).

`requires.core` must be the core release with #1055 or later. Every module that keeps personal data offers a source from its first version: names, emails, phone numbers, addresses, birth dates, notes and free text written by or about a person, guests' details, ids of accounts next to what they did.

## Contents

1. [Pieces](#pieces)
2. [The subject](#the-subject)
3. [Offering a source](#offering-a-source)
4. [Describing what it keeps](#describing-what-it-keeps)
5. [Exporting](#exporting)
6. [Erasing](#erasing)
7. [Reading sources](#reading-sources)
8. [Failing closed](#failing-closed)
9. [Testing](#testing)
10. [The core's own sources](#the-cores-own-sources)

## Pieces

| Piece | Where | What it does |
|---|---|---|
| `PersonalDataSourceInterface` | `App\Application\PersonalData\Contracts` | `key()`, `label()`, `describe()`, `exportFor($subject)`, `eraseFor($subject)` |
| `PersonalDataSubject` | `App\Domain\PersonalData\ValueObjects` | Whose data: `forAccount($userId, ?$verifiedEmail)` or `forEmail($email)`; `userId()`, `email()`, `isAccount()`, `matchesEmail($stored)`, `normaliseEmail()` |
| `PersonalDataCategoryDTO` | `App\Application\PersonalData\DTOs` | `label` (≤ 120), `purpose` (≤ 300), `legalBasis` |
| `PersonalDataLegalBasis` | `App\Domain\PersonalData` | Art. 6.1 GDPR: `Consent`, `Contract`, `LegalObligation`, `VitalInterests`, `PublicInterest`, `LegitimateInterests` |
| `PersonalDataExportDTO` | `App\Application\PersonalData\DTOs` | `data` (for the JSON file) and `records` (for the readable page); `nothing()`, `isEmpty()` |
| `PersonalDataRecordDTO` | same | `title` and `fields` (label → text, in order) |
| `PersonalDataErasureDTO` | same | `erased()`, `anonymized()` or `retainedByLaw($until, $reason)` |
| `PersonalDataSourceRegistryInterface` | `App\Application\PersonalData\Services` | The registered sources as classes: `all()`, `find($key)`, `unavailable()` |
| `PersonalDataReaderInterface` | same | How consumers read sources: `describe()`, `exportFor($subject)`, `exportFrom($key, $subject)`, `eraseFor($subject)`; never throws, fails closed |
| `PersonalDataErasureFailedException` | `App\Domain\PersonalData\Exceptions` | Thrown by the anonymizers when the reader could not erase: `failedSources` (keys or classes, never the person) |

## The subject

`PersonalDataSubject` is either an **account** or an **email with no account**:

- `PersonalDataSubject::forAccount($userId, $verifiedEmail)`: the account's UUID, read in lower case, and its email **only when it is verified** (a link sent to it was followed). An account whose email is not verified carries no email, and then it covers its id only. The reason: anybody can register with somebody else's address; until they prove it is theirs, the data a module kept under that address (a guest sign-up from before the account existed) belongs to whoever owns the address, not to the account. The core builds account subjects this way; never build one with an unverified address.
- `PersonalDataSubject::forEmail($email)`: an address with no account (a guest, an external contact), trimmed and in lower case.

A source matches **an account subject** by its id and, when `email()` is not null, by that address too (rows a guest left before registering). It matches **an email subject** by the stored address alone. Compare stored addresses without case or surrounding spaces: `$subject->matchesEmail($stored)` in PHP, `LOWER(TRIM(column)) = ?` with `$subject->email()` in a query.

The email is personal data itself: never put `$subject->email()` in a log, an exception message or a cache key. `PersonalDataSubject` hides it when dumped and can be serialized into a queued job.

## Offering a source

Implement `PersonalDataSourceInterface` and return the class from the provider:

```php
public function registerPersonalDataSources(): array
{
    return [ParticipantsPersonalDataSource::class];
}
```

- `key()` is `<module>.<thing>` (`game-tables.participants`), starting with the module name and a dot, with the rules of site block keys (lower-case letters, digits, `-` and `_`). Exports name their files after it, so it never changes.
- `label()` is translated: what the person reads as the section title («Participantes de mesas»).
- One source per kind of thing is clearer than one for the whole module, but keep each table in exactly one source.
- Sources are built from the container in every request or job that reads them; the registry keeps classes, never instances.

`exportFor()` and `eraseFor()` give the same answer for everybody: they never read the signed-in user, the session or the request. They run in queued jobs, commands and the panel on behalf of somebody else.

## Describing what it keeps

`describe()` returns every kind of personal data the source keeps, never an empty list, the same for everybody:

```php
public function describe(): array
{
    return [
        new PersonalDataCategoryDTO(
            __('game-tables::personal_data.categories.contact'),         // «Nombre, email y teléfono de quien se apunta»
            __('game-tables::personal_data.categories.contact_purpose'), // «Organizar la partida y avisar de cambios»
            PersonalDataLegalBasis::Contract,
        ),
    ];
}
```

The person sees it in their export and the administration in the panel; the privacy policy follows it.

## Exporting

`exportFor($subject)` returns everything the source keeps of the subject, twice:

- `data`: for the JSON file (portability, art. 20 GDPR). Named keys at the top, machine-readable values: ids, ISO 8601 dates (`TimezoneServiceInterface::iso()`), enum values. Only arrays, strings, numbers, booleans and null: the DTO refuses objects and anything that does not encode as JSON.
- `records`: for the readable page (access, art. 15). One `PersonalDataRecordDTO` per thing, with a translated title and its fields as text, label → value, dates in the display zone (`TimezoneServiceInterface::format()`). The page draws them as text, never HTML.

Return `PersonalDataExportDTO::nothing()` when the source keeps nothing of the subject; never throw for an unknown one.

Hand over what the person gave or what is about them. Never secrets (passwords, keys, tokens, endpoints), and never other people's personal data: what others wrote to the person, who else signed up, who did something to the person's record when that is the staff's own data.

## Erasing

`eraseFor($subject)` makes sure nothing the source keeps names the person any more, and says how:

- `PersonalDataErasureDTO::erased()`: the rows are gone. Also the answer when there was nothing.
- `PersonalDataErasureDTO::anonymized()`: rows stay (results, places, answers, counts) but nothing in them names the person: names replaced by «Invitado/a» or the site's anonymous name, emails, phones and free text emptied, the account id taken away. Afterwards `exportFor()` may still find rows of an account subject, but nothing in them names the person.
- `PersonalDataErasureDTO::retainedByLaw($until, $reason)`: a law makes the source keep some of it (the members' register, art. 32 LOPDGDD) until a date, for a translated reason the person is told. Everything not covered by that law is erased or anonymized all the same.

Rules:

- **Everything `exportFor()` hands over is erased or anonymized**, unless retained by law.
- **Database only, in the caller's transaction.** The reader runs every source in one transaction; the anonymizers run it inside theirs. Anything outside the database (a mailing provider, a file store) waits for the commit: `DB::afterCommit()` or a queued job with `afterCommit`. Never call an external service from `eraseFor()`: a later source may fail and roll everything back.
- **Idempotent.** Calling it twice is harmless and gives the same kind of answer.
- **Files** (pictures, uploads) are released through `MediaFileReleaserInterface` or `PrivateFileStoreInterface::release()`, which wait for the commit.
- A source never anonymizes the account itself: the core's `core.account` source does, and the reader runs it after every other source, so they all still find the account as it was.

## Reading sources

Consumers (the anonymizers, «Descargar mis datos», the panel's personal data page) read sources through `PersonalDataReaderInterface`, never by calling a source:

| Method | Answer |
|---|---|
| `describe()` | `PersonalDataDescriptionsResultDTO`: every source with its key, label, owner and categories |
| `exportFor($subject)` | `PersonalDataExportsResultDTO`: every source's export, empty ones included, sorted by key |
| `exportFrom($key, $subject)` | `PersonalDataSourceExportResultDTO`: one source; `Missing` when no module registers the key |
| `eraseFor($subject)` | `PersonalDataErasuresResultDTO`: what every source did, all or nothing in the database |

Each result has an `outcome` (`PersonalDataReadOutcome`: `Read`, `Missing`, `Failed`) and `isRead()`. A failed result carries nothing of the person and names the failing sources in `failedSources`.

`UserService::anonymize()` and `anonymizeWithContentTransfer()` call `eraseFor()` inside their transaction; when it fails they throw `PersonalDataErasureFailedException` and nothing is anonymized.

## Failing closed

A call over every source answers only when **every** registered source answered. Never a partial export that looks complete, never an erasure that stops half way:

- A class registered by a module that is not a `PersonalDataSourceInterface`, has an invalid key or one that does not start with its module, shares its key with another source, or cannot be built makes **every** export and erasure fail, anonymization from the panel included, until it is fixed. The registry lists them in `unavailable()` and warns once a day (`personal_data:warned:`).
- A source that throws, or returns something the DTOs refuse, fails the call it was part of; an erasure rolls back what every source wrote.
- The panel says which sources fail when it cannot anonymize: «No se ha anonimizado nada: estas fuentes de datos personales fallan…» with their keys (or classes, when no key could be read). The log has the detail: key, module, class, reason and the exception's class, never its message and never the person.

So a module's CI must run the contract tests before a release: a broken source blocks every site that installs it.

## Testing

Extend `Tests\Support\PersonalData\PersonalDataSourceTestCase`, set `$moduleName` and say how to build the source, how to store a person's data and in which tables it ends up:

```php
final class ParticipantsPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    protected ?string $moduleName = 'game-tables';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ParticipantsPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        // A participant: of the account for an account subject, a guest for an email subject.
        // Use $person->firstName, ->lastName, ->email and ->phone wherever the module copies them.
    }

    protected function personalDataTables(): array
    {
        return ['gametables_participants', 'gametables_status_history'];
    }

    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return true; // it keeps guests
    }
}
```

Account subjects come with an account of the person (name, public name and verified address are the person's), built by `personalDataAccountSubject()`. The common tests check that:

- the key starts with the module, the source is registered and the core reads it;
- `describe()` returns categories;
- the export of a seeded person holds data and records and encodes as JSON, and never holds anything of another person;
- after `eraseFor()` none of the person's first name, last name, email or phone digits is left in any column of `personalDataTables()`, unless the answer is `RetainedByLaw` and the table is in `retainedPersonalDataTables()` (then the date must be in the future and the reason present); an `Erased` source exports nothing afterwards, an `Anonymized` one nothing that names the person; another person's data stays;
- `eraseFor()` can run twice;
- with `storesDataOfEmailsWithoutAccount()`, the same for an email subject written with other capitals and spaces; without it, an email subject finds nothing and erasing it is harmless.

A test with another base class can use the trait `PersonalDataSourceContractTests` directly and implement `personalDataSourceOwner()`. Test the rest yourself: rows with the account's verified email are found and rows with an unverified one are not, external effects wait for the commit, what is retained by law.

## The core's own sources

| Key | What | Erasing |
|---|---|---|
| `core.account` | Name, public name, email, pending email, picture, roles | Anonymizes the `users` row (always last) |
| `core.public-profile` | Address, «Sobre mí», banner, visibility, past addresses | `UserProfileServiceInterface::forget()` |
| `core.mail-preferences` | Mail choices, pause, lines waiting for the daily digest | Deleted, with digest lines of others that name the account |
| `core.mail-subject-mutes` | Muted subjects | Deleted |
| `core.site-notifications` | Notices of the bell and their choices | Deleted, with notices others got because of the account |
| `core.web-push` | Browsers subscribed (never endpoint or keys) and push choices | Deleted |
| `core.private-messages` | Private messages the person wrote | `MessagingErasureInterface::forget()` |
| `core.proposals` | Proposed events and articles, notes for the review | Unpublished ones deleted, notes taken away (Anonymized) |
| `core.impersonations` | When the account was impersonated: dates, mode, how it ended (never who, nor their address or browser) | Kept as the security log, which only names ids (Anonymized) |
| `core.two-factor` | Whether it is on, since when, recovery codes left (never the secret or the codes) | Deleted |
