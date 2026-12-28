# Personal data sources

Every module that keeps personal data says what it keeps, hands it over and erases it through one contract, so a person can download their data and leave, the administration can answer a request about any email (with an account or without one), and anonymizing an account reaches every module. A source exports and erases the same data: nothing is ever handed over that is not also erased. For the rest of the module SDK, see the [module development guide](./README.md).

`requires.core` must be the core release with #1055 or later. Every module that keeps personal data offers a source from its first version: names, emails, phone numbers, addresses, birth dates, notes and free text written by or about a person, guests' details, ids of accounts next to what they did.

## Contents

1. [Pieces](#pieces)
2. [The subject](#the-subject)
3. [Offering a source](#offering-a-source)
4. [Describing what it keeps](#describing-what-it-keeps)
5. [Exporting](#exporting), [files the person sent](#files-the-person-sent) included
6. [Erasing](#erasing)
7. [Reading sources](#reading-sources)
8. [Failing closed](#failing-closed)
9. [Handing a copy over](#handing-a-copy-over)
10. [Testing](#testing)
11. [Short-lived technical traces](#short-lived-technical-traces)
12. [The core's own sources](#the-cores-own-sources)
13. [Accounts on their way out](#accounts-on-their-way-out)
14. [Accounts nobody uses](#accounts-nobody-uses)
15. [Accounts the administration deactivated](#accounts-the-administration-deactivated)
16. [Answering somebody from the panel](#answering-somebody-from-the-panel)

## Pieces

| Piece | Where | What it does |
|---|---|---|
| `PersonalDataSourceInterface` | `App\Application\PersonalData\Contracts` | `key()`, `label()`, `describe()`, `exportFor($subject)`, `eraseFor($subject)` |
| `PersonalDataSubject` | `App\Domain\PersonalData\ValueObjects` | Whose data: `forAccount($userId, ?$verifiedEmail)` or `forEmail($email)`; `userId()`, `email()`, `isAccount()`, `matchesEmail($stored)`, `normaliseEmail()` |
| `PersonalDataCategoryDTO` | `App\Application\PersonalData\DTOs` | `label` (≤ 120), `purpose` (≤ 300), `legalBasis` |
| `PersonalDataLegalBasis` | `App\Domain\PersonalData` | Art. 6.1 GDPR: `Consent`, `Contract`, `LegalObligation`, `VitalInterests`, `PublicInterest`, `LegitimateInterests` |
| `PersonalDataExportDTO` | `App\Application\PersonalData\DTOs` | `data` (for the JSON file) and `records` (for the readable page); `nothing()`, `isEmpty()`, `needsReview($notice, $record, $forStaff)`; `forStaff` |
| `PersonalDataRecordDTO` | same | `title` and `fields` (label → text, in order) |
| `PersonalDataErasureDTO` | same | `erased()`, `anonymized()`, `retainedByLaw($until, $reason)`, `retainedAtLeastUntil($until, $reason)`, `retainedIndefinitely($reason)` or `needsReview($answerBy, $reason, $forStaff, $restErased)`; `retainedUntil`, `atLeast`, `retentionReason`, `isRetainedIndefinitely()`, `needsReview`, `forStaff`, `restErased` |
| `PersonalDataSourceRegistryInterface` | `App\Application\PersonalData\Services` | The registered sources as classes: `resolve()` (offered and unavailable from one lookup), `all()`, `find($key)`, `unavailable()` |
| `PersonalDataReaderInterface` | same | How consumers read sources: `describe()`, `exportFor($subject)`, `exportFrom($key, $subject)`, `eraseFor($subject)`, `previewErasure($subject)`; never throws, fails closed |
| `PersonalDataBatchReaderInterface` | same | One source batch by batch, for whoever writes it down or counts it (core#1093): `readInBatches($key, $subject, $take)` |
| `ExportsPersonalDataInBatches` | `App\Application\PersonalData\Contracts` | Optional, for a source that may hold thousands of rows of one person: `exportInBatches($subject)` ([below](#a-source-with-thousands-of-rows)) |
| `PersonalDataBatches` | `App\Application\PersonalData` | `collect($batches)` joins them into one export, for `exportFor()` |
| `PersonalDataErasureFailedException` | `App\Domain\PersonalData\Exceptions` | Thrown by the anonymizers when the reader could not erase: `failedSources` (keys or classes, never the person) |

## The subject

`PersonalDataSubject` is either an **account** or an **email with no account**:

- `PersonalDataSubject::forAccount($userId, $verifiedEmail)`: the account's UUID, read in lower case, and its email **only when it is verified** (a link sent to it was followed). An account whose email is not verified carries no email, and then it covers its id only. The reason: anybody can register with somebody else's address; until they prove it is theirs, the data a module kept under that address (a guest sign-up from before the account existed) belongs to whoever owns the address, not to the account. The core builds account subjects this way; never build one with an unverified address.
- `PersonalDataSubject::forEmail($email)`: an address with no account (a guest, an external contact), trimmed and in lower case.

Any address the site's own `email` rule accepted (an international domain, a host with no dot, a quoted local part) is a valid subject: the value object only checks that there is something on both sides of the last `@` and no control characters, so no stored address can stop an account from being anonymized (the anonymizers fall back to the id alone if one ever cannot be read, and say so in their result).

A source matches **an account subject** by its id and, when `email()` is not null, by that address too (rows a guest left before registering). It matches **an email subject** by the stored address alone. Compare stored addresses without case or surrounding spaces: `$subject->matchesEmail($stored)` in PHP, `LOWER(TRIM(column)) = ?` with `$subject->email()` in a query.

The email is personal data itself: never put `$subject->email()` in a log, an exception message or a cache key. `PersonalDataSubject` hides it when dumped and **refuses to be serialized** (`LogicException`), so it never lands in clear in `jobs.payload` or `failed_jobs`. A queued job keeps the account id and the address as strings, implements `ShouldBeEncrypted` (the queue then stores the whole job encrypted, failed jobs included) and builds the subject again in `handle()`:

```php
final class ExportPersonalDataJob implements ShouldBeEncrypted, ShouldQueue
{
    public function __construct(
        public readonly string $userId,
        #[\SensitiveParameter] public readonly ?string $verifiedEmail,
    ) {}

    public function handle(PersonalDataReaderInterface $reader): void
    {
        $subject = PersonalDataSubject::forAccount($this->userId, $this->verifiedEmail);
        // ...
    }
}
```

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
- `records`: for the readable page (access, art. 15). One `PersonalDataRecordDTO` per thing, with a translated title and its fields as text, label → value, dates in the display zone (`TimezoneServiceInterface::format()`). Everything here is for people: names of roles, categories and states as the site shows them, never the stored value or a translation key (those belong in `data`). The page draws them as text, never HTML.

Return `PersonalDataExportDTO::nothing()` when the source keeps nothing of the subject; never throw for an unknown one.

Hand over what the person gave or what is about them. Never secrets (passwords, keys, tokens, endpoints), and never other people's personal data: what others wrote to the person (also quoted in a notice or an excerpt), who else signed up, who did something to the person's record when that is the staff's own data.

### A source with thousands of rows

`exportFor()` has everything of the person in memory at once: as rows, as `data` and as `records`. Some 40,000 messages, or 20,000 long ones, are more than a process may take, and then there is no copy at all for that person. A source whose rows grow with what one person does (messages, posts, notices, a log) also implements `ExportsPersonalDataInBatches` (core#1093), and a copy takes the memory of one batch:

```php
final readonly class PostsPersonalDataSource implements ExportsPersonalDataInBatches, PersonalDataSourceInterface
{
    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        return PersonalDataBatches::collect($this->exportInBatches($subject));
    }

    public function exportInBatches(PersonalDataSubject $subject): iterable
    {
        foreach (RowsInBatches::of($this->postsOf($subject), 'created_at') as $posts) {
            yield new PersonalDataExportDTO(
                ['posts' => $posts->map($this->asData(...))->all()],
                $posts->map($this->asRecord(...))->all(),
            );
        }
    }
}
```

- The person gets **the same file**. The lists of a key that goes on in the next batch are joined; only the last key of a batch may go on, and only as a list. Once another key begins it is closed. Any other value goes whole in one batch. A batch that breaks this fails the source: joining it would lose or mix something.
- `RowsInBatches::of($query, $dateColumn)` (`App\Infrastructure\PersonalData\Batches`) walks the rows by that date and the id, 200 at a time, rows without the date last. Never `chunk()` or an offset: rows that come or go meanwhile would be skipped or repeated. The date must never change once the row exists: use `created_at`, never one that moves (`updated_at`, the last notice of a group), or a row would come twice or not at all. The query brings no order nor limit of its own.
- With several keys, `SectionsInBatches::of()` (same place) gives one after another, and those with nothing with their empty value, as when all is built at once.
- Read what belongs to the rows (titles, names) for each batch, never for all of them before.
- `needsReview()` is the only batch. No batches, or empty ones, are nothing.
- An exception half way fails the source like any other: no file is left.

A source with a few rows per person (a member record, preferences, bookings) needs none of this. A module that uses it requires the core version that brings it.

### Files the person sent

A record takes the files that came with it (core#1155):

```php
new PersonalDataRecordDTO($survey->title, $fields, attachments: [
    new PersonalDataAttachmentDTO($file->original_name, $file->content_type, $file->size, function () use ($file) {
        $disk = Storage::disk('local');

        if (! $disk->exists($file->path)) {
            return null; // gone: the page says so
        }

        return $disk->readStream($file->path) ?? throw new RuntimeException('A file is there and does not open.');
    }),
]);
```

- **The content is asked for when the ZIP is written**, one file at a time, never when somebody is only looked up. The closure gives a stream from its start: a resource or a PSR-7 stream, as `PrivateFileStoreInterface::open()` does. Never read the file to build the DTO.
- **`bytes` is exactly what it takes.** Another amount means that it was read badly and the copy fails, so nobody gets half a file.
- **`null` only when the file is known to be gone**: the page says so. Anything else that keeps it from being read is an exception, which fails the source and the whole copy, so it can be tried again.
- **Never give back what `readStream()` returns as it comes.** The `local`, `public` and `s3` disks have `throw => false`: it answers `null` for any failure, and one that passes would tell the person that their file is not there any more. Ask `exists()` first, as above.
- With `PrivateFileStoreInterface::open()`, catch `PrivateFileUnavailableException` and answer `null` only when its `$missing` is true, once [tried with the real store](./private-files.md#serving-a-file). Let any other go up.
- **`contentType` is read from the bytes**, never from the name. The copy adds the extension of that type when the name has another one (`informe.html` that is a PDF goes as `informe.html.pdf`), and the page links only kinds a browser or a reader opens without running anything. The rest are in the folder too, without a link.
- The name is the one the person gave it. The copy takes away paths and hidden characters, and numbers those that repeat. Never log it.
- Only files of that person: never one that somebody else sent, even when it is about them. An export that needs a review takes none.
- The page shows them as one more field of the record, «Archivos», so the record's own fields do not list them again. `$data` may still say which answer each one belongs to.

## Erasing

`eraseFor($subject)` makes sure nothing the source keeps names the person any more, and says how:

- `PersonalDataErasureDTO::erased()`: the rows are gone. Also the answer when there was nothing.
- `PersonalDataErasureDTO::anonymized()`: rows stay (results, places, answers, counts) but nothing in them names the person: names replaced by «Invitado/a» or the site's anonymous name, emails, phones and free text emptied, the account id taken away. Afterwards `exportFor()` may still find rows of an account subject, but nothing in them names the person.
- `PersonalDataErasureDTO::retainedByLaw($until, $reason)`: the source must keep some of it for a while, until a day still to come, for a translated reason the person is told. A day that has already come is refused: once the period ends, the data is erased. Everything that reason does not cover is erased or anonymized all the same. **The reason must be true and say why it is kept.** Whatever the method is called, the contract does not tell a retention the law orders (the members' register, art. 32 LOPDGDD) from one for the association's legitimate interest (who held a post on the board): only the reason does. Name a law only when that law makes the site keep the data.
- `PersonalDataErasureDTO::retainedAtLeastUntil($until, $reason)` (core#1165): the same when nobody can say the day yet, only the earliest it could be: a post on the board still held, a member who has not left. `$until` is worked out as if what keeps it ended now, and whoever reads it is told «at least until», never a day that will not be kept. The reason says what it depends on. Not for a day that is known. The outcome is `RetainedByLaw` too, with `atLeast` as `true`: whoever does not know the mark tells it as before. Optional: `retainedByLaw()` has not changed. A module that uses it requires the core version that brings it.
- `PersonalDataErasureDTO::retainedIndefinitely($reason)` (core#1236): the same, with no day. Only when the administration switched off, on purpose, the retention period that covers it, so [`RetentionPolicyInterface::period()`](./retention-policy.md) answered `null`: never when the period could not be read (let the exception go up: the erasure fails whole), and never to avoid working out a day. Say in the reason that there is no date; never invent one far away. A module that uses it requires the core version that brings it. The outcome is `RetainedByLaw` too, with `retainedUntil` as `null`.
- `PersonalDataErasureDTO::needsReview($answerBy, $reason)` (core#1059): something was found and the source cannot tell whose it is. Two cases: **nothing was touched**, because several records share the address or it is marked as shared, or **only what could not be told apart is left**, and everything that is surely theirs was erased (a telephone written next to others with nothing to separate them). The second one is said with `restErased: true` (core#1381), and only when something did go: without it the page, the notices, the log and the answer for the person say that nobody touched anything. The request waits in both, and `$reason` only has to say why that part stays. With `restErased` the copy is handed over as usual, without that part: a source that also asked for a review when exporting would make the page say that nothing is handed over nor erased, against its own erasure. In the second one the source may find nothing the next time: with the record gone, erasing again answers `erased()` whether or not somebody corrected what was left, so `$forStaff`, and the module's guide, say to correct it first. `$answerBy` is the last day to answer the person, a month from now (art. 12.3 GDPR). The panel then says that the request is still to be looked into, and where, instead of telling it as something kept. The outcome is `RetainedByLaw` too, so whoever does not know the mark still tells the reason and the day. Its pair when exporting is `PersonalDataExportDTO::needsReview($notice, $record)`, in place of the data: the record says it to the person. Optional: a source that is always sure whose its rows are never uses it. A module that uses either, or `restErased`, requires the core version that brings them. When an account is erased by itself, by one of the daily runs, there is no request to answer: the administration is told the `label()` of the source and in how many accounts, never the reason nor whose they were (core#1272, [below](#accounts-on-their-way-out)). So the label alone must say where to look.
  Both take a last, optional `$forStaff` (core#1165): a translated note for **whoever answers the request**, with what was found and where it is sorted out («three records share this address, sort it out in Contacts»). The panel shows it when looking the person up, in the dialog of the erasure and in the notice after anonymizing an account from the users page. It is never in the JSON, in the page of the ZIP, in the dialog of somebody who leaves, in the text to answer the person, in the log nor stored: never repeat it in the reason, the notice or the record. It names nobody else, not even other people who share the address. It has at most 500 characters (`PersonalDataErasureDTO::MAX_REASON_LENGTH`), like the reason, and a longer one throws: the source then fails, and with it the deletion, the copy and the anonymization of that person. So never list records without a limit: say how many there are and where to look.

**Whoever shows what is kept** (the dialog of somebody who leaves, a panel notice) handles them all: with `retainedUntil` the day, with `atLeast` too «at least until» that day, without it (`isRetainedIndefinitely()`) that there is no end date, always with the reason. The day is what the reason says it is, not always when the data goes: a source that cannot tell whose record it is answers the deadline to look into it. So show it next to the reason as an approximate date, never as a promise («until…»), and have the reason say what the day is whenever it is not the end of the period. `PersonalDataErasuresResultDTO::retainedByLaw()` gives both kinds and `retainedIndefinitely()` only the ones without a day.

Rules:

- **Everything `exportFor()` hands over is erased or anonymized**, unless retained by law.
- **Database only, in the caller's transaction.** The reader runs every source in one transaction; the anonymizers run it inside theirs. Anything outside the database (a mailing provider, a file store) waits for the commit: `DB::afterCommit()` or a queued job with `afterCommit`. Never call an external service from `eraseFor()`: a later source may fail and roll everything back.
- **Idempotent.** A second call never fails and changes nothing stored, dates included: moving until when something is kept, or when it was anonymized, would start the wait again each time. It never starts keeping what the first one did not. Its answer may be another one: a source that keeps something and lets go of the account it belonged to no longer finds it, and says `erased()` where it said `retainedByLaw()` (core#1121). Never keep whom it belonged to only to answer the same: that would undo the erasure.
- **Files** (pictures, uploads) are released through `MediaFileReleaserInterface` or `PrivateFileStoreInterface::release()`, which wait for the commit. Never let a model event delete a file inside `eraseFor()`: `core.account` lets go of the picture through a queued job that is tried again while the store fails (core#1092).
- **Lock order**: the reader holds the account's `users` row before the first source runs (`FOR NO KEY UPDATE`, core#1057), so `users` always comes first. Among your own rows, take them in the order the rest of your code does. Never take the `users` row with `lockForUpdate()` inside `eraseFor()`: that stronger lock also stops whoever inserts a row with a foreign key to the account, and if they hold a row you need, both wait for ever (PostgreSQL cancels one of the two).
- **What other people were told.** Notices of the bell and lines of the daily digest that name the person belong to somebody else. The core forgets those that name the account. The source forgets those that name its own records, guests above all, with `NoticesNamingPeopleInterface::forget()` (core#1152): see [Notices that name people](./site-notifications.md#notices-that-name-people), with what only its time limit covers.
- A source never anonymizes the account itself: the core's `core.account` source does, and the reader runs it after every other source, so they all still find the account as it was.

## Reading sources

Consumers (the anonymizers, «Descargar mis datos», the panel's personal data page) read sources through `PersonalDataReaderInterface`, never by calling a source:

| Method | Answer |
|---|---|
| `describe()` | `PersonalDataDescriptionsResultDTO`: every source with its key, label, owner and categories |
| `exportFor($subject)` | `PersonalDataExportsResultDTO`: every source's export, empty ones included, sorted by key |
| `exportFrom($key, $subject)` | `PersonalDataSourceExportResultDTO`: one source; `Missing` when no module registers the key; `Failed` while anything registered cannot be offered |
| `PersonalDataBatchReaderInterface::readInBatches($key, $subject, $take)` | The outcome alone: each batch goes to `$take` as it comes, one for a source without batches and none when there is nothing. `Failed` may come after some were taken: throw them all away. What `$take` throws goes up and is not blamed on the source |
| `eraseFor($subject)` | `PersonalDataErasuresResultDTO`: what every source did, all or nothing in the database |
| `previewErasure($subject)` | The same `PersonalDataErasuresResultDTO` that `eraseFor()` would answer now, erasing nothing |

Each result has an `outcome` (`PersonalDataReadOutcome`: `Read`, `Missing`, `Failed`) and `isRead()`. A failed result carries nothing of the person and names the failing sources in `failedSources`. The results over every source also carry `inactiveModules`: installed modules not running now, whose data the answer does not cover, and `undeclaredModules`: running modules that did not say what they keep (see [Failing closed](#failing-closed)).

**Previewing an erasure** (core#1057). Before somebody confirms an erasure they are told what the site would keep, until when and why, and only `eraseFor()` knows it. `previewErasure()` therefore runs every source's `eraseFor()` in a transaction that is always rolled back: the rows come back, and what waits for the commit (`DB::afterCommit()`, jobs with `afterCommit`) never happens. Modules implement nothing for it, but it makes the rule «database only» of [Erasing](#erasing) matter twice: a file deleted or a service called inside `eraseFor()` would happen for real when somebody merely opens the dialog. The contract tests check it, within limits: they do not see cache writes nor your own HTTP clients (Guzzle used directly, a provider's SDK), and a test that fakes the queue, mail, notifications or events hides the effect. It fails whenever `eraseFor()` would, `retainedByLaw()` on the result gives the sources that keep something, and their days are counted as if the data were erased now (what is kept without an end has none). Inside a caller's transaction it undoes only its own writes. It costs as much as an erasure, row locks included: one subject at a time, when somebody asks for it (never while a page loads, in a list or by GET), with a rate limit on the route, and never while impersonating. What was shown may change: whoever confirms runs it again on the server.

`UserService::anonymize()` and `anonymizeWithContentTransfer()` call `eraseFor()` inside their transaction; when it fails they throw `PersonalDataErasureFailedException` and nothing is anonymized. They return an `AnonymizationResultDTO`: `inactiveModules` (they keep their data), `undeclaredModules` (they may keep some), `addressUnreadable` (the stored verified address could not be read, so only what is tied to the account's id was erased) and `retainedIndefinitely` (what a source keeps without an end, core#1236); the panel tells all four, never showing the address. What is kept until a day is not in it: the panel says nothing of it.

## Failing closed

A call over every source answers only when **every** registered source answered. Never a partial export that looks complete, never an erasure that stops half way. The reader takes what is offered and what is not from **one** lookup of the registry (`resolve()`): a class that fails to build is tried again on the next lookup, so asking twice could leave it out of both.

- A class registered by a module that is not a `PersonalDataSourceInterface`, has an invalid key or one that does not start with its module, shares its key with another source, or cannot be built makes **every** export and erasure fail, anonymization from the panel included, until it is fixed. The registry lists them in `unavailable()` and warns once a day (`personal_data:warned:`).
- A source that throws, or returns something the DTOs refuse, fails the call it was part of; an erasure rolls back what every source wrote.
- The panel says which sources fail when it cannot anonymize: «No se ha anonimizado nada: estas fuentes de datos personales fallan…» with their keys (or classes, when no key could be read). The log has the detail: key, module, class, reason and the exception's class, never its message and never the person.

So a module's CI must run the contract tests before a release: a broken source blocks every site that installs it.

**An enabled module that did not load is a broken source.** The loader registers the sources of a module before anything else of it runs, so they stay registered when it breaks later. If its provider is missing or throws while it boots, if `registerPersonalDataSources()` throws, or if the process started before the module was enabled (a worker to restart), every call fails and `failedSources` holds the **module's name**.

**Installed modules that are not running on purpose.** A module that is installed but disabled, or enabled but refused as incompatible with this core, does not register its source, yet its tables still hold personal data. It never blocks anything: every answer over all sources (`describe()`, `exportFor()`, `eraseFor()`) names those modules in `inactiveModules` (module names only, from `InactiveModulesInterface`), so no answer looks complete without saying what was left out. If the modules cannot be read, every call fails (`failedSources` holds `modules`). Consumers show the list **before** anything irreversible: an export says it does not include those modules; an erasure is announced with the advice to turn them on first, since anonymizing an account cannot be repeated (its address is gone and the panel no longer offers it). The panel does so in the confirmation dialog of both anonymize actions, which also says when the list could not be read, and repeats the names once done. When it is the person who leaves (core#1057), the grace period is the time to turn the modules on: they read the names before confirming; whoever holds `privacy.manage` is told, in the bell and by mail, when the deletion is asked for (how many accounts wait, the first day and the modules) and again three days before that day if they are still off; and if the day comes with them off, the account is erased all the same and a last notice says which modules kept their data. None of them says whose account it is.

**Running modules that did not say what they keep.** A module that offers no source may simply not implement the contract yet, so its silence is never taken for «nothing». Every answer over all sources names it in `undeclaredModules` (apart from `inactiveModules`), and it blocks nothing. The panel names it in the confirmation dialog and once done; every other consumer shows the list too. A module that really keeps nothing about people (no names, addresses, phones or free text about a person, nor accounts' ids next to what they did, here or in an external service it sends them to) says so in its provider:

```php
public function keepsNoPersonalData(): bool
{
    return true;
}
```

Offering sources and returning `true` is a contradiction, a `keepsNoPersonalData()` that throws tells nothing, and a source class somebody else registered already would be in no answer: all count as a broken source, and every call fails with the module's name. The first one leaves the privacy policy incomplete too ([privacy policy pieces](./privacy-policy-pieces.md#what-is-checked)).

**Uninstalled modules that left their data** (core#1070). A module uninstalled without deleting its data leaves tables nothing can read: they are neither exported nor erased until the module is installed and turned on again. They block nothing, and every answer names the module in `inactiveModules`, next to the ones that are not running, by the **name people read** (its `displayName`), kept in `uninstalled_modules` because the module is no longer there to be looked up. A consumer that turns module names into labels leaves a name it does not find as it comes; one that has to tell them apart asks `InactiveModulesInterface::read()`, whose `uninstalled` lists only these. Tell them apart whenever you say what to do about them: turning on a module that is not there is no use, it has to be installed again. Account deletions (core#1057) do, in the dialog and in the notices to the administration.

- The note is written in the same transaction that deletes the module's row, and goes when the module is turned on again or is uninstalled deleting its data (also when it is put back only for that, without turning it on). A module on the site again but never turned on is still named: its old tables are nobody's yet. When the notes cannot be read, nothing is uninstalled.
- No note is left only when the module says it keeps nothing (`keepsNoPersonalData()`), or was never installed. One that does not say it is named even without tables or settings, since sending data to another service counts as keeping it. The module is asked while its files are there, without registering or booting it. Whatever cannot be told (no provider, an incompatible module, a hook that throws, a contradiction) leaves the note.
- Deleting the data undoes the migrations of the version that is there. When it is put back only for that and none of them had run, the note stays and the panel says that no table was deleted: an earlier version's tables may still be there. Put back the version that ships those migrations and delete the data with it. Turning the module on takes the note away without deleting them, so do it only for a module that never had tables: turn it on and off, then uninstall it deleting its data.
- The uninstall dialog says it before confirming. Delete the data when uninstalling a module that will not come back.

**Known limit.** Modules uninstalled before core#1070, and those taken away by hand (their folder and their row deleted without the panel), left no note, so **no answer names them**. Nor is there one when tables of an earlier version outlive a deletion asked for with a version that no longer ships their migrations: a module with no note from before (it was never uninstalled, or has been turned on since) leaves none even if that version undid nothing, and one that undid only some leaves none for the rest. A module that drops a table does it in a migration, and never takes away one that ran.

## Handing a copy over

Since core#1058 a person downloads a copy of their own data from their account settings. Three pieces, apart on purpose:

| Piece | Where | What it does |
|---|---|---|
| `PersonalDataArchiveBuilderInterface` | `App\Application\PersonalData\Services` | `build(PersonalDataSubject, $destination)` writes the ZIP, for an account or an address alike, and answers a `PersonalDataArchiveDTO` (`written`, `bytes`, `failedSources`, `inactiveModules`, `undeclaredModules`) |
| `DataExportsInterface` | `App\Application\PersonalData\Services` | The person's requests: one a day, the queued work, the file, who gets it, when it goes |
| `SecondFactorProof` | `App\Application\TwoFactor\Services` | `isRequired()` and `accepts()`: a code of the app or a recovery code, asked after the password |

**The ZIP** holds `index.html` (what is kept, why and on what legal basis, then each record as text) and `datos/<source key>.json` per source, empty ones included. Your source's `label()`, `describe()` and `records` are what the person reads; `data` goes to the JSON file as it is. The page stands alone: no scripts, nothing loaded from anywhere, every value escaped. A label and a purpose go in one line, so a full stop at their end is dropped. The modules left out (turned off, incompatible or uninstalled leaving their data, all told as «not active») and the ones that did not say what they keep are named apart, before asking for a copy, in the mail, next to the download and at the top of the page, so a module that keeps nothing says so (`keepsNoPersonalData()`). A source whose `exportFor()` throws leaves no file at all.

The page never says until when something is kept, since `exportFor()` does not tell it. A source that keeps something of whoever left says it in that record, as the member record does: why, and until which day, «at least until» when that day is not known yet, or that there is no date when the administration switched its period off.

**The person's files** (core#1155) go under `archivos/<source key>/`, linked from their record on the page and listed as `attachments` in the source's JSON file (`name`, `type`, `bytes`, `status`: `included`, `left_out` or `gone`, `file`), after `data` and only when there is one. See [files the person sent](#files-the-person-sent). They take 200 MB at most in a copy somebody asks for from their account (`DataExportRules::MAX_ATTACHMENT_BYTES`), and what is left of the panel's 20 MB in one made by the administration. One that does not fit is not opened, a smaller one after it may still fit, and the page names it, with its size, and says to ask the association for it. A copy never takes the last 512 MB of the disk: it fails instead.

**Memory.** Sources are read one by one and each batch by batch, written to disk and let go, so what counts is the largest batch (core#1093): 45,000 private messages take what 20,000 do. A source that gives everything at once is one batch: [when to do otherwise](#a-source-with-thousands-of-rows).

**A process that dies.** Out of memory or of time there is nothing to catch, so the reader says which source it reads before reading it (`SourceReadingWatch`). It forgets it as soon as the source ends, so what dies later blames none. A copy somebody asks for from their account keeps it in `personal_data_exports.reading_source`, and only *Privacidad* tells it, apart from the sources that fail: that one may be right, and hold too much of one person. Anything else that PHP itself ends (looking somebody up, a copy or an erasure from the panel, the daily runs) is told for a week on *Datos personales*. Both leave the key in the log. Never whose data it was.

**The builder** writes in a folder of its own next to the destination and moves the ZIP into place once whole, with mode `0600`. The caller chooses a destination no web server serves, decides who may ask and hands the file over. `PersonalDataArchiveException` never carries the person's data: it names sources by key, or an unexpected exception by class and place.

**The person's own copies** (`DataExportsInterface`):

- Asked for with the password and, with two-factor authentication on, a code, on the limiter `two-factor-manage` that every route taking a code shares.
- One every 24 hours per account, decided holding its `users` row (`AccountRowLock`). A failed one, or one whose file the server lost, does not count. Still under that lock, `request()` compares the password the request was checked with (its `AccountPasswordMark`) with the one the account has now, and only then, last of all, proves the second factor: a password changed meanwhile refuses the request, and a refused request uses up no code.
- The mail that a copy was asked for is queued before the work, so it is read before there is anything to download; when the work cannot be queued, a second mail says there will be no copy.
- Kept 7 days on the disk `personal_data_exports` (`storage/app/personal-data-exports`), under a random name. That folder must be the same for the web and the queue workers and survive restarts; when a file is gone the page says so and another copy can be asked for at once.
- Handed over only with a signed address **and** the session of the account that asked. Anybody else, an administrator impersonating it included, gets the 404 of a copy that does not exist.
- `personal-data:prune-exports` runs every hour: it deletes what expired, gives up requests whose job was lost and cleans leftovers. Copies, ready or being prepared, also go when the account is deactivated or anonymized and when its password changes (`UserPasswordChanged`: from the profile, with the link of a forgotten one or from the panel), so whoever followed the mail's advice takes them from an intruder with a session open. In that last case the request stays as `withdrawn` and still counts for the 24 hours, except for a copy that had already lost its file. Each request keeps a keyed fingerprint of the password it was asked for with (`AccountPasswordMark`): with another password the copy can no longer be downloaded or handed over, even when taking it away failed, and the cleaning finishes it. A hash stored again at sign-in after changing the hashing cost counts as another password.
- When a source fails, the person is told without details and the panel page «Privacidad» names the failing sources, by their label when it can be told.

Modules do nothing for this beyond their source.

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

Account subjects come with an account of the person (name, public name and verified address are the person's), built by `personalDataAccountSubject()`. `PersonalDataPerson::$email` is written as a person may type it, with capitals and spaces around: store it as it comes, so a source that compares addresses with case or spaces (a plain `where`) fails. For an email subject the tests check that the declared tables hold it exactly as given: seeding `$subject->email()` is refused. A module whose own code normalises addresses on every write says so by overriding `normalisesStoredEmails()`. The common tests check that:

- `personalDataTables()` is not empty and its tables exist, and what `seedPersonalData()` stored shows up in them (a name, the address, the phone or the account id): a seed that writes elsewhere fails instead of passing an empty scan;
- the key starts with the module, the source is registered and the core reads it;
- `describe()` returns categories;
- the readable version (`label()`, `describe()` and `records`) shows no translation key, mail category key or stored value in snake case (`pending_review`): the person reads it. A stored value of one word (`draft`) cannot be told from any other word, so test those yourself;
- the export of a seeded person holds data and records and encodes as JSON, and never holds anything of another person;
- after `eraseFor()` none of the person's first name, last name, email or phone digits is left in any column of `personalDataTables()`, except the columns listed in `retainedPersonalDataColumns()` (table → columns) when the answer is `RetainedByLaw` (with its reason, and a date in the future unless it is kept without an end); whole tables cannot be exempted; an `Erased` source exports nothing afterwards, an `Anonymized` one nothing that names the person; another person's data stays;
- `eraseFor()` can run twice: the second call does not fail and leaves every row of `personalDataTables()` as the first one left it, every date included. It runs one day later; only `updated_at` may move, since a row may be saved again with what it already held. It may answer `erased()` where the first one said `retainedByLaw()`, never the other way round;
- a source with batches gives in them the same data and records as `exportFor()`, in the same order. The seed seldom fills more than one: test in the module's own test that more rows than fit in a batch, all of the same second, come once each;
- a note for whoever answers (`forStaff`, core#1165) is neither in the reason nor in the export. The common checks seldom reach the case a source cannot tell: call `assertPersonalDataNoteStaysApart($answer)` with both answers in the test of that case
- the core can preview it: every row stays as it was, and no file is written or deleted, no job queued or run, no mail, notification or HTTP request sent meanwhile. Never call `Queue::fake()`, `Mail::fake()`, `Notification::fake()`, `Event::fake()` or `Bus::fake()` in `setUp()` or `seedPersonalData()`: the test would pass without seeing anything. Cache writes and your own HTTP clients (Guzzle used directly, an SDK) are never seen: check those in a test of yours;
- with `storesDataOfEmailsWithoutAccount()`, the same for an email subject written with other capitals and spaces; without it, an email subject finds nothing and erasing it is harmless;
- what `needsReview()` says is what was done (core#1381). Store the case the source cannot tell and call `assertPersonalDataReviewIsTrue($subject, $person, $left)` in place of `eraseFor()`: without `restErased` no row may change, and with it something went, and what still names the person is in `$left`, the columns of what could not be told apart (table => columns), and only there. It gives the answer back, for the checks of your own.

Columns cast as `encrypted` hold ciphertext, so the scan never finds anything in them: a module that keeps personal data in one checks in its own test that `eraseFor()` empties it.

A test with another base class can use the trait `PersonalDataSourceContractTests` directly and implement `personalDataSourceOwner()`. For whoever consumes the sources, `Tests\Support\PersonalData\OffersPersonalDataSources` chooses which ones the core offers (`offerPersonalData()`), which modules are not running or were uninstalled (`withInactiveModules()`) and which did not say what they keep (`withUndeclaredModules()`). Test the rest yourself: rows with the account's verified email are found and rows with an unverified one are not, external effects wait for the commit, what is retained by law, encrypted columns.

### A module that keeps no personal data

Use the trait `Tests\Support\PersonalData\AssertsNoPersonalData` in a `ModuleTestCase` with `$autoEnableModule = true`:

```php
$this->assertModuleKeepsNoPersonalData('my-module', [
    'mymodule_links.label' => 'The text of a link, written by the site',
]);
```

It checks that the module says so, offers no source and is not named by the reader, and it reads the tables its migrations create. It **fails closed**: every column needs a written reason why it holds nothing about anybody, whatever it is called. Only these need none:

- dates, flags and numbers, unless their name ends in `id`, `ids` or `by`, or sounds like a birth date, an age (not the limits of an activity: `min_age`, `age_limit`), a phone, an IP, a document, a member number, an owner, somebody a thing is assigned to, a postal code or coordinates (`lat`, `lng` and `lon` too);
- the table's own `id`, when it is its primary key and no foreign key to an account or somebody else's table;
- foreign keys to another table of the module, or to a thing of the core (events, articles, galleries, photos, tags, hero slides, menu items, media files, modules, roles, permissions).

What it cannot read needs a reason too, under the name the failure gives: a migration with raw SQL, a rename or a table without a literal name (its file name), a table that is not there or belongs to somebody else (the table), and a module with no migrations at all (`migrations`). The reason given for a whole migration has to cover everything in it, the tables it creates or renames included: their columns may not be checked one by one. A reason that matches nothing any more fails.

**What it does not see**, to be reviewed by hand before returning `true`:

- an own `id` the module fills with an account's, when no foreign key says so (one row per account);
- the module's **settings** (`getSettingsSchema()`, its settings pages): accounts' ids or somebody's email, such as who receives a notice;
- **data sent to an external service**: it counts as keeping it, even when the module has no table at all (a mailing provider, a chat, a spreadsheet);
- what it writes into the core's tables, the cache, files or logs (for the cache, see [short-lived technical traces](#short-lived-technical-traces));
- whether a reason is true.

Any of these with personal data means the module offers a source for it instead.

## Short-lived technical traces

Rate limits and counters that must not count the same visitor twice remember who came for a while: a digest of the IP address, or an account's id, under a key of the cache. A digest of an address is still personal data, but it is there for minutes or hours and says only that somebody came, so it is gone before anybody could be given a copy of it. It therefore needs **no source**, and a module that keeps nothing else may still return `true` from `keepsNoPersonalData()`, as long as all of this holds:

- it lives **only in the cache**, never in a table, a file, a setting or a log;
- it is stored **with an expiry of a day at most**, never with `forever()` nor `rememberForever()`;
- neither the key nor the value holds an address, an email or a name as it is. Named limits (`RateLimiter::for()`) are digested by Laravel. What you store yourself (`RateLimiter::hit()`, `Cache::add()`) is stored as you write it: digest it first with a key, `hash_hmac('sha256', $request->ip(), config('app.key'))`;
- it is used only to limit or to avoid counting twice, never to tell who somebody is, nor copied elsewhere.

Anything else (a longer time, a table of the module, a trace next to what somebody did) is personal data like any other and needs a source.

**When it is really deleted** depends on the store. With the database, the default one, Laravel deletes an expired row only when the same key is asked for again, so the core runs `cache:prune-expired` every day (core#1170): it deletes the expired rows of the cache and of its locks, in batches, and never waits for a page: a row in use at that moment is left for the next day. A trace is therefore there for its expiry and, normally, up to a day more: longer when its row was in use, a run failed or the scheduler was stopped, until a later run deletes it. It cleans the tables of every store with the `database` driver in `config/cache.php`, also when the site uses another one now, since moving to it leaves the old rows behind. Redis deletes what expires by itself. The `file` store does not, and nothing cleans it: do not use it on a real site.

## The core's own sources

| Key | What | Erasing |
|---|---|---|
| `core.account` | Name, public name, email, pending email, picture, roles, when a link to reset the password was asked for (never the link), the day its deletion is due, when it was last used and the warning for not using it (core#1060), why the administration deactivated it when its owner was told (core#1317), when the terms were accepted on creating it and which version (core#1308) | Anonymizes the `users` row (always last) and deletes the row of `password_reset_tokens`; the picture is deleted after the commit. That row also goes when the address changes, when the account is deleted for good and, once expired, every day (`auth:clear-resets`) |
| `core.public-profile` | Address, «Sobre mí», banner, visibility, past addresses | `UserProfileServiceInterface::forget()` |
| `core.mail-preferences` | Mail choices, pause, lines waiting for the daily digest | Deleted, with digest lines of others that declare the account |
| `core.mail-subject-mutes` | Muted subjects | Deleted; the titles stored with everybody else's are emptied, for an address without account too (core#1228). Not by what a module erases outside the core, such as guests past their period |
| `core.site-notifications` | Notices of the bell and their choices | Deleted, with notices others got because of the account or that declare it (core#1152) |
| `core.web-push` | Browsers subscribed (never endpoint or keys) and push choices | Deleted |
| `core.private-messages` | Private messages the person wrote, who may write to them, whom they blocked (public name) and their reports (reason and note, never the copy), and what the moderation decided about them: messages hidden and private messages withdrawn, with the reasons written for them (core#1317) | `MessagingErasureInterface::forget()` |
| `core.proposals` | Proposed events and articles, notes for the review, texts written in the module requests of an event (core#1198) | Unpublished ones deleted, notes and request texts taken away (Anonymized). The daily `proposals:purge-rejected` deletes any unapproved one left in an anonymized account (core#1221) |
| `core.impersonations` | When the account was impersonated: dates, mode, how it ended (never who, nor their address or browser); for an administrator, the impersonations they did with their address and browser (never whom) | Kept as the security log until the period `internal_logs` of the [retention policy](./retention-policy.md#internal-logs) ends (Anonymized): it names the target by id only; the administrator's address and browser are emptied |
| `core.role-history` | Which roles the account was given or lost and when, never who did it, with the ones it holds that no entry explains (core#1266); for whoever manages roles, the changes they made (never on whose account) | Kept until the period `internal_logs` of the [retention policy](./retention-policy.md#internal-logs) ends, naming the account by id only (Anonymized) |
| `core.legal-page-versions` | Which legal pages the account saved, and when, never their text (core#1286); the versions stay: they prove what a page said on a date, and they may hold personal data written in the texts | Never deleted by the application, naming the account by id only (Anonymized) |
| `core.data-requests` | What the administration did with the person's data (core#1059): a copy handed over or an erasure, and when, never who did it; for an administrator, what they did, never with whom | Kept until the period `data_requests` ends (RetainedByLaw), with no address, only its fingerprint |
| `core.data-exports` | When the person asked for a copy of their data (never the copy nor where it is) | Deleted, the files after the commit |
| `core.two-factor` | Whether it is on, since when, recovery codes left (never the secret or the codes) | Deleted, `users` held first |
| `core.email-log` | Mails the site sent to the address (core#1140): date, subject and status. Found by the address alone, so an account only by its verified one | Anonymized: address, subject, error and the provider's identifier emptied, status and dates kept for the quota and the statistics. The address is also taken from `sender` |

**What the log of mails sent does not find.** It has no account ids, only addresses. These rows stay until the `email_log` period of the [retention policy](./retention-policy.md) ends (90 days by default):

- mails to an address the account had before, or to one it never verified. The core keeps no list of past addresses. `forEmail()` with that address does find them;
- a mail that leaves while the erasure runs, or later to a plain address (a guest's);
- a subject that names the person in a mail to somebody else.

## Accounts on their way out

A person deletes their account from «Ajustes de la cuenta → Seguridad» (core#1057), and the site deletes unused ones (core#1060), through one service, `AccountDeletionInterface` (`App\Application\AccountDeletion\Services`):

1. `request($userId, $reason)` (`AccountDeletionReason`: `self`, `inactive`) **deactivates** the account at once (`UserDeactivated`), closes every session and «remember me» of it, and writes a row in `account_deletions` with the day its data goes: the grace period of «Privacidad» counted from now. That day was promised in the mail, so a later change of the period does not move it.
2. Its owner gets a mail (mandatory category `core.account-security`) with a signed link, valid until that day. Opening it only asks to confirm; confirming **restores** the account (`UserRestored`) and signs nobody in. It works once, and only for that request: an account restored or deactivated by the administration has no row, so no link brings it back. If the mail cannot be sent, whoever asked is told on screen to write to the administration.
3. `accounts:complete-deletions`, daily, **anonymizes** the accounts whose day has come (`UserAnonymized`), each one checked again under a lock. One that fails stays deactivated, is tried again on the next run and is told to whoever holds `privacy.manage` (how many and which sources, never whose), category `core.account-deletions`.

**What an erasure leaves** is told once it is done, since it cannot be repeated (`ModulesLeftOutNotification`, one for the whole run, whether the accounts were asked for or unused): how many accounts left something, the modules that did not follow and, for each source that answered [`needsReview()`](#erasing), its name and in how many accounts (core#1272), apart those where nobody touched anything and those where all but a part was erased (core#1381). An account that leaves both counts once. `AccountEraser` gathers it for every run, the one over [deactivated accounts](#accounts-the-administration-deactivated) too, which tells it in its own notice. If nobody could be told, the log keeps the numbers and the source keys.

It is refused, changing nothing (`AccountDeletionRefusedException`), for `inactive` unless the account is [really unused and was warned](#accounts-nobody-uses), while impersonating, for the only active administrator, when the grace period cannot be read and while any personal data source fails. Without a readable grace period nobody can leave; a source may fail with everybody's data or only with one person's. Either way the administration is told what fails, once a day per cause, in the same category.

**Restoring one from the panel** («Restaurar» on the users list and page, core#1271), on its way out or [deactivated by the administration](#accounts-the-administration-deactivated), goes only through `AccountRestorationInterface::restore()`. It takes the account's row first (`AccountRowLock`), as every erasure does, and reads the account again before deciding. If the restoration comes first, the run finds the account in use and leaves it. If the erasure comes first, nothing is restored (`anonymized`), and whoever pressed the button is told, also when it happened with the page or the dialog already open. One that somebody restored before is no error (`already_active`). The account, its request to be deleted and the roles over their maximum of people change together or not at all. Modules hear `UserRestored` before the `UserRolesChanged` of those roles, here and with the link of the mail (`AccountReturn`). Never call `restore()` on an account read earlier: an anonymized account would be active again. The other way round, «Anonimizar» on the users list and page is refused (`not_deactivated`) for an account restored before it was confirmed. «Datos personales» does take accounts in use, on purpose.

Deleting the account does not end anybody's membership of the association. The preview (`associationMember`) and the mail say so to members, and also when it cannot be told whether somebody is one.

For a module this is nothing new: `UserDeactivated`, then either `UserRestored` or `UserAnonymized` ([account events](./account-events.md)). A listener of `UserDeactivated` that fails stops neither the deletion nor its mail: it is logged. During the grace period the account is deactivated and its data must stay: never erase anything on `UserDeactivated`. A module that is switched off when the day comes, or that was uninstalled leaving its data, keeps it for good, and one that does not say what it keeps (`undeclaredModules`) may keep some: the dialog names each kind to the person, with what the administration will be asked to do, and the administration is warned in time, at once when a person asks and together with the others a few days before the day comes ([Failing closed](#failing-closed)).

## Accounts nobody uses

`accounts:sweep-inactive` (core#1060, `InactiveAccountsInterface`), daily at 09:30 in the display zone, warns the accounts nobody uses and puts on their way out, with the reason `inactive`, the ones whose period is over.

**When an account was last used** is `users.last_active_at`, written only by `AccountUse`: at every sign-in (site and panel, after the second factor) and once a day at most by the middleware `RecordAccountUse`, in the web group and the panel. Never while impersonating, in either mode. Failing to write it down, even without the column while a deployment has not migrated yet, is logged once a day and never costs the request. Cancelling a deletion counts as using the account, since its link signs nobody in.

An account not used since this was deployed has no value, and no migration makes one up: it counts from the settings row `account_use_counted_since`, written by the first daily run, or from its creation if later. A row that is there is never written again. While it is missing (the run that writes it), unreadable, malformed or still to come, nobody is warned nor deactivated.

**Who is left alone** (`InactiveAccountRule::isKept()`): current members of the association (by their role or, without it, by the members register a module keeps: `AssociationMemberHistoryInterface::membersOn()`, where unknown counts as a member: see [below](#who-is-a-member)), accounts with any stored role but `member` (paused ones too), bots, and deactivated or anonymized accounts. If anything cannot be read, that account is not touched.

**When it goes** (`InactivityPeriods`). Both must hold, and `AccountDeletionInterface::request()` checks them again with the account locked, refusing with `not_inactive` otherwise, so no caller gets around them:

- `account_inactivity` is over, counted from the last use, never from the warning.
- It was warned with the whole `inactivity_notice`: the day named in the mail has come, and that is never earlier than the notice counted from when the mail left. Whoever is warned late (a shorter period, one switched on again, a run that was missed, the limit below) goes later by as much.

**The warning** (`AccountInactivityNotification`, mandatory category `core.account`) is written down in `account_inactivity_notices` and committed first, and only then sent, never queued and with nothing pending, so the row of the mail log a bounce has to find is there for everybody as soon as it is written, not only once a transaction ends (core#1270). It counts only with proof: it left, and the row of the mail log that is its own (`mail_id`) did not bounce and still has the provider's identifier, without which no bounce would find it. After three days like that it has arrived for good (`arrived_at`), whatever the mail log keeps later, unless a mail to that address bounces before the day comes. `OutgoingMail` answers this for these warnings and for the notices about [deactivated accounts](#accounts-the-administration-deactivated). These rules decide the rest:

| Case | What happens |
|---|---|
| The mail could not be sent, or was stopped | Not a warning: tried again on the next run |
| The provider says that it bounced, at once or later, or the mail log does not say what became of it (it could not be written down there, was emptied before anybody looked, or that address was [erased from it](#answering-somebody-from-the-panel) meanwhile) | Not a warning either: found out by the next run, whatever the day, the account stays, the administration is told once, and it is warned again once this warning expires |
| The run dies while sending it | Not a warning, even if the mail left: another one goes on the first run an hour later or more, with the whole notice |
| It was given by a version that did not keep which mail it was | Not a warning: the first run forgets it and gives another one, with the whole notice. One known to have bounced waits as above |
| Two runs at once | The second one finds the account taken and does not warn it again |
| 30 days after the day it named, and the account is still there | The warning expires and another one goes. It would be unfair to act on a day that went by long ago |
| The account was used, deactivated or restored, joined the association, got a role, or the period is longer now | The warning is forgotten |
| It is not known any more whether the account is of a member of the association (see [below](#who-is-a-member)) | The warning is forgotten too, and another one goes, with the whole notice, once it is known |
| The period is switched off, or the site's sign-in is closed | Nobody is warned nor deactivated, and that run forgets the warnings: nobody could sign in to keep their account |
| The period cannot be read, or no mail would leave now | Nothing is done, nothing is forgotten |
| More than 100 mails in one run, deactivations first and then warnings, failed tries included | The rest wait for the next one, and the deactivation of whoever was not warned with them. All the accounts from before the deployment reach the end of the period on the same day, and would use up the site's mail quota |

**What it cannot know.** That a mail did not bounce is not that somebody read it:

- Only Amazon SES and Resend tell the site of bounces, once their notices are set up. Without them every mail stays as sent, and one that lands in the spam folder does not bounce. The warning counts in both cases.
- The mail log writes its row once the provider has taken the mail. A bounce that came in that instant, before the row is written, would find nothing and be lost.

The grace period comes after, with a mail of its own to come back. The notices about [deactivated accounts](#accounts-the-administration-deactivated) have the same limits.

### Who is a member

An account of somebody who holds the association member role is always left alone. Without the role, it depends on the members register, and two cases must be known:

- **A register that only counts today's members** (`AssociationMemberCountProviderInterface` without `AssociationMemberHistoryProviderInterface`) answers «unknown» for everybody. Nobody is warned nor deactivated while that module is enabled. Each run that leaves accounts past their period alone for this logs one warning with how many they are (`membershipUnknown` in the sweep), and none when there are none.
- **When the module with the register does not run** (disabled, uninstalled, refused as incompatible with this core, or failing to start), only the role is left to tell, and a member without the role would pass for somebody who is not. The site remembers that there was a register (core#1260) and answers «unknown» for everybody without the role: nobody is warned nor deactivated until a module offers one again, with the same line in the log. The warnings already given are forgotten, so whoever is no member is warned again from the start once it is back.

`MembersRegisterMemoryInterface` keeps it, in the settings row `members_register_seen_at`: each run of `accounts:sweep-inactive` writes it down while a module offers the history or the count, also with the period switched off. That the row is there says it, whatever it holds. Only the administration takes it away, from a notice on the «Privacidad» page that shows while the register is missing and the period is on: a dialog with a required box, after which only the role tells, as on a site that never had a register. The warnings given until then are forgotten with it, so whoever is past the period is warned first, with the whole notice. Nothing else asks this service: today's count, the history and what is built on them still answer from the role when no module offers a register.

**What it cannot know**: a register that stopped before the first run of the version that brings this, or that came and went between two runs. The site takes itself for one that never had it.

### Mails and notices

**The mail with the link to come back** is sent at once for this reason, not queued, so that each one counts towards the sending limit before the next account is deactivated. If it does not leave, with an error or without one, it is queued, and the administration is told that it may not arrive.

**The administration** gets one notice for the whole run (`InactiveAccountsNotification`, category `core.account-deletions`), never one per account: how many were deactivated and when their data goes, the modules that would not follow, how many failed and which sources stopped them, how many warnings bounced or are not known to have arrived and how many may not get the link to come back. Never whose they are. Logs carry account ids and numbers only.

A module has nothing to do: it hears `UserDeactivated` and then `UserRestored` or `UserAnonymized`, as for any other account. When an account was last used is private: never show it, nor build anything on it.

## Accounts the administration deactivated

**Telling its owner** (core#1317). The panel deactivates through `AccountDeactivationInterface::deactivate($actorId, $userId, ?$reason)`, which holds the account's row and reads it again: one its owner deleted meanwhile is left as it is. Whoever does it says first whether the owner is told, with nothing chosen beforehand, since an account is also deactivated because its owner asked. With a reason, `AccountDeactivatedNotification` (mandatory category `core.decisions`, by mail only) tells them why and how to ask for a review, although the account is already deactivated. `mailFailed` says that the mail will not leave, and the panel says so. The reason is kept in `account_deactivation_reasons` only while the account is deactivated: restoring, deactivating again and anonymizing delete it, and a mail still waiting then says nothing. Whoever asked to leave, or left for lack of use, never gets this mail.

An account deactivated from the panel does not stay for ever (core#1265): `accounts:sweep-deactivated` (`DeactivatedAccountsInterface`, `App\Application\AccountDeletion\Services`), daily after the run above, **anonymizes** it once `account_inactivity` is over, counted from the day it was deactivated. Only accounts with no row in `account_deletions`: whoever asked for their deletion, or left for lack of use, keeps [their own day](#accounts-on-their-way-out). Never bots, anonymized accounts nor accounts in use. Members of the association and accounts with roles are included, since nobody uses them any more.

Its owner cannot sign in to keep it, so it is **the administration that is told**, `inactivity_notice` before, and that may keep it. The dates follow the rules of the accounts nobody uses (`InactivityPeriods`), with the last use replaced by the day it was deactivated or, if later, was last kept. Both must hold, and are checked again with the account locked, right before its data goes: the period is over, and the notice was given with the whole term.

**Keeping one** (`keep()`, «Conservar» on the users list and page, for whoever could restore the account) starts its period again without reactivating it. Refused while impersonating. `keptUntilAmong()` gives the earliest day each one may be anonymized from, empty while the period is switched off or cannot be read. Table `deactivated_accounts`: when it was kept, which notice named it and the day it said. Restored or deactivated again, the row goes and it starts from zero. An account without a row counts all the same, also one deactivated before this existed.

**The notice** (`DeactivatedAccountsNotification`, category `core.account-deletions`), one for the whole run at most, says how many and from which day, never whose, and leads to the list of users filtered by them. Its accounts are taken first, then it is sent at once, never queued and with nothing pending, and only then written down as sent (`deactivated_account_notices`). Each person is told the way they chose: by mail or, for whoever turned these off by mail, in the bell. One person told is enough. The others get it in the bell besides.

| Case | What happens |
|---|---|
| Nobody was reached: the mail did not leave, was stopped, or nobody holds `privacy.manage` | Not a notice, and it is not in the bell either. Tried again on the next run |
| Nobody wants these notices, by mail nor in the bell | No account is anonymized |
| Everybody who wants them by mail paused their mails | The period waits, and nothing goes into the bell: a pause is no choice of the bell. Told of on the first run after it ends, and the whole term counts from that notice |
| What somebody chose, by mail or in the bell, or their pause, cannot be read | That person does not count as told and gets no mail. When somebody else is told, the notice still goes into their bell, without counting |
| It bounced for everybody who was told by mail, or the mail log no longer says what became of it (emptied, or that address erased from it) | Not a notice: the accounts stay. No other notice goes for seven days, whatever comes due meanwhile, so that an address that bounces is not written to every day. Then all of them are told of in a new one, whose whole term starts again. After three days without a bounce a notice has arrived for good |
| The run dies while sending it | Not a notice: told of again on the next run |
| 30 days after the day it named, and the account is still there | The notice expires and another one is given |
| Restored, kept, on its way out, or the period is longer now | The notice is forgotten |
| The period is switched off | Nothing is anonymized, and the next run forgets the notices. Who was kept is not |
| The period cannot be read | Nothing is done, nothing is forgotten |
| A source fails for one account | That account waits for the next run and the administration is told which source, in the same notice. The others go on |
| Two runs at once | The second one waits for the rows of the first and finds them taken, or the account already anonymized |

`waitingForANotice()` counts the accounts kept because no notice arrived, or nobody would learn it: every one that should have been told of a day ago or more. Right after a shorter period, one switched on or the installation, that includes the ones the next daily run will tell of. `mailPaused` says that only a pause stops it. The page «Privacidad» says how many, why and what to do, never who paused. The day the panel shows is the earliest one, and moves on while no notice arrives.

Logs carry account ids and numbers only. A module has nothing to do: it hears `UserAnonymized`, as for any other account.

## Answering somebody from the panel

*Personas → Datos personales* (core#1059, `privacy.manage`, the administration alone) answers whoever asks for their data or wants it erased, with an account or without one. Everything goes through `PersonalDataRequestsInterface` (`App\Application\PersonalData\Services`), which checks on **every** call the permission, that nobody is impersonating (looking up included, since it takes data out of the database's transaction) and that the person is still who was looked up.

**Whose data an address asks for:**

| The address is | Asked as |
|---|---|
| The verified one of an account, deactivated ones too | `forAccount($id, $address)`: the account and what was kept under the address as a guest |
| Nobody's, or of an account that did not verify it, or that waits for it to be confirmed | `forEmail($address)`. Those accounts are pointed at and nothing of them is included |
| Verified by several accounts, written with other capitals | Refused: nobody can tell whose the guest data is |

From a user page the account is asked for by its id, with its address only when it is verified. Asking with `forEmail()` for the address of an account would leave data out without saying so: sources that go by account answer that there is nothing.

- **Looking up** says how many records each source has, never what they are. It reads one source at a time, batch by batch.
- **A copy** is the ZIP of [`PersonalDataArchiveBuilderInterface`](#handing-a-copy-over), at most `PersonalDataRequestRules::MAX_COPY_BYTES`. It is deleted from the disk as soon as it is open, before a byte is sent, so a download cut short leaves nothing behind; what a dead process leaves goes with the hourly `personal-data:prune-exports`. The entry of the log is written before it is handed over.
- **Erasing** counts again what each source has and shows `previewErasure()`, and the erasure carries what was shown (`PersonalDataErasurePreviewDTO::acceptance()`). Inside its transaction it finds the person and counts again, erases, and undoes everything when what there is, what is kept or the modules left out is no longer what was accepted. An account in use is deactivated first and anonymized by `UserService`, through `AccountAnonymizer`, which the user pages share: the last administrator and one's own account are refused.
- **The password**, and a code with two-factor authentication on, are asked for both, on the limit `two-factor-manage` of the account settings (`App\Filament\Support\IdentityProof`).
- **The person** is mailed when a copy is made, unless whoever makes it unticks the box. Never after an erasure, since the mail would write the address down again: the page gives a text to answer them with (`ErasureReply`). It says what is still pending: what needs a review, the modules left out, an address that was not looked for because the account did not verify it, and accounts that name the address unconfirmed. While something is, neither the text nor the panel's notice says the request is answered (`PersonalDataErasedDTO::progress()`). It also says what the log keeps of the person, and until which day.

**The log** (`personal_data_requests`) keeps who did what, when, which sources kept something, which modules were left out and how many files did not fit in the copy, for the period `data_requests`. The person is told by the account's id and by a keyed fingerprint of the address (`AddressMark`), never by the address: whoever knows the address finds the entries by looking it up, except those of another account that still exists and had the address before. Changing the application key without keeping the old one in `APP_PREVIOUS_KEYS` makes older entries impossible to find by address. Technical logs carry ids and that fingerprint only.

A module does nothing for this beyond its source, but [`needsReview()`](#erasing) lets one that cannot tell whose something is say it, and whether the rest was erased.
