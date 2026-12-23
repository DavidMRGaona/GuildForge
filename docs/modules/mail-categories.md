# Mail categories

Every mail the site sends to an account belongs to a category. Each person sees the categories in their profile and turns off the optional ones they don't want. Mandatory ones are shown locked, with the reason they are always sent. A module declares the categories of its mail and says, in each notification, which one it belongs to; the core does the filtering. For the rest of the module SDK, see the [module development guide](./README.md).

Requirement: set `requires.core` in `module.json` to the core release that introduces mail categories (the one with core#328). An older core has no `HasMailCategory`, so a notification implementing it would not load.

The same categories decide the notices of the notification centre (the bell in the header): a category says whether it is mailed, shown on the site or both. See [Site notifications](./site-notifications.md).

## Choosing categories

Group the module's mail into a few categories under one section, the module's visible name («Partidas», «Torneos»…). Never one category per mail: people should understand the whole list at a glance.

- **Mandatory**: the mail confirms something the person did, changes their plans or asks them to act (a sign-up confirmation, a cancellation, a request to approve). It is always sent.
- **Optional**: everything else (reminders, news, notices about other people). It is on until the person turns it off.
- **Off by default** (optional only): notices of little urgency that the bell already gives everybody. Its mail only goes to whoever turns it on in their profile (see [Mail off by default](#mail-off-by-default)).
- **Digestible** (optional only): notices that come in bursts and can wait a day, such as «someone joined your table». The person can get them as a daily digest instead (see [Daily digest](#daily-digest)).

The module's own global switches (settings the administrators set for the whole site) still decide first: a personal preference never sends what the module does not. It only means receiving less, except in a category whose mail is [off by default](#mail-off-by-default), where turning it on is how a person receives it.

## Declaring them

Return the categories from the service provider. Every key starts with the module name followed by a dot, and stays the same forever, because it is stored with each person's choice:

```php
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;

public function registerMailCategories(): array
{
    return [
        MailCategoryDTO::mandatory(
            key: 'my-module.sign-ups',
            section: 'my-module::mail.categories.section',
            label: 'my-module::mail.categories.sign_ups.label',
            description: 'my-module::mail.categories.sign_ups.description',
            reason: 'my-module::mail.categories.sign_ups.reason',
        ),
        MailCategoryDTO::optional(
            key: 'my-module.reminders',
            section: 'my-module::mail.categories.section',
            label: 'my-module::mail.categories.reminders.label',
            description: 'my-module::mail.categories.reminders.description',
            // Optional: the icon of the section's card in the profile (Lucide name in kebab case)
            icon: 'dices',
        ),
        MailCategoryDTO::optional(
            key: 'my-module.moderation',
            section: 'my-module::mail.categories.section',
            label: 'my-module::mail.categories.moderation.label',
            description: 'my-module::mail.categories.moderation.description',
            // Only people who can moderate see it in their profile
            audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)
                ->can($user, 'my-module:items.moderate'),
        ),
    ];
}
```

- `section`, `label`, `description` and `reason` are translation keys: the core translates them when it lists the categories. Write them in Spanish, with the project's capitalization («Recordatorios de partidas»).
- `icon` (optional, `optional()` and `mandatory()`) is the Lucide icon name, in kebab case, of the section's card in the profile; the first category of a section that declares one decides. The profile knows a closed list (`mailSectionIconMap` in `resources/js/utils/icons.ts`: `bell`, `book-open`, `building-2`, `calendar-check`, `calendar-days`, `circle-user-round`, `clipboard-list`, `credit-card`, `dices`, `handshake`, `heart`, `id-card`, `mail`, `megaphone`, `map-pin`, `newspaper`, `settings-2`, `shield-check`, `swords`, `ticket`, `trophy`, `users`) and uses a generic mail icon for a missing or unknown name; a name that is not kebab case throws `InvalidMailCategoryException` like the other invalid values. Needs a core with the field: declare the minimum version in the module.
- `digestible: true` (on `optional()` only; `mandatory()` has no such parameter) offers the daily digest for the category.
- `pushSuggested: true` (with `site: true`, core ≥ the release with #804) marks the category as worth receiving as a push notification: a mention, a reply, something waiting for the person. The profile shows «Sugerido» next to its switch and offers «Activar las sugeridas». It never turns push on for anybody: every category is off until the person chooses it. Without `site`, it throws `InvalidMailCategoryException`. `mandatory()` has no such parameter: a mandatory category is never pushed.
- `mailOffByDefault: true` (on `optional()` only; `mandatory()` has no such parameter; core ≥ the release with #1071) sends the mail of the category only to whoever turned it on. See [Mail off by default](#mail-off-by-default).
- `audience` only decides who sees the category in their profile. It never decides whether a mail goes out, and if it throws, the category is hidden. Without it, everyone sees the category.
- The core loads the categories of enabled modules only. A key without the module's prefix, a malformed key or a mandatory category without a reason throws `InvalidMailCategoryException` in local and testing (module CI included); in production the category is skipped with a warning.

## Marking the notifications

Each mail notification implements `HasMailCategory` and returns one of the keys:

```php
use App\Application\Mail\Contracts\HasMailCategory;
use Illuminate\Notifications\Notification;

final class TableReminderNotification extends Notification implements HasMailCategory
{
    public function mailCategory(): string
    {
        return 'my-module.reminders';
    }
}
```

Keep the keys in constants of the module (for example, on the provider) so the declaration and the notifications cannot drift apart.

A notification with no category, or with a key that is not registered, is still sent and leaves one warning per class in the log: that is how a module that was not adapted shows up.

## Saying what a mail is about

Sometimes what a person wants to stop is not a whole category but the notices about one game, campaign or tournament. A notification that is about one such thing also implements `HasMailSubject` and says which:

```php
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailSubjectDTO;
use Illuminate\Notifications\Notification;

final class TableReminderNotification extends Notification implements HasMailCategory, HasMailSubject
{
    public function mailCategory(): string
    {
        return 'my-module.reminders';
    }

    public function mailSubject(): ?MailSubjectDTO
    {
        return new MailSubjectDTO(
            type: 'my-module.table',
            id: $this->table->id,
            label: $this->table->title,
            typeLabel: 'my-module::mail.subjects.table', // «Mesa», shown before the name in the profile
        );
    }
}
```

- `type` is `<module>.<kind>`, with the same grammar as category keys; `id` matches `[A-Za-z0-9_-]{1,64}` (a UUID, a number or a slug). Both are stored with the person's choice and signed into a link, so they never change while the thing exists. Use one `type` per kind of thing, shared by every notification about it: the mute covers them all.
- `label` is the name people see. It is put on one line, cut to 160 characters and escaped wherever it is shown, so pass it as it is. `typeLabel` is an optional translation key, never free text.
- The constructor throws `InvalidArgumentException` for values it cannot store; return `null` when a mail is about nothing in particular. If `mailSubject()` throws, the mail is sent as if it had no subject (one warning in the log).
- Implementing it needs the core release with core#334: set `requires.core` accordingly.

What the core does with it:

- **Delivery**: muting a thing holds back every **optional** mail about it, whatever its category. Mandatory mail about it is always sent, and a mail without a subject is never held by a mute. If the mutes cannot be read, the mail goes out (in a category whose mail is off by default, it does not).
- **Footer**: an optional mail with a subject, to an account, adds «No recibir más avisos de «<label>»» above the category line, in HTML and text. The `List-Unsubscribe` header still unsubscribes from the category.
- **Link**: `/correos/silenciar/{user}/{type}/{id}?nombre=…&tipo=…`, signed for the account, the thing and its names, with no expiry. Opening it (`GET`) only asks to confirm, `POST` mutes and `DELETE` undoes; changing any part gives 403. It signs nobody in, works in maintenance and for accounts that still have to verify their email, and has the same rate limit as the unsubscribe links. The page shows the name in the link, but confirming never stores it (core#1206): it may name somebody whose data was erased since the mail went out. `MailSubjectLinkMuteInterface` mutes the thing without storing a title. Build the link with `MailUnsubscribeLinksInterface::muteSubjectUrl($userId, $subject)`.
- **Profile**: the «Avisos» tab lists what the person muted under «Avisos silenciados» (newest first, with the date), each with «Volver a recibir» (`DELETE /perfil/correos/silenciados` with `type` and `id`). Each shows the title it has **now**, if the account may read it (core#1228): the core's own things with the rule of their page, a module's through its [source of titles](#saying-what-a-muted-thing-is-called-now) or, without one for the type, through the `describe()` of its activity source when that has the same type as the subject (`docs/modules/activity-sources.md`). Such titles are never stored, so a corrected one shows at once. The label of any other type is stored when the person mutes the thing on a page, and stays only until **anybody's** data is erased: a title is free text, nobody can tell whom it names, so an erasure through the core empties them all, for everybody, and the things stay muted. What a module erases by itself (guests past their period, former members) empties none: if a title of its own named that person, the module calls `forgetSubject()` when it corrects the title, which unmutes the thing, or offers a source of titles for the type. A `typeLabel` nobody translates any more is left out. One without a title shows its `typeLabel` as the name and the time besides the date, so always give one. `MutedMailSubject::$label` is null for it.
- **Anonymizing** an account deletes what it muted, and empties the titles stored with everybody else's mutes (core#1228).

**When the module deletes the thing**, it forgets the mutes so the profile stops listing them:

```php
app(MailSubjectMuteServiceInterface::class)->forgetSubject('my-module.table', $table->id);
```

It also deletes the notices about the thing in the notification centre (core#491).

`MailSubjectMuteServiceInterface` also answers `isMuted($user, $subject)` and `mutedFor($user)`; never read `user_mail_subject_mutes` directly. The table holds one row per account and thing (`unique(user_id, subject_type, subject_id)`, plus an index on `(subject_type, subject_id)` for `forgetSubject()`); the account's deletion cascades.

### Saying what a muted thing is called now

A mute made from a mail stores no title (core#1206), and any stored one may go with the next erasure, so without help the profile can only say «Table, 12 March, 18:05». A module names its things by implementing `MailSubjectTitleSourceInterface` (core#1229), one class per subject type:

```php
use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class TableMailSubjectTitleSource implements MailSubjectTitleSourceInterface
{
    public function type(): string
    {
        return 'my-module.table'; // The type of the module's MailSubjectDTO
    }

    public function titles(array $ids, Authenticatable $account): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));

        return TableModel::query()->whereKey($ids)->visibleTo($account)->pluck('title', 'id')->all();
    }
}
```

and returning the classes from its provider:

```php
public function registerMailSubjectTitleSources(): array
{
    return [TableMailSubjectTitleSource::class];
}
```

- **Only what the account may read now**, by the rule of the page the thing belongs to. Leave out the rest: what it may not read, what no longer exists and ids that could never be one (PostgreSQL refuses to compare a `uuid` with other text).
- **Decide for `$account`, never for who is signed in**: the copy of somebody's data is made in a queued job, where nobody is.
- **Read them together**: the core asks once per type with every id, and the list has no limit.
- **It replaces the other ways.** With a source for the type, no title of it is stored and the activity source is not asked. What the source leaves out shows its `typeLabel` and the date.
- **It fails closed.** A source that throws, cannot be built, repeats a type or has one that is not its module's shows no titles, never an old one. While a class of a module cannot be used nobody can tell its type, so the module's types without a working source show none either. Each is warned about once a day (`mail_subject_titles:warned:`) with the class and the reason, never a title.
- **Ids** come as they were stored. Answer with the same id as the key, or in lower case.

Test it by extending `Tests\Support\Mail\MailSubjectTitleSourceTestCase`, and add a case for each way an account may or may not read the title with `mailSubjectTitleFor($account, $id)`.

An older core never calls the method, so a module may offer its sources without raising the core version it requires.

## Daily digest

Some optional mail comes in bursts: «Ana joined your table», «Luis left it», five times in an afternoon. Turning it off leaves the organizer blind; receiving each one is too much. A category marked `digestible: true` offers three choices instead of the switch: **at once**, **daily digest** or **not at all**. Until the person chooses, it is sent at once, or not at all when its mail is [off by default](#mail-off-by-default).

```php
MailCategoryDTO::optional(
    key: 'my-module.sign-ups',
    section: 'my-module::mail.categories.section',
    label: 'my-module::mail.categories.sign_ups.label',
    description: 'my-module::mail.categories.sign_ups.description',
    digestible: true,
),
```

Mark only notices that can wait until the next morning and are about other people or things. Never a mail that asks the person to act soon, and never a mandatory one: those always go out at once.

**The line of each notice.** The digest shows one line per notice. A notification gives its own with `HasMailDigestLine`:

```php
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailDigestLine;
use App\Application\Mail\DTOs\MailDigestLineDTO;
use Illuminate\Notifications\Notification;

final class PlayerJoinedNotification extends Notification implements HasMailCategory, HasMailDigestLine
{
    public function mailDigestLine(object $notifiable): ?MailDigestLineDTO
    {
        return new MailDigestLineDTO(
            text: __('my-module::mail.digest.joined', ['player' => $this->player->name, 'table' => $this->table->title]),
            url: route('my-module.tables.show', $this->table),
        );
    }
}
```

- `text` is put on one line and cut to 200 characters (ending in «…»). It is escaped wherever it is shown, so pass names as they are. It is written when the notice is kept, in the locale of that moment.
- `url` is optional and must be an absolute `http(s)` address (`route()` gives one); anything else throws `InvalidArgumentException`.
- `actorId` is optional: the account whose action the line tells about, when its name is in the text. The line is deleted when that account is anonymized (core#537); without it the line is **not** deleted: it goes out in the next digest with the name inside (known gap for modules written before core#537, until they pass it). Pass it whenever the line names a person.
- `namedPeople` is optional: everybody else the line names, guests included, as references that find the line when they are erased (core#1152). See [Notices that name people](./site-notifications.md#notices-that-name-people). A line cannot declare anybody when it falls back on the mail's subject, so implement `HasMailDigestLine` in every digestible notice whose subject names a person. Once that person is erased, return a text without the name, **never `null`**, which would store the subject with the name in it. To send nothing, return `false` from `shouldSend()`.
- Without `HasMailDigestLine`, or when it returns `null` or throws, the digest uses the **subject** of the mail and the address of its **button** (`action()`): every notification has a subject, and it already says in one line what the mail is about. Implement the contract when the subject is too vague on its own («Nueva inscripción»).
- A notification whose `toMail()` returns a `Mailable` is never kept: it is sent at once.
- Both need the core release with core#333: set `requires.core` accordingly.

What the core does with it:

- **Keeping.** When the person chose the digest for the category, the notice is kept instead of sent, but only after every delivery rule let it through: a paused mail or one about a muted thing is dropped, not kept. If it cannot be kept, it is sent at once. When it names an account that is anonymized by then, it is neither kept nor sent (core#1152).
- **Sending.** Every hour the scheduler runs `mail:send-digests`. It queues, for each person, a digest with what was kept before the last digest hour (*Sistema → Configuración → Correo electrónico → Hora del resumen diario*, 08:00 by default, in the display zone), so a missed run is caught up an hour later. Each notice is checked again: if the person turned its category off, paused their mail or muted its subject since, it is dropped, and so is one of a category that is no longer registered. Notices about a thing that was deleted (`MailSubjectMuteServiceInterface::forgetSubject()`) or whose task is already done (`SiteNotificationServiceInterface::resolveSubject()`, for that category) are deleted when that happens, so they never reach the digest (core#681). The notices are deleted and the mail sent in one transaction, in that order (core#1085): a mail that fails, or that the mail quota stops, keeps them for the next run, notices that cannot be deleted are not sent, and running twice sends nothing twice. One digest shows the newest 100 notices and counts the rest.
- **The digest mail** has no category of its own and only an anonymized account stops it. Its footer lists each category it gathers with its unsubscribe link; when it gathers just one, it also carries that category's `List-Unsubscribe` headers.
- **Cleaning up.** A notice that could not be sent for a week is dropped, with a warning in the log. Anonymizing an account deletes its notices, and the lines that name it (`actorId` or `namedPeople`) in other people's; deleting it cascades.
- Choosing «at once» again leaves what was already kept for the next digest.

Never read `user_mail_digest_items` or the `digest` column of `user_mail_preferences` directly: `MailPreferenceServiceInterface::sectionsFor()` says how each category is received (`delivery`: `immediate`, `digest` or `none`; `enabled` is false only for `none`) and `MailDigestServiceInterface` keeps and sends the notices.

## Mail off by default

Some notices are worth a line in the bell for everybody and a mail only for the few who ask for it («se ha publicado un documento»). Declare the category with `mailOffByDefault: true`:

```php
MailCategoryDTO::optional(
    key: 'my-module.documents',
    section: 'my-module::mail.categories.section',
    label: 'my-module::mail.categories.documents.label',
    description: 'my-module::mail.categories.documents.description',
    digestible: true,
    site: true,
    mailOffByDefault: true,
),
```

- **Without a choice** the mail is not sent, nor kept for the daily digest. The profile shows the category off by mail, and the person can turn it on (at once or, when it is digestible, as a daily digest).
- **With a choice** the choice decides, as in any other category: turning it on is stored like turning it off, so it holds whatever the default is, and the unsubscribe link of the mail turns it off again.
- **The bell and push do not change**: `site: true` still shows the notice to everybody until they turn it off there, and push stays off until chosen. The notification keeps `mail` in its `via()`; the core decides who gets it.
- **It fails closed**, unlike the other categories: when the preferences cannot be read, or any delivery rule fails (the pause, the mutes), the mail is not sent (one warning in the log). A notice already waiting for the daily digest is not lost: when it cannot be checked, it is neither sent nor deleted, and waits for the next run (for a week at most, like any other).
- **What failing closed does not cover**:
  - a notice that cannot be kept for the daily digest is sent at once, as in every category; it only happens to people who turned the category on;
  - when `mailSubject()` throws, the mail counts as being about nothing in particular, so whether the person muted that thing is not checked;
  - a category the registry refuses (a wrong key, `mail: false`…) is skipped in production, and a notification whose category is not registered is sent to everybody. Local and testing throw, so the tests of the module must register its categories.
- It needs mail: with `mail: false` the registry throws `InvalidMailCategoryException` (in local and testing; elsewhere the category is skipped with a warning).
- Adding it to a category that already exists stops its mail for everybody who never touched that switch; only people with a stored choice keep it.
- An older core does not know the parameter and fails when the module declares its categories: set `requires.core` to the release with core#1071.

As in every category, a notification sent to a bare address (`Notification::route('mail', …)`) is not filtered: notify the account.

## Values people wrote in the lines

Lines and greeting are Markdown. Write the values a person wrote (names, titles, places, reasons) with `LiteralMailLine`, so they never open a link or format the mail, and the plain text part shows them without backslashes: see [Values written by people in the fixed lines](./editable-mails.md#values-written-by-people-in-the-fixed-lines).

## Notify the account, not its address

The core recognises the person only when the notification goes to the account:

```php
$user->notify(new TableReminderNotification($table));
```

`Notification::route('mail', $user->email)` sends to a bare address: the core cannot tell whose it is, so the person's choices are ignored. Use `route()` only for addresses that are not accounts (the organization's mailbox, a venue, a guest without an account). To send to a different address of the account (as the core does with the email change), implement `NamesMailRecipient` on the notification and still notify the account.

## What the core does

When a notification is about to go out by mail to an account, the core:

1. Sends nothing to an anonymized account.
2. Sends mail of a mandatory category always.
3. Holds back mail of an optional category the person turned off (or never turned on, when its mail is off by default), while their optional mail is paused, or about a thing they muted.
4. Keeps what is left of a digestible category for the daily digest, when the person chose it (core#333).
5. Sends the mail if the preferences cannot be read: missing a cancellation is worse than one reminder too many. A category whose mail is off by default is the exception: it is not sent (core#1071).

Each reason to hold optional mail back is a `MailDeliveryRuleInterface` tagged `mail.delivery_rules`: `allows($user, $category, $subject)`, where `$subject` is the `MailSubjectDTO` of the notification or `null`. Mandatory categories never reach the rules, and a rule that throws lets the mail through, except in a category whose mail is off by default.

The check runs when the mail is delivered, inside the queue worker for queued notifications, so a choice made while the mail was waiting counts.

## What every mail to an account carries

A module gets this for free, with nothing in its notifications, as long as `toMail()` returns a `MailMessage` (the core template or a Markdown view built on `<x-mail::message>`) and the notification goes to the account:

- **A footer** in the core template, HTML and text:
  - optional category: «¿No quieres recibir más correos como este? Darte de baja de «<category>» · Elegir qué correos recibes»;
  - mandatory category: «Este correo siempre se envía. Puedes elegir qué otros recibes en tu perfil»;
  - no registered category: only «Puedes elegir qué correos recibes en tu perfil».
- **The `List-Unsubscribe` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click` headers** (RFC 8058) on optional categories only, so mail clients show their own unsubscribe button.

The unsubscribe link is signed for that account and that category, never expires and opens nothing else: no sign-in, no other category. Opening it only shows a confirmation page (spam filters open the links of a mail), where the person confirms with a button and can undo afterwards. A mandatory category can never be turned off by a link. It also works while the site is in maintenance and for accounts that still have to verify their email.

What does **not** get them:

- mail to a plain address (`Notification::route('mail', …)`: guests, the organization's mailbox), since there is no account to choose for;
- a `Mailable` returned from `toMail()`, since it may be addressed to anyone;
- a custom HTML view (`MailMessage::view()`) that does not use `<x-mail::message>`: it gets the headers, but not the footer.

To build these addresses yourself (for example in a page of the module), use `MailUnsubscribeLinksInterface`: `unsubscribeUrl($userId, $categoryKey)`, `oneClickUrl($userId, $categoryKey)` and `preferencesUrl()` (the «Avisos» tab of the profile).

## Reading the categories

- `MailCategoryRegistryInterface` lists every category (`all()`, `find()`) and tells which one a notification belongs to (`forNotification()`).
- `MailPreferenceServiceInterface` lists the categories a person sees, grouped by section and with their state (`sectionsFor()`, including `pushEnabled` and `pushSuggested`, core#804), saves their choices (`update()`, which refuses mandatory, unknown or hidden categories) and says whether a mail of a category reaches them (`receives()`).
- `WebPushPreferenceServiceInterface` (core#804) lists and saves the categories a person receives as push notifications (`enabledFor()`, `update()`, which refuses unknown, mandatory or hidden categories and those without site notices). Modules never need it: the core pushes what the bell stores.

## Where people choose

The profile has a **Avisos** tab (`/perfil?tab=mail`, id `mail`, exported as `MAIL_TAB` in `useProfileTabs.ts`) that draws `sectionsFor()` as one card per section (core#453): icon (`MailPreferenceSectionDTO::$icon`), name and «2 de 3 activados» on top, one row with a switch per optional category (`MailPreferenceRow`, whose `control` slot takes any other control and receives the ids it must be labelled and described by; a digestible category gets three radios there, «Al momento», «Resumen diario» and «No recibir», core#333), (core#456: a switch above it, «Tarjetas» / «Pestañas», shows the sections as one tab per section with «activados/total», `MailSectionTabs`; the choice is kept in the browser's `localStorage`, key `mail-preferences-view`, default cards; choices and saving are the same in both) and the mandatory ones as a list with a padlock, their reason and no control at the end of the card (`MailMandatoryList`; a section with only mandatory ones shows only that), and a «Guardar cambios» button that sends only what changed to `PUT /perfil/correos` (`profile.mail-preferences.update`): a boolean for a switch, `immediate`, `digest` or `none` for a digestible category. The server validates every choice through `update()`; a refused one comes back as an error under `preferences.<category key>`. Where push is on (core#804), each optional category with site notices also has the switch «En tus dispositivos», sent as `push.<category key>` (boolean) and refused under that key; above the categories, the devices block turns push on for the browser in use. The tab is where mail footers and unsubscribe links point to. Above the categories sits the pause block (core#331): a week, a month or until the person resumes (`PUT /perfil/correos/pausa` with `duration` = `week|month|indefinite`; `DELETE` resumes; both behind the same middleware and throttle as the choices). The pause is one row in `user_mail_pauses` (`user_id` primary key, `paused_until` nullable: null = until the person resumes; resuming deletes the row). It is a delivery rule like any other (`PausedMailRule`, tagged in `mail.delivery_rules`): it holds back every optional mail, leaves mandatory mail alone, never reads or changes the per-category choices, and ends by itself because the end is compared with the current instant when a mail is sent (nothing is scheduled). A week or a month lasts through that display day, so «until 12 December» includes the 12th. If the pause cannot be read, the mail goes out, except in a category whose mail is off by default. Anonymizing an account deletes it. Ask `MailPauseServiceInterface::current($user)` (null when there is none or it is over) instead of reading the table. Accounts paused right now: `SELECT COUNT(*) FROM user_mail_pauses WHERE paused_until IS NULL OR paused_until > <now in the storage zone>`.

## Opt-outs in the panel statistics

*Sistema → Configuración → Estadísticas de correo* (`mail.view_stats`) lists, for each optional category, how many accounts turned it off, out of how many can receive it, and the percentage (core#332), how many receive it as a daily digest when it is digestible (core#333, `MailCategoryOptOutDTO::$inDigest`, null otherwise), plus how many accounts have their optional mail paused right now. Only counts: never names or addresses. Ask `MailCategoryOptOutStatisticsInterface::report()` instead of reading the tables.

- «Can receive it» is the active accounts: neither anonymized nor deactivated, which count nowhere. The categories without `audience` share their queries: one count of active accounts and one grouped count of who turned them off, plus one grouped count when any is digestible and another when the mail of any is off by default.
- With an `audience`, the closure runs on the active accounts in chunks of 500 and the result is cached for 10 minutes; someone who turned the category off and no longer sees it is not counted. A closure that throws counts nobody for that account.
- A category whose mail is off by default (core#1071) also says so under its name, with how many accounts turned it on (`MailCategoryOptOutDTO::$optedIn`, null for the others): «Bajas» still counts only who turned it off, never who did not choose.
- Mandatory categories are not listed, and neither are choices stored for categories that are no longer registered (a disabled module).

