# Usage analytics

Usage analytics is optional per installation (core#942). With it, the site and the panel send their visits to [Umami](https://umami.is), self-hosted or in the cloud, so the dashboards there can tell which pages, modules and features are used and which are not. Without it nothing changes: no script loads, nothing is sent and the security policy stays as it is.

What matters is behaviour, not who did what: visits carry no account, name, email, profile address or anything somebody wrote, only a pseudonym that changes every day and is never sent with any data of the account.

## Turning it on

1. In Umami, create a website for the public site and, if the panel is to be measured too, a second one for the panel (so the team's visits never mix with the public's).
2. Set the variables and restart the application:

   | Variable | Required | What |
   |---|---|---|
   | `UMAMI_SCRIPT_URL` | yes | The tracker, an https address ending in `.js` (`https://umami.example.org/script.js`) |
   | `UMAMI_WEBSITE_ID` | yes | The site's Umami website (UUID) |
   | `UMAMI_PANEL_WEBSITE_ID` | no | The panel's Umami website (UUID); without it the panel is not measured |
   | `UMAMI_HOST_URL` | no | Base of Umami's API when it is not the script's folder (https) |
   | `UMAMI_HEATMAP_PATHS` | no | Pages with a heatmap until the panel saves its own list (see [Heatmaps](#heatmaps)) |

   Every address must be https (plain `http://localhost` or `http://127.0.0.1` only with `APP_ENV=local`, for a Umami on the development machine), without user, query or fragment, and the websites UUIDs. A missing or invalid value keeps everything off; console processes (each worker start, each command) log `A UMAMI_* setting is missing or invalid`.
3. Give `analytics.configure` (no default role, tab *Sitio* of the role editor, section *Analítica*) to whoever decides, and turn on **Medir el uso del sitio** in *Sistema → Configuración → Analítica*. It is off by default. **Medir también el panel** is on by default and only counts with `UMAMI_PANEL_WEBSITE_ID`.

`php artisan analytics:status` says whether it is on (exit 0) or off (exit 1), and why.

Umami's address and websites stay in the environment, never in the panel: the security policy opens to that origin and every page loads the script from there, so a setting editable from the panel would let anyone holding the permission choose a script every visit runs. The installation makes measuring possible; the panel decides whether it is used. Settings that cannot be read count as off.

If the Umami host sits behind a proxy or a firewall that challenges bots, it must let browsers through to `/script.js`, `/recorder.js` and `/api/*` (`send`, `record`, `websites/<id>/recorder`): a script or a `fetch()` cannot answer a challenge, and everything would be refused silently.

## What is measured

**Site.** The core sends one visit per Inertia page (Umami's own automatic tracking is off: `data-auto-track="false"`), with:

- the page's path without query or fragment; public profiles (`/miembros/<handle>` and below) all as `/miembros/*`; any path segment that looks like an id or a token (digits alone, a UUID, a long hexadecimal string, a long mixed-case code with digits) as `*`, the same rule as the server's events and the heatmap patterns;
- the Inertia component as its title (`Events/Show`), never the tab's title;
- the previous page as its referrer, written the same way; another site by its origin alone (`https://example.org/`).

Besides what the core writes, Umami's tracker sends the screen size and the browser's language, and Umami works out the browser, the operating system and the device type from the User-Agent, and the country, region and city from the IP address (which it uses for that and for the session, and does not store). The privacy policy says all of it. `beforeSend` keeps those fields on purpose and only rewrites the address, referrer and title. These are the fields of the Umami version this documentation is written for: check them again when the instance is upgraded and the policy still says the same.

Umami keeps no data on a visit, so each visit goes with an event `core.page.viewed` carrying `module` (the page's owner, from the module page prefixes; `core` otherwise), `page` (the component), `audience` and `origin` (`person`).

**Panel.** One visit per page load to the panel's website, with the route's address as Laravel writes it (`/admin/events/{record}/edit`, never a record), the Filament page as its title (`EventResource/EditEvent`, `SiteSettings`) and the same `core.page.viewed` event, whose `module` is the module owning the page's class and whose `origin` is `staff`. Other panel pages are never named as a referrer.

**Filters and search.** Two events say what people look for, never what they wrote:

- `core.filter.applied` (`module`, `page`, `filter`, `value`): somebody changed a filter on a page. Only filters the page's owner declared are sent, and `value` is one of the values the declaration lists. Anything else (a value outside the list, any value of an open filter such as free text or dates) goes out as `set`; a filter that was cleared goes out as `none`. It is sent once per change, from the handler that applies it, not on every load. How to declare one: [usage-events.md](modules/usage-events.md#filters-and-search).
- `core.search.performed` (`scope`, `results_bucket`, `length_bucket`, `term`): the site search ran. `scope` is `all` or the tab's type, `results_bucket` how many results it had (`0`, `1`, `2-5`, `6-20`, `21+`) and `length_bucket` how many characters the query had (`1-2`, `3-5`, `6-10`, `11-20`, `21+`). `term` goes only when it passes the rule of the searches without results (`AnonymousQueryNormalizer`: never with `@` or seven or more digits, never under two characters), written in lower case without accents, with single spaces and cut to 50 characters; otherwise the event goes out without it. On top of that rule, for analytics alone, a term is never sent when it looks like something other than words: an address (`://`, `www.`, a domain with a path), a word of 20 characters or more, a word of 8 or more that mixes letters and digits (a token, a key, a code) or a long hexadecimal or base64 string. The server decides (`AnalyticsSearchTerm`); the browser only carries it. Each answer of the server carries a new `usage.id`, and the browser counts an id once per tab (kept in the session's storage), so Back and Forward, which restore the page with the same one, never repeat the event; a reload of the page (F5 sends `Cache-Control: max-age=0` or `no-cache`, a visit of Inertia never does) is not a search and carries no `usage`. Later pages of a search (more results), failed searches and queries that are too short send nothing.

The address of a page never carries the query, so `?tags=…`, `?q=…` or any token in it never reaches Umami: filters and searches travel only as the events above.

**Clicks.** Clicks that matter are sent from code with `trackUsage()`, never with `data-umami-event` attributes: the tracker runs with `data-auto-track="false"`, which does not attend them, and an attribute in a template would name an event outside the catalog. A test (`NoUmamiAutoTrackAttributeTest`) fails if one appears in the core's templates.

**Usage events** (core#943). Besides visits, the core and the modules send events declared beforehand, from the browser and from the server: what was really used, such as a thread created or a filter applied. The panel's creations, saves, deletions and named actions are counted on their own (`panel.<resource>.<verb>`). Server events are queued and sent in batches to Umami's `/api/batch` after the request, with the address and User-Agent of the person whose request they come from (so they land in the session of their browser; Umami does not store the address) and, for the system's own events, a fixed browser User-Agent and no address. See [Usage events](modules/usage-events.md). The core's own list (core#945) counts that an account was created, a sign-in completed (with the password or with the second factor), a profile saved (with how many parts changed), a proposal sent, a browser subscribed to push, a notice opened (its category only), a private conversation started, a contact message sent, a help guide read (its public id) and an «Añadir al calendario» destination chosen: never a text, a person, an account or what is inside a conversation.

**Audience.** `guest` (nobody signed in), `member`, `socio` (association member, through `AssociationMembershipServiceInterface`) or `staff` (`admin.access`). A failing check counts as `member`. Server events the system sends on its own (a job or a command nobody started from a page) carry `system`, which is not one of these audiences (`AnalyticsAudience`): filter it out of any audience breakdown.

**Pseudonym.** Each browser session gets a random seed, kept in the session (never in a table and never in a cookie of its own); the pseudonym is an HMAC of the seed and the day in the display zone, with a key derived from `APP_KEY` for this use alone, cut to 32 hexadecimal characters. The browser hands it to Umami with `umami.identify()` (Umami's distinct id). Signing in keeps the seed, so the day's journey goes on; signing out empties the session and with it the seed; the next day gives another pseudonym. Umami can follow one browser within a day, and nothing it receives names the account. The installation itself could link them: with the database sessions driver the `sessions` row keeps the seed next to the account's `user_id`, so whoever holds the database and `APP_KEY` can work out an account's pseudonym for that day. That is the same trust as the rest of the site's data; the pseudonym only keeps the account out of Umami.

**Never measured.**

- Private messages (`/mensajes*`), account settings (`/perfil*`), notices (`/avisos*`), signing in with a code, email verification, password resets, mail links (unsubscribe and mute links name the account), the personal calendar feed, `/broadcasting/auth`, `/sw.js`, `/manifest.webmanifest`, `/up`. The list lives on the server (`AnalyticsExclusions`: route names and paths), which also hands it to the browser, whose tracker checks it again.
- Error answers: Laravel's error pages are not Inertia pages, and an Inertia page answered with a status of 400 or more gets a null `analytics` prop, whoever set the status (`HandleInertiaRequests`).
- Anything while impersonating, in either mode.
- Anything from a browser that asks not to be tracked: `DNT: 1` or `Sec-GPC: 1` on the server, `navigator.doNotTrack` or `navigator.globalPrivacyControl` in the browser.
- Performance reports of Umami's tracker (`data-performance` stays off). Error reports leave only under the rules of [Browser errors](#browser-errors).

The tracker only sends from the host of `APP_URL` (`data-domains`): a copy of the site under another address sends nothing.

`data-before-send` is the last barrier in both places: only visits, declared events, identify calls and (under their own rules) error reports of a page being measured leave, always with that page's clean address, referrer and title. An event leaves only when the catalogue declares it for the browser (the `analytics` prop carries the names and their properties), with its declared properties that fit their type and the page's own `module`, `page`, `audience` and `origin`; an identify call carries the audience alone.

## Browser errors

With **Registrar errores del navegador** on (default, inside the global switch; the panel's errors also need the panel to be measured), Umami groups the JavaScript errors of the site and the panel into issues: how many times, on which pages. A setting that cannot be read counts as off, and nothing is reported on excluded pages, while impersonating, with «do not track» or with the switch off, exactly like visits.

**How they are captured.** The tracker loads with `data-errors="true"` (`false` with the setting off) and Umami itself listens to `error` and `unhandledrejection`. Umami builds the report and hands it to `data-before-send` with the type `error`; what that function returns is what is sent (Umami keeps the report's identifying fields), so every report is rewritten there (`resources/js/utils/analytics/errors.ts`, shared by the site and the panel):

- **Message.** Never as written: it may carry an email, a token or something somebody typed. A message of a known shape (`Cannot read properties of undefined (reading '…')`, `… is not a function`, `Failed to fetch`, a failed chunk or module import, `Unexpected token`…) goes as a fixed phrase (`Cannot read properties of undefined`), without any of its text; any other goes as the error's type alone.
- **Type.** A native name (`TypeError`, `RangeError`…) or one ending in `Error` or `Exception` of at most 40 characters (`ChunkLoadError`); anything else, which code could fill with whatever it likes, goes as `Error`.
- **Stack.** Only frames of the site's own scripts (same origin, under `/build/`, modules included; in the panel also Filament's `/js/filament/…`, `/js/admin/…` and Livewire's script), read only from lines shaped as frames (`at …` or `name@location`), never from the `Type: message` header, as `at /build/<file>.js:<line>:<column>`: no query, fragment, function arguments or other origin. At most 10 frames.
- **Dropped.** Any error whose top frame is not the site's own (extensions, other origins, `Script error.` with nothing to show) and any with no frames at all, unless code reported it itself (below).
- **Page.** The clean path as in visits, and the tags `module`, `page` (the component) and `audience`. The fingerprint is the type, the phrase and the top frame.

**Errors Vue catches.** `app.config.errorHandler` reports them and then calls the handler the app already had (or logs them, as Vue does without one). `ModuleSlot`, `SiteBlock`, `ProfileSection` and `ConversationThread` drop a failing component and so stop Vue from reaching that handler: they call `reportError()` (`@/utils/analytics/tracker`) themselves. These go through `umami.captureException()`, so the same barrier applies; code that reports an error itself may have no stack, and then only its type leaves.

**Limits.** Per tab (kept in `sessionStorage`, so a reload does not reset them; if the storage is unavailable, fails on read or write or holds a value that is not ours, nothing is reported): the same error on the same page is sent at most once every 5 minutes, and a tab sends at most 20 reports in all. Umami adds its own cut (20 per minute per page). A looping error therefore costs one report.

**Panel.** The panel is not an Inertia page and has no import map, so its analytics script loads `resources/js/panel/usageErrors.ts` (a build entry that exposes the same rules) before Umami's, and Umami's capture starts only once it has loaded. Without the build, or if it fails to load, the panel reports no errors.

**Development.** With the Vite dev server (`public/hot`) scripts come from another origin, so their frames are not reported.

**What Umami cannot see.** Errors before its script loads, errors of resources (images, scripts that fail to load) and anything outside a measured page.

## Server events in Umami

Server events (core#943) are sent from the server, but they are the person's: Umami works out the session from the website, the IP address, the User-Agent and the pseudonym, so an event sent with the server's own address would open a session of its own, in the server's country, and no funnel could join a page view with it (core#993).

- **A web request's events** carry the person's IP address (`Request::ip()`, with the trusted proxies applied) and User-Agent in each item's `payload.ip` and `payload.userAgent`. Umami's `/api/batch` hands every item to `/api/send`, which reads them per item from the payload instead of the request's, so the batch needs no grouping: each event goes with its own person. They land in the same Umami session as that person's page views, with their country and device. Umami uses the address only to work out the session and the country, and does not store it.
- **Where they live.** Both are captured with the actor (`UsageActorDTO`) and sealed with the rest of its fields, so changing either breaks the seal and the event is dropped. They travel only in the queued job, which is encrypted (`ShouldBeEncrypted`: `jobs` and `failed_jobs` hold them encrypted), and are never logged, put in an exception message or kept anywhere else. An address that is not a valid IP, a User-Agent over 500 characters or with control characters, or either one on its own is refused.
- **Preconditions of the deployment.** The session only matches when the address Laravel reads (`Request::ip()`) is the one Umami sees from the person's browser:
  - `TRUSTED_PROXIES` must cover the real hops between the person and the application. With Laravel 13.45 or later, `*` trusts only the last hop, so a chain of several proxies needs them listed.
  - The application must not be reachable without the trusted proxy in front of it. With `TRUSTED_PROXIES=*`, a request that reaches the application directly can set its own address through `X-Forwarded-For`, and with it the session and country its events carry in Umami.
  - The site and Umami must be reached over the same IP family. If one has an IPv6 (AAAA) record and the other does not, a dual-stack browser reaches them with different addresses and the sessions split, whatever the core sends.
  - The core writes the address the way Umami reads it: an IPv4-mapped IPv6 address (`::ffff:203.0.113.7`) becomes plain IPv4 and IPv6 goes in its canonical form.
- **Why the sessions match.** Umami 3.5 derives the session from the website, the address, the User-Agent, its daily salt and the distinct id. The browser's tracker identifies with the day's pseudonym before its first visit and sends it as `id` on every later call; a server event carries the same pseudonym as `id`, the same website and, now, the same address and User-Agent, so the hash is the same. An event without a pseudonym carries no `id`, like a browser that was not identified.
- **A request without a usable address or User-Agent** (no valid IP, a User-Agent that is empty, only blanks or only control characters) sends neither: the event goes out with the fixed User-Agent and no address, like the system's, and opens a session of its own. A User-Agent is cleaned (valid UTF-8, no control characters, cut to 500 bytes without splitting a character) before it is sealed.
- **The system's events** (jobs and commands nobody started from a page) carry no address and keep the fixed User-Agent of a desktop browser (Umami records nothing for one its bot check flags, and nothing for a missing one). In Umami's reports these show as a desktop browser on Linux, in the server's country: read country, browser and device from the visits and from the events of people, never from the system's.
- **The panel's events** (`panel.*` and what a module records while the team works there) come from a request, so they carry the person's address and User-Agent too.
- Nothing changes in what is not sent: no event with «No rastrear» or Sec-GPC, while impersonating, inside the safety net or with analytics off.
- The alternative to the fixed User-Agent for the system is turning Umami's bot check off on the Umami installation (`DISABLE_BOT_CHECK`), so that a User-Agent naming no browser would be recorded. That affects every website of that installation, so it is for whoever runs it to decide; the core does not do it and does not depend on it.

## Heatmaps

Umami's heatmaps come from its session recorder (`recorder.js`, next to the tracker), which also stores replays of those visits. It loads only:

- on the pages listed in *Analítica* → **Páginas con mapa de calor** (`UMAMI_HEATMAP_PATHS` until the page saves its own list, even an empty one): `/eventos` for that page, `/eventos/*` for every page below it;
- when the page was reached without query or fragment;
- never when the browser asks not to be tracked.

The recorder is a script of its own: it does not go through `data-before-send`, does not read `data-domains` or «do not track» by itself (so the core never loads it when the browser asks not to be tracked, see above), and keeps the address as the browser shows it (`location.href`, query and fragment included) with every click and scroll, following `pushState`, `replaceState` and Back and Forward. None of the cleaning above reaches it. So a heatmap page must be a public one whose address names nobody and nothing secret, and the core refuses (`AnalyticsHeatmapRule`, which fails closed) any pattern that:

- meets a page that is never measured, or `/*`;
- meets a page measured as a group (public profiles);
- has a segment that looks like an id or a token (digits alone too);
- covers a page that may refuse guests: any route whose middleware, groups and aliases expanded, is `auth` (or a subclass, with a guard such as `auth:sanctum`), a gate (`can:`, `Authorize`), `verified`, `email.verified-if-required` named on the route (inert inside the `web` group), `signed`, or anything the rule does not know. Only the middleware of `AnalyticsHeatmapRule::PUBLIC_MIDDLEWARE` (the web stack, throttling, the core's own switches) leave a page public; a module's own middleware, an alias nobody answers for and any failure reading the route make it private (it fails closed). A module whose page is public and has a middleware of its own (or one it pushes to the `web` group, like a cookie banner's) is never offered a heatmap until the module declares it with `ModuleServiceProvider::publicMiddleware()`, a list of the module's own middleware classes that never refuse a guest, signed in or not (core#998; empty by default). Only enabled, compatible modules count, because only a loaded module's provider is asked (`PublicMiddlewareRegistryInterface`, filled by `ModuleLoader`). A declared class that does not exist, is not inside the module's namespace (which must itself be inside `Modules\`) or is not a class is ignored with a warning once a day (`analytics:middleware:warned:`, module and reason), a provider that throws declares nothing, and a middleware of the core or of another module can never be declared this way. A declared class is trusted wherever it appears, whatever its parameters or alias, so declare only a middleware that never refuses a guest under any of them. The declarations are part of the fingerprint below, so changing them recalculates the decisions;
- for a prefix, covers a page whose address carries a parameter not known to hold words. A parameter counts as words only when its name is one of `AnalyticsHeatmapRule::ALLOWED_NAMES` (`slug`, `category`, `tag`…), when a `where` constraint refuses ids and tokens (`[a-z-]+`, not `[a-z0-9-]+`), or when it is bound to a model by a key named in that list (`{table:slug}`, or a model whose `getRouteKeyName()` is `slug`; never `{user:email}` or a handle). Anything else, a model that cannot be read included, may be an id.

The panel refuses such a line when saving; one in `UMAMI_HEATMAP_PATHS` (or saved before a route changed) is left out with a warning in the log, once a day, naming the reason and a short hash of the pattern, never the pattern. Decisions are kept in the cache under the route table and the deploy (`AnalyticsExclusions::routesFingerprint()`: `RULES_VERSION`, the core's `VERSION` and deployed commit, the enabled modules and their versions, a hash of the classes modules declare public, a hash of the contents of the files that define routes (`RouteFilesFingerprint`: the `.php` files of the core's `routes/` folder and of each module's, subfolders included (symbolic links to folders are not walked, so nothing under them counts), and `bootstrap/app.php`, which defines the web group and the middleware aliases; the files are listed and hashed once per process, that is once per request under PHP-FPM, and the mark itself is not cached: a cache round trip costs as much as hashing a few small files), and the compiled routes file or the number of routes), so the decisions themselves are cached under that fingerprint and the routes are walked once per pattern and deploy, and a deploy or a module update never reads an older decision, even with no deployed commit and routes not cached, as long as the change is in one of those files. Routes defined elsewhere (a provider, a package) follow the core's version, the commit, the enabled modules and the number of routes. When any of it cannot be read the key carries the constant `unreadable`: nothing is written to or read from the cache under it, and the decision is worked out again once per process; a warning is logged once a day with only the reason (`route_fingerprint_unreadable`), never a path, so it is noticed. Raise `RULES_VERSION` whenever the lists or the rule change (it is 3 since modules can declare public middleware).

The recorder cannot be unloaded, so leaving a page that loaded it always loads the next page in full: links, Back and Forward, and forms that land on another page (a form answered by the same page stays). A form's answer is drawn by Inertia before the full load starts, but hidden from the recorder (`rr-block` on the app's root) and with the address frozen, and only the full load counts as a visit. It is not loaded again on the next page unless that page has a heatmap too.

How many visits are recorded and how much of each page is hidden is set in Umami, per website (recorder on, heatmaps, sample rates, mask level): leave the mask at `strict`, which hides every text and form field. The recorder needs nothing more from the security policy than the tracker (no worker, no `blob:`).

Keep the list short and public: the home page, the list of events, an event page, the forum's home.

## Security policy

While analytics is on, the site's `script-src` gets the script's origin and `connect-src` the API's (`UMAMI_HOST_URL`'s, or the script's). The panel's policy gets them only while the panel is measured. Off, incomplete or unreadable, neither changes.

## Modules

Modules record a use from the browser with `trackUsage(name, data)` (`@/utils/analytics`, public API) and from the server with `UsagePublisherInterface::record()`, only for events they declare with `registerUsageEvents()` (see [Usage events](modules/usage-events.md)): anything undeclared is dropped, and `trackUsage()` refuses `core.*` and `panel.*` events, which only the core sends. The page's `module`, `page`, `audience` and `origin` go with it. It does nothing while the page is not measured.

**Instant visits.** A visit made with Inertia's `component` option swaps in a placeholder page of the expected component at once, built from props copied off the page being left, and fires `navigate` for it before the server has answered. The tracker marks such a visit in `before` (the visit carries a `component`) and never counts that placeholder: the real answer, whatever page it is (the expected one, a sign-in page after a redirect), is counted once when `success` arrives, with its own props. An instant visit answered with validation errors (Inertia fires `error`, not `success`; its swap is a `replace`) is counted by the `error` listener the same way, and one that never gets an answer counts nothing. A usage event asked from the placeholder page that outlives the three seconds a pending event waits for its page to register is dropped: a known limit.

Pages a module changes in the browser alone (`router.push()` or `router.replace()` from Inertia, without a request) count as a visit when the address or the component changes. Their props were made in the browser, so they carry neither who is looking (the server's latest answer says it) nor a heatmap (the recorder never loads on them). Inertia announces them as `navigate` and then `clientVisit`; only visits that went through `before` (every request to the server) count from `navigate`.

A page that must never be measured, whatever its status, calls `AnalyticsExclusions::exclude($request)` (`App\Infrastructure\Analytics`) before rendering it; its `analytics` prop is then null.

Server events go through `UsagePublisherInterface`, which reads who a request is with `AnalyticsVisitorInterface::current($request)` (`App\Application\Analytics\Services`): null when nothing about the request may be measured (off, «do not track», impersonating), otherwise an `AnalyticsVisitorDTO` with the pseudonym and the audience, plain values a job can carry.

## Changing Umami instance

Nothing in the code names a host: moving to another instance, self-hosted or in the cloud, is changing the variables and restarting. Create the websites there and use their ids. History moves with Umami's own export and import. Features an instance lacks degrade without breaking anything: without the recorder no heatmap, and a tracker that cannot load sends nothing.

## Privacy policy (core#1306)

The core's privacy policy has its own section, "Estadísticas de uso", with a list that says what the code does: what is measured (the page without parameters or ids, the referrer, the device, browser, operating system, screen size and language, some actions, the search term with its limits, never a name, an email or what somebody writes apart from what is searched for), that the tool sets no cookies, the daily pseudonym and the audience type, that the IP address and the browser are used to work out the session and the approximate location (country, region and city) and that the tool does not store the address, heatmaps and session replays, browser errors without their message, the panel measured apart, what is not measured (the pages of private messages, account settings, notices and password recovery, apart from counting that a conversation was started, a notice opened, browser notifications turned on or the public profile saved, never with whom or what it holds), Do Not Track and Global Privacy Control, what the data are for ("No usamos estos datos para saber qué hace una persona concreta") and how long they are kept. Section 5 keeps the legal basis, whether giving the data is compulsory and refers to it.

- **Template** (`PrivacyPolicyTemplate`, `UsageStatisticsSection`): the section is always there, with each optional line prefixed "si la asociación lo ha activado". It sits before "Modificaciones". Its version is 3.
- **Assembled policy** (`PrivacyPolicyAssembler`): the section is written only if the site measures its use (`AnalyticsConfigurationInterface::enabled()`). The lines about replays, browser errors and the panel appear only if each is on (`heatmapPaths()`, `capturesErrors()`, `measuresPanel()`). Numbering and cross-references hold with and without it. If the measurement cannot be read, the section is written and the policy is not marked complete (`PolicyAssemblyDTO::$measurementRead`).

### Data of the tool

The **Analítica** settings page has an optional block, "Datos de la herramienta", that the policy reads when it is shown, never when it is saved: the tool's name (`analytics_tool_name`), where it is hosted (`analytics_tool_hosted_in`), the provider that serves it (`analytics_tool_provider`), whether that provider may treat data outside the European Economic Area (`analytics_tool_provider_outside_eea`) and the months the data are kept (`analytics_retention_months`, 1 to 120, 25 by default). The texts are plain, at most 80 characters and never markup (`AnalyticsToolText`).

They reach the text through labels that stand for whole sentences, like the `{{plazo_*}}` ones (`UsageStatisticsLabels`, called first by `RetentionLabels`):

| Label | Says |
|---|---|
| `{{estadisticas_herramienta}}` | The name, where it is hosted and who serves it, one sentence for each filled datum |
| `{{estadisticas_proveedor}}` | The provider among the recipients, only if filled |
| `{{estadisticas_transferencias}}` | The possible transfer outside the EEA with the guarantees (adequacy decision or article 46), only with provider and mark |
| `{{estadisticas_conservacion}}` | How long the data, replays included, are kept |

An empty datum removes its whole sentence, and its list item or paragraph when the label is alone in it. If the settings cannot be read, the sentence is left out and nothing is invented. A label nobody knows is left as written. `{{plazo_propuestas}}` is the period rejected proposals are kept (`proposals_rejected_retention_days`), in the template and in the assembled policy.

Saving any of these settings refreshes the legal pages in the search index, like the retention periods.

The core cannot delete anything inside the analytics tool, and the tool keeps its data without any time limit unless somebody deletes it. Whoever runs the tool must schedule that cleanup for the months set on the page (replays included), or change the months to the period really applied. Both must say the same thing: the field says so beside it.
