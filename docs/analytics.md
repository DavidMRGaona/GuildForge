# Usage analytics

Usage analytics is optional per installation (core#942). With it, the site and the panel send their visits to [Umami](https://umami.is), self-hosted or in the cloud, so the dashboards there can tell which pages, modules and features are used and which are not. Without it nothing changes: no script loads, nothing is sent and the security policy stays as it is.

What matters is behaviour, never who did what: visits carry no account, name, email, profile address or anything somebody wrote, and a pseudonym that changes every day links the visits of one browser within one day only.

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

- the page's path without query or fragment; public profiles (`/miembros/<handle>` and below) all as `/miembros/*`; any path segment that looks like an id or a token (a UUID, a long hexadecimal string, a long mixed-case code with digits) as `*`;
- the Inertia component as its title (`Events/Show`), never the tab's title;
- the previous page as its referrer, written the same way; another site by its origin alone (`https://example.org/`).

Umami keeps no data on a visit, so each visit goes with an event `page` carrying `module` (the page's owner, from the module page prefixes; `core` otherwise), `page` (the component) and `audience`.

**Panel.** One visit per page load to the panel's website, with the route's address as Laravel writes it (`/admin/events/{record}/edit`, never a record), the Filament page as its title (`EventResource/EditEvent`, `SiteSettings`) and the same `page` event, whose `module` is the module owning the page's class. Other panel pages are never named as a referrer.

**Audience.** `guest` (nobody signed in), `member`, `socio` (association member, through `AssociationMembershipServiceInterface`) or `staff` (`admin.access`). A failing check counts as `member`.

**Pseudonym.** Each browser session gets a random seed, kept in the session (never in a table and never in a cookie of its own); the pseudonym is an HMAC of the seed and the day in the display zone, with a key derived from `APP_KEY` for this use alone, cut to 32 hexadecimal characters. The browser hands it to Umami with `umami.identify()` (Umami's distinct id). Signing in keeps the seed, so the day's journey goes on; signing out empties the session and with it the seed; the next day gives another pseudonym. Dashboards can follow one browser within a day, never across days or back to a person.

**Never measured.**

- Private messages (`/mensajes*`), account settings (`/perfil*`), notices (`/avisos*`), signing in with a code, email verification, password resets, mail links (unsubscribe and mute links name the account), the personal calendar feed, `/broadcasting/auth`, `/sw.js`, `/manifest.webmanifest`, `/up`. The list lives on the server (`AnalyticsExclusions`: route names and paths), which also hands it to the browser, whose tracker checks it again.
- Error answers: they are not Inertia pages, and the maintenance page (503) is marked as excluded.
- Anything while impersonating, in either mode.
- Anything from a browser that asks not to be tracked: `DNT: 1` or `Sec-GPC: 1` on the server, `navigator.doNotTrack` or `navigator.globalPrivacyControl` in the browser.
- Performance and error reports of Umami's tracker (`data-performance`, `data-errors` stay off).

The tracker only sends from the host of `APP_URL` (`data-domains`): a copy of the site under another address sends nothing.

`data-before-send` is the last barrier in both places: only visits, events and identify calls of a page being measured leave, always with that page's clean address, referrer and title, and event data flat and short (at most 20 keys of texts cut to 100 characters, numbers and booleans).

## Heatmaps

Umami's heatmaps come from its session recorder (`recorder.js`, next to the tracker), which also stores replays of those visits. It loads only:

- on the pages listed in *Analítica* → **Páginas con mapa de calor** (`UMAMI_HEATMAP_PATHS` until the page saves its own list, even an empty one): `/eventos` for that page, `/eventos/*` for every page below it, never a page that is never measured;
- when the page was reached without query or fragment, since the recorder keeps the whole address.

The recorder cannot be unloaded, so leaving a page that loaded it always loads the next page in full: links, Back and Forward and forms that land on another page (a form answered by the same page stays). It is not loaded again on the next page unless that page has a heatmap too.

How many visits are recorded and how much of each page is hidden is set in Umami, per website (recorder on, heatmaps, sample rates, mask level): leave the mask at `strict`, which hides every text and form field. The recorder needs nothing more from the security policy than the tracker (no worker, no `blob:`).

Keep the list short and public: the home page, the list of events, an event page, the forum's home.

## Security policy

While analytics is on, the site's `script-src` gets the script's origin and `connect-src` the API's (`UMAMI_HOST_URL`'s, or the script's). The panel's policy gets them only while the panel is measured. Off, incomplete or unreadable, neither changes.

## Modules

Modules record a use from the browser with `trackUsage(name, data)` (`@/utils/analytics`, public API): a name of `[A-Za-z0-9_.:-]`, up to 50 characters, and flat data of short texts, numbers and booleans, never anything somebody wrote. The page's `module`, `page` and `audience` go with it. It does nothing while the page is not measured.

Code that will send events from the server reads who a request is with `AnalyticsVisitorInterface::current($request)` (`App\Application\Analytics\Services`): null when nothing about the request may be measured (off, «do not track», impersonating), otherwise an `AnalyticsVisitorDTO` with the pseudonym and the audience, plain values a job can carry.

## Changing Umami instance

Nothing in the code names a host: moving to another instance, self-hosted or in the cloud, is changing the variables and restarting. Create the websites there and use their ids. History moves with Umami's own export and import. Features an instance lacks degrade without breaking anything: without the recorder no heatmap, and a tracker that cannot load sends nothing.

## Privacy policy

Say it in the privacy policy (*Sitio web → Páginas legales*). An example to adapt:

> Para saber qué partes de la web se usan, medimos las visitas con Umami, una herramienta de estadísticas sin cookies alojada por [quien la aloje]. No guardamos tu nombre, tu email ni nada que escribas. Para enlazar las páginas que visitas en un mismo día usamos un seudónimo que cambia cada día y no permite saber quién eres. En algunas páginas públicas se registra dónde se pulsa y hasta dónde se baja, con todos los textos y formularios ocultos. No medimos los mensajes privados, los ajustes de tu cuenta ni tus avisos, y si tu navegador pide «No rastrear» (Do Not Track o Global Privacy Control), no medimos nada.
