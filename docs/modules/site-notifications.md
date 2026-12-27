# Site notifications

Besides mail, the core has a notification centre: a bell in the header, for signed-in accounts, with the number of unread notices new since the person last looked and the latest notices, and an «Avisos» page with all of them (core#491). A module puts a notice there with an ordinary Laravel notification sent through the core's `site` channel. The person turns its notices on and off with the same mail categories as the mail, and muting a thing from a mail footer mutes its notices too. For the rest of the module SDK, see the [module development guide](./README.md).

Requirement: set `requires.core` in `module.json` to the core release with core#491. An older core has no `HasSiteNotification` and no `site` parameter on `MailCategoryDTO`, so the notification would not load.

## Declaring that a category has site notices

Site notices belong to a [mail category](./mail-categories.md). Say which categories also appear in the notification centre with `site: true`. A category that should never be mailed, only shown on the site, also says `mail: false`:

```php
use App\Application\Mail\DTOs\MailCategoryDTO;

public function registerMailCategories(): array
{
    return [
        // Mailed and shown on the site: two switches in the profile, «En la web» and «Por correo»
        MailCategoryDTO::optional(
            key: 'my-module.replies',
            section: 'my-module::mail.categories.section',
            label: 'my-module::mail.categories.replies.label',
            description: 'my-module::mail.categories.replies.description',
            digestible: true,
            site: true,
        ),
        // Only on the site («me gusta»): no mail, no unsubscribe link, out of the opt-out statistics
        MailCategoryDTO::optional(
            key: 'my-module.likes',
            section: 'my-module::mail.categories.section',
            label: 'my-module::mail.categories.likes.label',
            description: 'my-module::mail.categories.likes.description',
            site: true,
            mail: false,
        ),
    ];
}
```

- Every category is mail only unless it says `site: true` (`mail` defaults to `true`, `site` to `false`), so nothing changes for categories declared before core#491.
- A category needs at least one channel, and the daily digest (`digestible: true`) needs mail: otherwise the registry throws `InvalidMailCategoryException` (in local and testing; elsewhere the category is skipped with a warning).
- To tell everybody in the bell and mail only whoever asks for it, keep the mail and add `mailOffByDefault: true` (core ≥ the release with #1071): see [Mail off by default](./mail-categories.md#mail-off-by-default).
- A **mandatory** category with `site: true` is always shown on the site too, with the same padlock and reason in the profile.
- `audience` works as for mail: it only decides who sees the category in their profile.

## Marking the notification

The notification implements `HasSiteNotification` (and `HasMailCategory`, which it already needs for mail) and adds the channel to `via()`:

```php
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\DTOs\SiteNotificationGroupDTO;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

final class ReplyPostedNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use Queueable;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    public function mailCategory(): string
    {
        return 'my-module.replies';
    }

    public function mailSubject(): ?MailSubjectDTO
    {
        return new MailSubjectDTO('my-module.topic', $this->topicId, $this->topicTitle, 'my-module::mail.subjects.topic');
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        // Checked when it is delivered, not when it was queued
        if (! $this->topics->canRead($notifiable, $this->topicId)) {
            return null;
        }

        return new SiteNotificationDTO(
            title: __('my-module::notifications.reply', ['author' => $this->authorName, 'topic' => $this->topicTitle]),
            url: route('my-module.topics.show', ['topic' => $this->topicSlug, 'mensaje' => $this->postId], absolute: false).'#m'.$this->postId,
            body: $this->excerpt,
            icon: 'message-square',
            groupKey: 'my-module.topic:'.$this->topicId,
            actorId: $this->authorId,
            groupedTitle: fn (SiteNotificationGroupDTO $group): string => trans_choice(
                'my-module::notifications.replies_grouped',
                $group->otherActors,
                ['author' => $this->authorName, 'count' => $group->otherActors, 'topic' => $this->topicTitle],
            ),
        );
    }
}
```

`SiteNotificationDTO`:

| Field | What it is |
|---|---|
| `title` | What happened, in one line («Ana respondió en «La tumba»»). Required. |
| `url` | A path of this site (`/foro/temas/la-tumba#m42`). Absolute addresses, `//host`, backslashes and whitespace throw `InvalidArgumentException`. Use `route(..., absolute: false)`. |
| `body` | A short excerpt, optional. Plain text: never HTML. |
| `icon` | Optional Lucide name in kebab case. The bell draws a closed list, `App\Application\SiteNotifications\SiteNotificationIcons::NAMES` (the [mail section icons](./mail-categories.md#declaring-them) plus `at-sign`, `ban`, `chart-bar`, `circle-check`, `clipboard-check`, `file-text`, `flag`, `images`, `message-circle`, `message-square`, `quote`, `thumbs-up`, `user-plus` and `vote`; the same names as `siteNotificationIconMap` in `resources/js/utils/icons.ts`, kept equal by a core test). Any other name is stored and shown with the bell's default icon, and the channel logs a warning once per class and icon (core#667). Needs core ≥ the release with #667 for the six icons after `at-sign`; on an older core they show a bell. |
| `groupKey` | Optional. Unread notices of the person with the same key become one row (see below). `[A-Za-z0-9._:-]{1,191}`; start it with the module name. |
| `actorId` | Optional. The account that caused the notice. A notice to that same account is never stored, and groups count distinct actors with it. |
| `namedPeople` | Optional list of `PersonReference`: everybody else the texts name, guests without an account included (core#1152). See [Notices that name people](#notices-that-name-people). |
| `groupedTitle` | Optional closure `fn (SiteNotificationGroupDTO $group): string`, the title of a group row. Called only while the group holds more than one notice. |

Every text is put on one line, cut (title 160 characters, body 300, ending in «…») and escaped by Vue wherever it is shown, so pass names written by people as they are. Write the texts when the notice is built, in the locale of that moment, as for the mail.

## Groups

A topic with ten replies in an afternoon should not fill the list. When a notice has a `groupKey` and the person has an **unread** row with the same key, that row takes it instead of a new one:

- its count goes up by one and the row moves to the top, with the newest notice's title, body, link and icon;
- the title is `groupedTitle($group)` when given: `$group->count` is the number of notices in the row, `$group->otherActors` the distinct actors other than the newest one (without actor ids, `count - 1`). «Ana y 3 más respondieron en «La tumba»» is `otherActors` = 3. Use `trans_choice()` for the plural;
- without `groupedTitle`, the row keeps the newest title and the bell shows «y N avisos más» under it.

Once the person opens the row (or marks everything read), the next notice starts a new one. Use one key per thing the notices are about (`my-module.topic:<id>`), never one per person or per kind.

## Notices that name people

The texts are stored already written, so when somebody's data is erased the core cannot find their name in what other people were told. The notice says whom it names, with internal references (core ≥ the release with #1152):

```php
use App\Domain\PersonalData\ValueObjects\PersonReference;

return new SiteNotificationDTO(
    title: __('my-module::notifications.disputed', ['name' => $this->rivalName]),
    url: $path,
    body: __('my-module::notifications.winner', ['name' => $this->winnerName]),
    // Who caused it, named in the title
    actorId: $this->rivalId,
    // Everybody else named in the title, the grouped title or the body. The winner may be a guest:
    // no account (null), but always a record
    namedPeople: [
        PersonReference::account($this->winnerUserId),
        PersonReference::of('my-module.participant', $this->winnerParticipantId),
    ],
);
```

- `PersonReference::account($userId)` is an account, and `null` a guest who has none: it is left out without a warning. `PersonReference::of('<module>.<thing>', $id)` a record of the module that identifies the person. The id is the record's UUID and nothing else: **never an email, a name, a phone, nor a digest of them**.
- Declare the record even when the person has an account too: a guest's record may become an account's later, and then only the record is found.
- The type is not checked against anything: one misspelt is as valid as any other, is stored, and is never found. Keep it in one constant, used by the notice and by whoever forgets it.
- `MailDigestLineDTO` takes the same `namedPeople` for its line (see [Mail categories](./mail-categories.md)).
- An invalid reference never costs the notice or the mail: it is left out, with a warning a day that says the notification and what was wrong, never the value. Test yours (below), since that person will not be found.
- A group adds up the people of every notice it takes, all of them, and goes whole when any of them is erased.
- `actorId` needs no reference of its own: the core keeps one.

**Forgetting.** The core forgets the account. The module forgets its own records, and only its own (never another module's type), when it **erases or anonymizes** them and also when it **deletes** them for any other reason, since afterwards nobody knows whose they were:

```php
app(NoticesNamingPeopleInterface::class)->forget(array_map(
    static fn (string $id): PersonReference => PersonReference::of('my-module.participant', $id),
    $participantIds,
));
```

It deletes the notices of the bell (read or not, private too) and the lines waiting for the daily digest, of anybody, in the caller's transaction and only in the database, so it can be called from `eraseFor()`. It is idempotent. An invalid reference throws before anything is deleted, so an erasure never looks done while somebody is still named.

**Notices still in the queue.** At delivery the core stores nothing, neither notice nor digest line, when the actor or an account in `namedPeople` is already anonymized, and waits for an erasure under way. For a record of a module, read it again when it is delivered, and once it is erased:

- `toSiteNotification()` returns `null` (no notice) or a text without the name;
- `mailDigestLine()` returns a text without the name, **never `null`**: `null` there means «use the subject of the mail», which would be stored with the name in it and no reference to find it by. To send nothing at all, return `false` from `shouldSend()`, which stops the mail, its digest line and the notice.

A text that no longer names anybody declares nobody: no reference and **no `actorId`** either. With the `actorId` of an account just anonymized the core drops the notice, even though its text no longer has the name (a reply whose author is now «Anónimo»).

**A record erased while its notice is being stored.** The notification reads the record again and it still has the name, because the erasure has not ended. The erasure has forgotten the notices already, and this one was not there yet. The core closes that gap when the module says who its records still are (core ≥ the release with #1216), with one class per type:

```php
final readonly class ParticipantNamedPeopleSource implements NamedPeopleSourceInterface
{
    public function type(): string
    {
        return 'my-module.participant';
    }

    public function table(): string
    {
        return 'my_module_participants';
    }

    /** Those that exist and nobody has erased */
    public function stillSomebody(array $ids): array
    {
        return array_values(ParticipantModel::query()->whereKey($ids)->whereNull('anonymized_at')->pluck('id')->all());
    }
}

// In the module's service provider
public function registerNamedPeopleSources(): array
{
    return [ParticipantNamedPeopleSource::class];
}
```

- Once the notice, or the digest line, is stored and committed, the core locks the row of each of those records in shared mode, one at a time (`table()`, key `id`), which waits for an erasure under way, and then calls `stillSomebody()` in another query. Whoever is not in the answer is nobody any more: every notice and line that names them goes, and no browser is pushed. Inside somebody else's transaction it waits for the commit.
- It waits about five seconds, all the records of a notice together. Each lock is given what is left of them, and a tenth of a second once they are spent, so it can take a little longer. An erasure that takes more is left for the hourly check.
- **Write on the record, or lock it, before calling `forget()`**, in the same transaction. That row is what the core waits for: an erasure that forgets first and writes later leaves the gap open. Deleting what the record hangs from (its table, its tournament) counts when the database takes the record along.
- The core holds one row at a time and nothing else, and lets it go before the next one and before it forgets anybody, so the order in which an erasure takes its rows does not matter. A source takes no locks, and never asks for the signed-in user.
- A record that no longer exists is nobody too. A notice about a record that has just been deleted («Ana's registration was removed») must not declare it.
- A source that throws, or answers with something that is not a list of ids, forgets nobody and the notice stays. `site-notifications:recheck-people` asks again every hour, a little before the daily digests are sent, so a line left behind by a passing failure goes before it is mailed. While a source always fails nobody it answers for can be checked, and their lines are mailed. It goes over every stored reference of a type with a source, so it also finds what was left from before the module had one.
- What fails is logged once a day with the module, the type, a reason (`still_held` when an erasure took too long, `failed` otherwise) and the class of the exception. The command does not fail for it: a server error every hour would not say which module it is.
- It is optional. A type without a source, or a module that does not declare any, works as before.

**What stays until its time is up:**

- notices stored before the core release with #1152, or by a module that declares nobody: 90 days once read, 180 unread, a week for a digest line;
- names people wrote in a title, a reason or an excerpt, unless the module knows whom they are and declares them, and the free text itself (the reason a reviewer gave) once its author is erased;
- a record of a module erased in the very instant its notice is being stored, when no source answers for its type;
- mails already sent, and queued or failed jobs, which hold what the notification was built with.

## What the core does

When a notification goes through the `site` channel to an account, the core, at delivery time (inside the queue worker for a queued notification):

1. Stores nothing for anything that is not an account, nor for deactivated or anonymized accounts.
2. Stores nothing, with one warning per class, when the notification does not implement `HasSiteNotification` or its category is not registered or has no `site: true`.
3. Shows mandatory categories always. Holds back an optional one the person turned off **on the site**, or one about a thing they muted (`HasMailSubject`, the same mutes as the mail). Turning the mail off, or pausing it, does not touch the site notices. If the choices cannot be read, the notice is shown.
4. Calls `toSiteNotification($notifiable)`. `null` stores nothing; an exception stores nothing and logs a warning.
5. Stores nothing when `actorId` is the recipient.
6. Logs a warning, once per class and icon, when `icon` is not one the bell draws (`SiteNotificationIcons::isKnown()`); the notice is still stored and shows the default icon.
7. Stores the notice, or adds it to the unread row of its group. Nothing is stored when the actor or an account it names is anonymized by then (core#1152).
8. Sends it as a push notification (core#803) to the person's browsers when the installation has push on and the person wants that category pushed: modules do nothing for it. The push message carries the row id only; the browser reads the title and body with the person's session (`GET /avisos/{id}/push`), so everything here about texts and access holds there too, and a grouped row shows its current title. Nothing is pushed while impersonating. Each person turns push on per category in the «Avisos» tab (core#804), off for every category until they do; a category can only suggest it (`pushSuggested: true`, see [Mail categories](./mail-categories.md)). Mandatory categories are never pushed. See [Push notifications](../web-push.md).

For a category with `mail: false`, the mail channel sends nothing even if `via()` lists `mail`, and the profile has no mail control for it.

**Never notify about what the person cannot see.** Check it in `toSiteNotification()` (and in `toMail()` or `shouldSend()` for the mail), not when you queue the notification: access may change while it waits.

## The bell and the «Avisos» page

- **Seen is not read (core#800).** The bell's number is `unseen`: the unread rows whose latest notice came after the person last looked. Opening the bell (`POST /avisos/vistos`, `site-notifications.seen`, 60 per minute) or the «Avisos» page stores when they looked, and the number goes to 0; the rows stay unread (highlighted, in «Sin leer», behind «Marcar todo como leído») until opened or marked. A notice delivered afterwards counts again, and so does a group that takes another notice. Before the first look every unread row counts. The mark (`user_site_notification_seen`, one row per account) is the `sort_key` (microseconds) of the newest notice already stored when the person looked, never the clock: `deliver()` sets its `sort_key` inside its transaction, so a notice still being delivered while the bell opens is above the mark once committed and counts as new. A look with nothing stored leaves no mark. It never goes back. It answers 200 while impersonating, «solo mirar» included (exempt from `BlockSiteWritesWhenImpersonatingReadOnly`), and the safety net undoes it. `SiteNotificationServiceInterface::unseenCount()` and `markSeen()`; `unreadCount()` is unchanged.
- The shared Inertia prop `siteNotifications` is `{ unread: number, unseen: number }` for a signed-in account and `null` for guests. The bell is hidden for accounts that must still verify their email (its routes are closed to them, like every signed-in route).
- The counters refresh with a light JSON request (`GET /avisos/contador`, never a page visit) every minute while the tab is visible, every five minutes while it is hidden (so the tab title can tell, core#672), and on return to the tab. Opening the bell first marks the notices seen, then loads the latest 8 (`GET /avisos/recientes`), so whatever arrives meanwhile is in the list and still counts. An answer to a count sent before the latest look is dropped, so it never brings the old number back; if the look cannot be stored, the counters are asked for again. Both answer `{ unread, unseen, items? }` and are limited to 120 requests per minute. `unread` keeps its meaning: what is still unread, which decides whether «Marcar todo como leído» shows (a button with the `CheckCheck` icon; on narrow screens the icon alone, its text kept for screen readers).
- Every row links to `/avisos/{id}`, which marks it read and redirects to its `url`, so a link to a message (`#m42`) lands on it. Someone else's notice is a 404.
- `/avisos` lists every row, 20 per page, newest first, under «Hoy», «Ayer», «Esta semana» (from Monday) and «Antes» by the display zone's calendar day, per page (core#671). `?filtro=sin-leer` lists only the unread ones and the pagination links keep it; any other value lists everything (prop `filter`: `all` or `unread`). `POST /avisos/leidos` marks everything read (JSON for the bell, a redirect back for the page).
- Each row has a «⋯» menu beside its link (core#670): «Marcar como leído» / «Marcar como no leído» and «Ocultar» (`POST /avisos/{id}/leido`, `/no-leido`, `/ocultar`; JSON with the new `unread` and `unseen` for the bell, a redirect back for the page; someone else's notice is a 404; 60 per minute). Hiding is for that person only: the row gets `hidden_at`, counts as read, leaves the bell, the page and the counter, and goes with the daily clean-up like the other read rows. A new notice of a hidden group starts a new unread row.
- Each row shows up to two lines of `body` in both places, so write the important part first. The relative time («hace 5 minutos») moves on every minute with one clock shared by the page (`useNow()`), and its `title` gives the full date and time in the display zone (core#669). The bell's header has a shortcut to the notice settings (`/perfil?tab=mail`).
- The panel's top bar has the same bell as a link (core#687): the same `unseen` number as the site's bell in a badge (up to «9+») and an accessible label («Avisos nuevos: 3»), leading to `/avisos`, which counts as looking. A rise is said to screen readers through an `sr-only` `role="status"` region, as the site's bell does. It shows where the site would show its own (no pending email verification) and is left out, with a warning in the log, if the count cannot be read. It asks `GET /avisos/contador` every minute while visible, every five minutes while hidden and on return; no real time in the panel.
- With real time on (core#493), the bell asks for its counters as soon as a notice is delivered instead of every minute; off, it keeps polling. Either way a new notice raises the number even if the bell was opened before, and the rise is announced to screen readers.
- Wherever the bell shows (`useBellVisible()`: signed in, no pending email verification, counter in the shared props), the tab title starts with the bell's number (`unseen`, core#800), «(3) Eventos · …», capped at «9+» like the badge (core#672). It is a title template set once in the app root (`useUnreadTitle()`), so it wraps whatever title the page sets and follows the same counter as the bell, with no request of its own. A notice delivered in real time is asked for at once even in a hidden tab.

## When the module deletes the thing

Forget its notices together with its mutes, with the call the mail already asks for:

```php
app(MailSubjectMuteServiceInterface::class)->forgetSubject('my-module.topic', $topic->id);
```

It deletes every notice whose `HasMailSubject` was that thing, for everybody, so the bell never links to a page that is gone; lines about it still waiting for the daily digest go too (core#681). `SiteNotificationServiceInterface::forgetSubject()` does the same for site notices alone.

## When the person has seen the thing

When the person reads what a notice was about somewhere else (a conversation opened from the inbox, not from the bell), mark their own notices about it read, whatever the category, and nobody else's (core#904):

```php
app(SiteNotificationServiceInterface::class)->markSubjectReadFor($userId, 'my-module.thread', $thread->id);
```

It returns how many rows changed (0 for an id that is not an account's). Like `resolveSubject()`, it needs a `HasMailSubject` on the notice, and should not fail what the person did: catch and log any error. Needs core ≥ the release with #904.

## Private notices

A notice whose very existence is private (who writes to whom) sets `private: true`, the last and optional argument of `SiteNotificationDTO` (core#904). It is stored in `site_notifications.is_private` and, while somebody impersonates the person, it is not there at all: not in the bell, the «Avisos» page, the counters or the push endpoint, and opening it answers 404. A private notice never joins a public row of the same group key, nor the other way round. Outside an impersonation it behaves like any other. The core's private messages use it; a module should only for something just as private. Needs core ≥ the release with #904.

## When the task is done

A notice that asks someone to act (review a proposal, moderate a report, check an agreement) often goes to several people, and one of them does it. Mark the others' notices read once the change is saved, so nobody is asked again for what is already done (core#668):

```php
app(SiteNotificationServiceInterface::class)->resolveSubject(
    MyModuleMailCategories::MODERATION, // the category of the notice that asked for it
    'my-module.report',                // the type of its HasMailSubject
    $report->id,
);
```

It marks read, for everybody, the unread notices of that category about that thing, and returns how many. Lines of that category about the thing still waiting for the daily digest are deleted too (core#681), so the evening digest does not ask for it again. It goes by category on purpose: other notices about the same thing (the author's «your report was handled») stay as they are. They are read, not deleted, so people still see there was something to do; a row already read keeps its first read instant. It needs a `HasMailSubject` on the notice that asked. Call it after the commit (a listener of the module's own «resolved» event is the usual place) and do not let it fail the action: the core's proposals catch and log any error. Needs core ≥ the release with #668. Make sure the notice that asked also checks in `shouldSend()` that the task is still open, for the queued ones that arrive afterwards.

## Retention and privacy

- Read notices are deleted 90 days after they were read, unread ones 180 days after their latest notice: `site-notifications:prune`, scheduled daily. `site-notifications:recheck-people`, every hour, forgets those that name a record a module erased while they were being stored ([Notices that name people](#notices-that-name-people)).
- Anonymizing an account deletes its notices and its site choices; deleting it cascades.
- **Notices about an anonymized account (core ≥ the release with #537).** The title and body are stored already written, with the name in them, and the core cannot tell where. So anonymizing also *forgets* every row, of anybody, that has the account among its `actorId`s (`SiteNotificationServiceInterface::forgetActor()`, in the same transaction as the anonymization): read or unread, single or grouped. A group goes whole even when it has other actors, because its title («Ana y 2 más») may name the account; the bell count is recalculated from the remaining rows, so it drops with them. The call is idempotent. A group's `actorId`s are counted up to 100, but every one is found (core#1152; not in rows from before it). The same goes for the accounts and records in `namedPeople`: a notice that names somebody who is neither its actor nor there cannot be forgotten.
- The notices live in `site_notifications` (one row per notice or group, `user_id` with cascade) and the choices in `user_site_notification_preferences` (only what the person changed; no row shows the notices). Never read or write them directly: use `SiteNotificationServiceInterface` (counts, lists, opening, marking read, forgetting) and `SiteNotificationPreferenceServiceInterface` (`receives()`, `update()`). The state of each category for the profile comes from `MailPreferenceServiceInterface::sectionsFor()`: `MailPreferenceDTO::$mail`, `$site` and `$siteEnabled`.

## The core's site news

The core uses the bell itself for its own content (core#613): the first publication of an event, an article or a gallery reaches every active account as a notice of the optional category `core.site-news` («Novedades», site only, on by default).

- `SiteNewsObserver` watches the three models. A save that leaves the content published for the first time (created published, or `is_published` turned on) writes one row in `site_news_announcements` in the same transaction, and queues `AnnounceSiteNewsJob` once it commits. Taking the content down and publishing it again, or editing it, says nothing; an event that has already ended is no news.
- `AnnounceSiteNewsJob` splits the active accounts in batches of 100, one `DeliverSiteNewsJob` each, leaving out who published it and who proposed it. Each batch goes straight to the site channel (the news is never mailed), so `Notification::fake()` in a module's tests does not see it. `SiteNewsNotification` reads the content again when it is delivered (`SiteNewsReaderInterface`) and shows nothing once it is no longer published.
- Unread news of a person share the group key `core.news` («3 novedades en el sitio»). Deleting the content forgets its notices (subject types `core.event`, `core.article`, `core.gallery`).

A module that wants the same for its own content (a new announcement, a general survey opened) declares its own site-only category and sends its own notification: never `core.site-news`.

## The core's event changes

When the date, time or place of a published event still to come changes (core#1027), whoever goes hears it in the bell and by mail, in the optional category `core.event-changes` («Cambios en eventos a los que vas», section «Eventos», push suggested, on by default). It is an editable mail (`core.event-schedule-changed`).

- `EventScheduleObserver` watches every event, whoever saves it. A change of `start_date`, `end_date` or `location` raises `events.schedule_sequence` in the same save (the feeds' `SEQUENCE`); for an event published before and after, `EventScheduleNoticesInterface::recordChange()` keeps in `event_change_notices` what whoever goes last heard of and queues `NotifyEventScheduleChangeJob` for 10 minutes later (`EventChangeNoticeRules::WAIT_MINUTES`). Every edit starts the wait again: only the job of the last one finds the notice due at its own time, so several edits give one notice, and none when everything ends as it was.
- The job compares the event as it is then with what was last heard of and tells the accounts `EventParticipantsInterface` returns (core#1004): registrations, players and directors of the event's tables, whatever modules offer. A deleted, unpublished or ended event tells nobody; nothing happens while impersonating.
- When those accounts cannot be read (`Failed`), nobody is told and the notice is due again later (core#1231): after 10, 30, 60, 120 and 240 minutes, and then every 6 hours (`EventChangeNoticeRules::RETRY_MINUTES`), at most `MAX_RETRIES` times, about a week in all. An edit meanwhile starts the wait and the count again, and its notice carries both changes; the retry left behind does nothing, so nobody hears twice. A retry gives up when the event has ended, was deleted or is no longer published. With no retries left, what was last heard of stays, and the notice of the event's next change carries this one too.
- The log says it with a warning once a day per event while it waits (`participants_unreadable`), and once when it gives up (`retries_exhausted`, `event_ended` or `event_unpublished`), with `event_id` and the reason only.
- `EventScheduleNoticesInterface::quietly($eventId, $save)` runs a save without announcing it (the panel's «Guardar sin avisar a quien va»): the change becomes what was last heard of, but a notice already waiting still goes out with the event as it is then. Logged at `info` with `actor_id` and `event_id` only.
- Mail subject `core.event` (`EventMailSubject`, the type the site news give an event too): the footer mutes one event. Deleting the event forgets its notices and mutes.

## Testing

Send the notification to an account and read what the core stored:

```php
$user = UserModel::factory()->create();

$user->notify(new ReplyPostedNotification(/* … */));

$items = app(SiteNotificationServiceInterface::class)->latest($user, 10);
$this->assertSame('Ana respondió en «La tumba»', $items[0]->title);
```

Register the module's categories first in tests that build their own registry. To check that a person who lost access gets nothing, make `toSiteNotification()` return `null` and assert `unreadCount()` is 0.

Check that every notice asks for an icon the bell draws, so a typo fails in the module's CI instead of showing a bell:

```php
$notice = (new ReplyPostedNotification(/* … */))->toSiteNotification($user);

$this->assertTrue(SiteNotificationIcons::isKnown((string) $notice?->icon));
```

A module whose notices name people uses the trait `Tests\Support\SiteNotifications\AssertsNamedPeople` to check whom each one declares, and that erasing the record forgets them:

```php
$guest = PersonReference::of('my-module.participant', $participant->id);

$this->assertNoticeNames([$guest], $notification->toSiteNotification($owner));

$this->keepNoticesNaming($guest);
// …erase the person's data
$this->assertNoNoticeNames($guest);
```

For an account it looks among the actors too.

With a source for the type (`registerNamedPeopleSources()`), one assertion checks it all: that the source answers for the record, that the module writes on it (or locks it, in the same transaction) before it forgets the notices, and that a notice stored behind the erasure goes as well. Pass the module's own erasure, in its transaction:

```php
$this->assertErasureLeavesNobodyNamed($guest, fn () => DB::transaction(fn () => $this->eraser->erase($participant)));
```

- Test each way a record stops being somebody: the erasure, the deletion of the record and the deletion of what it hangs from.
- For a record of an account, pass the erasure of the whole account, `UserServiceInterface::anonymize()`. The module's part alone leaves the account there, and its record still is somebody.
- SQLite has no row locks: an erasure that locks the record but writes nothing on it before it forgets the notices only passes on PostgreSQL, where the CI runs.
