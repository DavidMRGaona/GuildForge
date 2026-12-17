# Usage events

Usage analytics (core#942, [installation guide](../analytics.md)) counts visits in the browser. Modules also say what was really used, from the server or from the browser, with **usage events** declared beforehand (core#943): a thread created, a registration confirmed, a filter applied. They end up in Umami next to the visits, so a dashboard can answer «is this used?» even for what happens without visiting a page (from a notice, a mail, the panel) or what a content blocker hides from the browser.

Nothing about a person is recorded (Umami only receives, for events of a web request, the IP address and User-Agent it needs to join the person's session, and does not store them): no account, email, name, profile address, record id, nor anything anybody wrote. An event carries its name, the properties it declares (closed values, counts in buckets, yes or no) and what the core adds to every event. Analytics is optional per installation and switched on from the panel: while it is off, nothing is queued and nothing is sent, and a module never needs to check.

From the browser, modules send their declared events with `trackUsage()` and say which filter changed with `trackFilter()` (`@/utils/analytics`, public API; see [Filters and search](#filters-and-search)).

## Catalogue

Declare every event the module sends in its service provider:

```php
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Domain\Analytics\Enums\UsageEventSource;

public function registerUsageEvents(): array
{
    return [
        new UsageEventDefinitionDTO('forum.thread.created', 'Hilo creado', [
            'kind' => UsagePropertyDTO::choice(['free', 'game', 'campaign']),
            'replies' => UsagePropertyDTO::bucket(),
            'first' => UsagePropertyDTO::boolean(),
        ]),
        new UsageEventDefinitionDTO('forum.reply.quoted', 'Cita usada', [], UsageEventSource::Browser),
    ];
}
```

**Names** are `<module>.<thing>.<verb>`: the module's own name (kebab-case), then the thing and what happened to it (snake_case or kebab-case, `[a-z0-9]`), 50 characters at most (Umami's limit). The verb in the past: `created`, `confirmed`, `applied`. The core's events start with `core.`; `panel.` belongs to the [panel's automatic events](#panel-events) and nobody declares it. Dashboards and reports are built on names, so **renaming an event is a change of API**: say so in the module's changelog, and prefer a new event to a changed meaning.

**Label**: what it counts, in Spanish, for whoever builds dashboards. Never sent.

**Properties**, up to 10, keys of `[a-z][a-z0-9_]` (40 characters at most), each with its type:

| Type | Declared with | What leaves |
|---|---|---|
| Closed values | `UsagePropertyDTO::choice(['a', 'b'])` or `::choice(SomeEnum::class)` | One of the values (`[a-z0-9]` words joined by `-` or `_`, a final `+` allowed for a range such as `21+`; 50 at most per event). A backed enum's case may be passed as it is. |
| Count | `UsagePropertyDTO::bucket()` | Its bucket: `0`, `1`, `2-5`, `6-20` or `21+`. Pass the integer; the core turns it into the bucket. |
| Yes or no | `UsagePropertyDTO::boolean()` | `true` or `false` |

Two more types are the core's alone: `key()` (a closed key of `[a-z0-9][a-z0-9_.:-]`, 50 at most, such as a filter, its value or a panel resource) and `text()` (a short text cut to 50 characters, for a search term the page already filtered; never one with `@`, `://`, seven digits or more, or a word of 20 characters or more, on the server and in the browser). A module declaring them is left out.

**Source**: where the event may be sent from, `UsageEventSource::Server` (the default), `Browser` or `Both`. The browser only gets the names and properties declared for it.

**Added to every event** (no event declares them, and whatever a caller passes under these keys is ignored): `module` (the event's owner; for the panel, the module owning the page), `audience` (`guest`, `member`, `socio`, `staff`, or `system` for the system's own: `system` is not one of the visitors' audiences, `AnalyticsAudience`), `origin` (`person`, `staff` from the panel, `system` from a job or a command nobody started from a page) and, in the browser, `page` (the Inertia component). In the browser they always come from the page being measured, never from the caller.

**What is left out**: a definition with an invalid name, one of another owner, an invalid label, a reserved or invalid key, a core-only type or invalid choices, and a name declared twice (both copies). Each is warned once a day in the log (`analytics:warned:`), naming the module, the reason and the name when it is one, never the label. Check them in the module's suite with the [test helper](#test-helper).

### The core's events

| Event | Source | Properties | What |
|---|---|---|---|
| `core.page.viewed` | browser | none | Sent with every visit, site and panel (Umami keeps no data on a visit), with the automatic `module`, `page`, `audience` and `origin` |
| `core.filter.applied` | browser | `filter`, `value` (keys) | A filter applied on a list (core#944); keys of the closed lists each page declares, `set` for an open value, `none` when cleared |
| `core.search.performed` | browser | `scope` (key), `results_bucket` (count), `length_bucket` (closed values `1-2`, `3-5`, `6-10`, `11-20`, `21+`), `term` (short text) | A search of the site (core#944); `term` only when it passes the server's rule (`AnalyticsSearchTerm`), and the catalogue's own on top |

#### The core's own features (core#945)

Server events sent once the action is done (after the commit; nothing when it fails or rolls back, and nothing while impersonating). None carries a text, a title, a person, an account id or anything inside a conversation.

| Event | Properties | When it is recorded |
|---|---|---|
| `core.account.registered` | none | `AuthServiceInterface::register()`, once the account exists with its base role. Never a sign-in |
| `core.auth.signed_in` | `method`: `password` or `two_factor` | The sign-in is complete, site and panel: `password` when the password alone signs in (`LoginController`, the panel's `PanelLogin`); `two_factor` when the code is accepted (`TwoFactorChallengeInterface::signIn()` for the site, `completeSignIn()` for the panel). The password step of an account with two-factor counts nothing; the automatic sign-in after signing up counts nothing; one sign-in, one event |
| `core.profile.updated` | `sections_changed_bucket` (count) | `UserProfileServiceInterface::update()` saved. How many parts changed among address, visibility, «Sobre mí», membership badge and layout (switches or order, against what the owner had chosen or the default), in buckets; never which or what they hold. A save without changes records nothing; with no stored layout the default order is the one compared |
| `core.proposal.submitted` | `content_type`: `events` or `articles` | `ProposalServiceInterface::submit()`, once, whether it waits for review or is published straight away |
| `core.push.subscribed` | none | Only the person's click (`POST /avisos/push/suscripcion`); never the page's refresh (`PUT`) |
| `core.notice.opened` | `category` (key) | `SiteNotificationServiceInterface::open()`: the notice's mail category key (`core.messages`, `forum.replies`), never which notice. A count of openings, repeats included (opening a read notice again counts again) |
| `core.conversation.started` | `kind`: `free` or `context` | A free conversation created by `PrivateMessagesInterface::start()`; a context conversation created by the first message of a person (`postInContext()`), never one a module opens for its thing. A count: not the conversation, its title, its text nor who takes part. `/mensajes*` is never a measured page, so these leave with the fixed address `/_server/core` |
| `core.contact.sent` | none | The contact form's mail is sent (not with the honeypot filled, an invalid form or no address configured) |
| `core.knowledge.guide_viewed` | `guide_id` (key) | A guide opened by somebody who may see it. The id is public (`core.content.browse-galleries`); the site's own guides (`site.*`) with an id longer than 50 characters are counted without it |
| `core.calendar.added` | `target`: `google`, `outlook` or `ics` | **Browser.** The destination chosen in «Añadir al calendario»: Google and Outlook open another site, so only the click sees it (the download would be a second, duplicate event). Never the entry |

`core.*` and `panel.*` events are the core's alone: the public `trackUsage()` refuses them. The core sends its own through `recordUsage()` (`@/utils/analytics/tracker`, not part of the public API); modules report filters with `trackFilter()`, which sends `core.filter.applied` for a filter their page declared (see [Filters and search](#filters-and-search)). Before core#943 the visit's event was called `page`; there is no exception to the naming rule.

**Events sent while the page is drawn (core#987).** A component that calls `trackUsage()` while it is drawn (a banner counting that it was shown) runs before Inertia registers the page. The event is not lost: it waits for the page the router is drawing (its component and address, read from the router, never from the caller) and goes out, with that page's module and component, as soon as that page is registered. Another page of the same component (`/eventos/a` then `/eventos/b`) is another page: the event waits for its own. It waits 3 seconds at most, at most five events wait (the oldest go first), and it is forgotten if another page, or none, is registered, if the page is not measured, analytics is off, «No rastrear» is on or somebody is impersonating. With the page already registered (same component and address) it goes out at once. `core.*` and `panel.*` events are still refused. Never call `trackUsage()` from an unmount hook or from a watcher that reacts to the page swap: while the swap runs the router already holds the incoming page, so the event is counted there. `trackFilter()` does not wait: a filter changes from the handler of a visible page.

**Events do not wait for earlier sends (core#990).** With Umami's script loaded, an event leaves in the very turn it is asked for; it never waits for the answers to the page view, the identification or an earlier event. While the script loads, events wait for it and are then *started* in the order they were asked, after the visit's own calls (identify, page view, `core.page.viewed`), which are all started in order in one turn. Requests run concurrently and Umami stamps each row when it arrives, so, rarely, an event's row can land just before its page view. On the same address, an event goes with the current visit. Umami 3.5's script sends every request with `fetch(..., { keepalive: true })`, so a request still in flight survives the page being left by a link in the same tab; that is why `navigator.sendBeacon()` is not used.

## Publisher

From the server, record a declared event with `UsagePublisherInterface` (`App\Application\Analytics\Services`):

```php
public function __construct(private UsagePublisherInterface $usage) {}

$this->usage->record('forum.thread.created', ['kind' => 'free', 'replies' => 0]);
```

- **After the commit.** Recorded inside a transaction, the event waits for it; a rollback drops it. Outside one, it is kept at once.
- **Queued, in batches.** The events a request, a command or a queued job commits are sent together once it ends, by one queued job (`SendUsageEventsJob`) to Umami's `/api/batch`. With the `sync` queue (development only) that job runs in the same process right after the answer is sent, so a slow Umami holds that PHP process for up to the sender's wait; any real queue keeps it away from requests. The job asks again whether analytics is on before sending: switched off meanwhile, what is left is dropped. A failure of Umami never reaches a page.
- **Never throws.** A module never wraps it in `try`.
- **Nothing while impersonating**, in either mode, nor inside the impersonation's safety net, **nor for a request that asked not to be tracked** (`DNT: 1` or `Sec-GPC: 1`), **nor while analytics is off**.
- **Only what is declared.** An undeclared event never leaves (warned once a day by name); an undeclared property, or a value that does not fit its type, is dropped (warned by key, never by value). `panel.*` names are refused: only the core's panel recorder publishes them.
- **Nothing taken on trust.** Like the real-time messages, the publisher checks every event's actor again. The core seals each actor it makes (an HMAC of every field with a key derived from the application key for this use alone), and an actor without a valid seal is refused: one a module built, even with a pseudonym of the right format, never leaves anything. Then a pseudonym of the pseudonym's format, a known audience (or `system`), and a clean address of the actor's kind: the panel's for a panel actor, the site's (or the module's fixed one) for any other. The system's own actor is refused while a web request is running, so it never stands for one that asked not to be tracked. An event whose actor does not hold is dropped, warned by the field that failed, never its value.
- **Resolved per call.** The publisher asks for the settings, the impersonation and the batch of the current request or job on every call, so keeping it in a singleton (a queue worker runs many jobs) never sends to an old batch.
- **Who.** From a request: the person's IP address and User-Agent (core#993) and the pseudonym and the audience the browser's tracker uses that day (so server and browser events of one browser can be followed together), origin `person`, or `staff` from the panel. A page that is never measured (private messages, account settings…) is never named: the event leaves with its module's fixed address.
- **Address.** The page the person was on: the page itself for a visit, the page a Livewire call was made on, and for a form sent to another address (an Inertia `POST`, `PUT` or `DELETE`) the page of the same site it was sent from (`Referer`). Without a same-site `Referer` (a request made by hand, or from another site) it names no page: the address it was sent to can hold a profile address or the like, so the event carries the module's fixed address `/_server/<module>` (`/_server/core` for the core), never the request's own path. A panel request without a same-site `Referer` goes as the panel's root (`/admin`), which names nothing personal. It is cleaned with the browser's very rule: no query, `/miembros/*` for public profiles, any segment that is digits alone, a UUID, a long hexadecimal string or a long mixed-case code as `*`. A panel page goes as its route (`/admin/events/{record}/edit`). A request that is never measured itself (by its path, its route's name or a page's `AnalyticsExclusions::exclude()` mark) names no page, not even the one it was sent from: like a job or a command, it gives the module's fixed address `/_server/<module>`. The page a Livewire call or a form came from is checked by its path and its route's name only (a page's mark is set when that page is drawn, so it is not known then).

### From a queued job or a command

A job runs without the request. Capture who the request was when queueing, and record with it:

```php
// In the request
SendWelcomeJob::dispatch($userId, $this->usage->currentActor());

// The job that carries an actor is encrypted: the actor holds the visitor's IP address and
// User-Agent, and the `jobs` and `failed_jobs` tables would keep them in clear text
final class SendWelcomeJob implements ShouldBeEncrypted, ShouldQueue
{
    // ...
}

// In the job
$this->usage->record('forum.welcome.sent', [], $this->actor);
```

`UsageActorDTO` holds plain values (pseudonym, audience, origin, address, for a web request the person's IP address and User-Agent, and the core's seal), so it travels in the job, and the seal keeps it from being changed on the way. Only take it from `currentActor()`: an actor built with its named constructors has no seal, and nothing is recorded for it. A request that asked not to be tracked, or an impersonation, gives an actor nothing is recorded for, later included. Without an actor, a job or a command (a console process with no request) records as the **system**: no pseudonym, origin and audience `system`. Use that only for what the system does on its own (a waiting list moved by the scheduler). A web request is never the system, not even one no route answers.

### Where events go

Events go to the site's Umami website. The panel's (automatic ones, and those a module records while the team works in the panel) go to the panel's website while the panel is measured (`UMAMI_PANEL_WEBSITE_ID` and **Medir también el panel**); otherwise to the site's, with the audience `staff`.

An event whose actor comes from a web request (the panel's included) is sent with the person's IP address and User-Agent in its `payload.ip` and `payload.userAgent`, so Umami puts it in the same session as that person's page views; Umami uses the address only to work out the session and the country, and does not store it. The actor seals both, the job that carries them is encrypted and they are never logged: a module that queues its own job with an actor must make that job `ShouldBeEncrypted` too, and never log or put in a message what it holds. The system's actor (jobs and commands) sends no address and keeps a fixed browser User-Agent (Umami records nothing for one its bot check flags). See [Server events in Umami](../analytics.md#server-events-in-umami). Each event carries the time it was recorded.

## Panel events

Every resource and page of the panel, the core's and the modules', is counted without any work of the module:

| Event | When | `action` |
|---|---|---|
| `panel.<resource>.created` | A record created from its create page or a `create` action | `create` |
| `panel.<resource>.updated` | A record saved from its edit page or an `edit` action | `save`, `edit` |
| `panel.<resource>.deleted` | A `delete` or `forceDelete` action, of a row, the header or in bulk | `delete`, `force-delete` |
| `panel.<resource>.restored` | A `restore` action | `restore` |
| `panel.<resource>.action` | Any other named action (header, row or bulk) once it has run | its name in kebab-case (`reset-two-factor`) |

Properties: `module` (the module owning the resource or page), `resource` and `action`. Never the record, its id or its data.

`<resource>` comes from the class: a resource without `Resource` (`EventResource` → `event`, `KnowledgeGuideResource` → `knowledge-guide`), a page without `Page` (`SiteSettings` → `site-settings`, `ModulesPage` → `modules`), a relation manager without `RelationManager` (`PhotosRelationManager` → `photos`), a widget without `Widget`. **Renaming a resource or a page class renames its events.** Two modules may have classes with the same name: tell them apart with `module`.

They are heard from Filament's own events, once an action completes: an action that halts, fails validation, or is refused while only looking at someone else's account is never counted, nor one whose transaction rolls back, and opening or drawing a page counts nothing (that is the panel's visit). Actions a form field brings with it (adding, deleting or moving a repeater's or a builder's items, the rich editor's toolbar, a select's «create option») are not counted either: they change nothing until the form is saved, and saving counts. Actions the page places in a form do count: a field's hint, prefix and suffix actions, `Actions::make([...])`, a section's header actions (a «send a test mail» button). «Create another» counts one creation. Name actions with care: the name is what dashboards show.

## Test helper

Module suites use the trait `Tests\Support\Analytics\InteractsWithUsageEvents`:

```php
use Tests\Support\Analytics\InteractsWithUsageEvents;

final class ForumUsageEventsTest extends ModuleTestCase
{
    use InteractsWithUsageEvents;

    public function test_the_declarations_are_valid(): void
    {
        $this->assertUsageEventsAreValid(new ForumServiceProvider($this->app));
    }

    public function test_creating_a_thread_is_counted(): void
    {
        $usage = $this->fakeUsageEvents();

        // … create a thread …

        $usage->assertRecorded('forum.thread.created', ['kind' => 'free']);
        $usage->assertNothingUndeclared();
    }
}
```

- `assertUsageEventsAreValid($provider)` fails with the reason a definition would be left out, or when a name is declared twice.
- `fakeUsageEvents()` installs `FakeUsagePublisher`: it keeps what would leave (after the commit, with the catalogue's cleaning) instead of queueing it. `assertRecorded($name, $properties = null, $times = 1)` compares the cleaned properties (without the automatic ones), `assertNotRecorded()`, `assertNothingRecorded()`, `assertNothingUndeclared()` (an event recorded without a declaration), `recorded()`.
- The module's declarations must be in the catalogue: they are once the module is enabled in the test.

## Filters and search

*Core ≥ the release with #944.*

### Filters

A page's owner (the core or a module) declares each filter of its pages. The declaration is a plain value, `App\Application\Analytics\DTOs\UsageFilterDTO`:

| Field | Rule |
|---|---|
| `key` | Lower snake case, up to 40 characters (`system`, `only_mine`). Unique per page. |
| `page` | The Inertia component of the page (`GameTables/Index`), never a path or slug. |
| `values` | A closed list, a closure that reads it from data, or none (an open filter). |

```php
// ModuleServiceProvider
public function registerUsageFilters(): array
{
    return [
        // A closed list
        UsageFilterDTO::closed('mode', 'GameTables/Index', ['table', 'campaign']),
        // Read from data, only when this page is built
        UsageFilterDTO::fromData('system', 'GameTables/Index', static fn (): array => GameSystemModel::query()->pluck('slug')->all()),
        // Free text or dates: the value is never sent, only that it was used
        UsageFilterDTO::open('search', 'GameTables/Index'),
    ];
}
```

Values are short words: `[a-z0-9]` then `[a-z0-9_.:-]`, up to 50 characters (slugs fit; names, emails and texts do not), without repeats, at most 200 per filter. A list with anything else is refused when the DTO is built (a closure's list is cleaned instead: what does not fit is dropped). `set` and `none` are reserved: `set` is what the browser sends for an open filter or a value outside the list, `none` for a filter that was cleared.

How the browser learns the lists, without inflating the shared prop: `HandleInertiaRequests` adds `analytics.filters` to a page's own `analytics` prop once the page's component is known, with the filters declared for that component only (`{ system: ['dnd5e', …], search: null }`). A closure runs only for that page, on a measured request. A closure that throws or does not return a list drops that filter alone (nothing is sent for it) and logs one warning a day with the page, key and module, never the closure's message. Who may declare what: the core any page; a module only pages whose component's first segment is one of its own page prefixes (`registerPagePrefixes()`), the rest is left out with the daily warning. The core's declaration of a page and key always stands over a module's; two declarations of the same key from modules drop both. A page keeps at most 10 filters. Values read from data are kept in the cache for 5 minutes, so a value added meanwhile is sent as `set` until then.

The page's component calls `trackFilter(key, value)` **once per change, from the handler that applies the filter**, never from a watcher on the page's props (a reload or Back would count again):

```ts
import { trackFilter } from '@/utils/analytics';

function chooseSystem(slug: string | null): void {
    trackFilter('system', slug); // null: the filter was cleared
    router.visit(urlWith({ system: slug }), { preserveState: true });
}
```

The event is `core.filter.applied` with `{ module, page, filter, value, audience }`. `value` is the declared value as it is when the list holds it; any other value, and every value of an open filter, goes out as `set`; null or an empty string as `none`. A key the page did not declare sends nothing, and a page without declarations never sends filters. A multiple choice reports the value just chosen (and `none` when the last one is taken off); never join several into one value.

Core filters: `tag` on `Events/Index`, `Articles/Index` and `Gallery/Index` (the slugs of the tags each page offers), `only_mine` on `Calendar/Index` (`on`) and `unread` on `Notifications/Index` (`on`; that page is never measured, so it only holds its place).

### Testing the declaration

`Tests\Support\Analytics\UsageFilterContractTests` (and `UsageFilterTestCase`, a `ModuleTestCase` with the module enabled) read the registry as a site does:

```php
final class GameTablesUsageFiltersTest extends UsageFilterTestCase
{
    protected ?string $moduleName = 'game-tables';

    public function test_the_index_declares_its_filters(): void
    {
        $this->assertUsageFilters('GameTables/Index', [
            'mode' => ['table', 'campaign'],
            'system' => [],          // data: add the rows the closure reads first
            'search' => null,
        ]);
    }
}
```

Test also that a value outside the list is not sent: `trackFilter()` is tested in the module's page spec by mocking `@/utils/analytics`.

### Search

The site search (`/buscar`) sends `core.search.performed` with `{ scope, results_bucket, length_bucket, term? }`, described in [docs/analytics.md](../analytics.md#what-is-measured). The core does it for its own search.

Ranges, for both events and any new one:

| Counts (results) | `results_bucket` | Characters (query) | `length_bucket` |
|---|---|---|---|
| 0 | `0` | 1–2 | `1-2` |
| 1 | `1` | 3–5 | `3-5` |
| 2–5 | `2-5` | 6–10 | `6-10` |
| 6–20 | `6-20` | 11–20 | `11-20` |
| 21 or more | `21+` | 21 or more | `21+` |

### Clicks

Send the clicks that matter with `trackUsage()` from the click's handler, never with a `data-umami-event` attribute: the tracker runs with `data-auto-track="false"`, which does not attend them. `NoUmamiAutoTrackAttributeTest` fails if one appears in the core's `.vue` and Blade templates.

## Heatmaps and your middleware

A page can carry a heatmap only when nothing in front of it may refuse a guest. A middleware your module pushes to the `web` group (a banner, a script injector) is unknown to the core, so it would make every page of the site count as private. If it lets every visitor through, declare it by overriding `publicMiddleware()` in the provider:

```php
public function publicMiddleware(): array
{
    return [InjectBanner::class];
}
```

Only classes inside the module's own namespace count, and only while the module is enabled; the rest is ignored with a warning (a module's namespace must itself be inside `Modules\`, so the core's or a vendor's classes can never be declared). A declared class is trusted wherever it appears, whatever its parameters or alias: declare only a middleware that never refuses a guest under any parameter. Details in [Analytics](../analytics.md#heatmaps).
