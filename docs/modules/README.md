# Module development guide

This guide covers how to create and develop modules for GuildForge using the Module SDK. Releasing a module is covered in [CI/CD for module distribution](../module-ci-cd.md).

Commands run in the development containers: `php artisan` and PHPUnit in `guildforge_app`, npm in `guildforge_node`. Both work in `src/`, so paths such as `modules/my-module` are relative to it (`src/modules/my-module` on the host).

## Table of contents

1. [Getting started](#getting-started)
2. [Module structure](#module-structure)
3. [Scaffolding commands](#scaffolding-commands)
4. [Service provider](#service-provider)
5. [Permissions & navigation](#permissions--navigation)
6. [Module settings](#module-settings)
   - [Panel code for core 3 (Filament 5)](#panel-code-for-core-3-filament-5)
7. [Filament integration](#filament-integration)
8. [Public pages and frontend translations](#public-pages-and-frontend-translations)
9. [Slot registration](#slot-registration)
10. [SEO of public pages](#seo-of-public-pages)
11. [Building module assets](#building-module-assets)
12. [Tailwind CSS in modules](#tailwind-css-in-modules)
13. [Module installation](#module-installation)
14. [Testing modules](#testing-modules)
15. [Best practices](#best-practices)
16. [Legal notices in emails](#legal-notices-in-emails)
17. [Extending core functionality](#extending-core-functionality)
18. [Domain events and listeners](#domain-events-and-listeners)
19. [State machine pattern](#state-machine-pattern)
20. [Releasing a module](#releasing-a-module)
21. [Quick reference](#quick-reference)

Knowledge base guides for a module's features are covered in [Writing knowledge guides](./knowledge-guides.md).

Making a module's records searchable from the site search is covered in [Search sources](./search-sources.md).

Telling the panel media library which stored files a module's records use, so unused ones can be found and deleted safely, is covered in [Media sources](./media-sources.md).

Uploading the images of a module's rich editors to the media storage, moving the ones stored on the local disk before and reading the URLs in its texts is covered in [Editor images](./editor-images.md).

Letting other modules announce a module's records elsewhere (a forum, a channel) and follow their changes is covered in [Publication sources](./publications.md).

Letting other modules link their data to a module's records (drafts and panel-only records included, as each viewer may see them), and linking to records of other parts of the site without depending on them, is covered in [Linkable records](./linkable-records.md).

Adding requests to the events people propose from the web («¿Quieres inscripciones?»), which become the module's configuration when the proposal is approved, is covered in [Event proposal requests](./proposal-requests.md).

Adding optional checkboxes to the registration form («Quiero recibir el boletín»), always unticked, and hearing what the person chose once the account exists is covered in [Registration fields](./registration-fields.md).

What the safety net of an administrator viewing the site as another account already covers, when a module must refuse an external call, and how its panel pages and frontend behave meanwhile is covered in [Impersonation](./impersonation.md).

Putting a module's entries in the public calendar and in each person's personal calendar is covered in [Calendar sources, the public feed and the personal calendar](./calendar.md), which also shows how to offer the public calendar subscription (`PublicCalendarFeedInterface`).

Drawing QR codes (SVG or PNG) for pages of the site is covered in [QR codes](./qr-codes.md).

Keeping files only some people may read (minutes, accounts, receipts) in Cloudinary as private resources, checked by their bytes and handed over by the site itself (images cleaned of their metadata and set upright first, core ≥ the release with #1025), is covered in [Private files](./private-files.md): `PrivateFileStoreInterface` and `PrivateFileResponder`; never the Cloudinary SDK.

Reading uploaded `.csv` and `.xlsx` files into rows of text (for imports) and writing `.xlsx` templates to download is covered in [Spreadsheets](./spreadsheets.md): `SpreadsheetReaderInterface` with the module's limits, `SpreadsheetWriterInterface` for the template; never openspout or league/csv directly.

Letting the pages frame players of other services (a video, a post) is covered in [Content Security Policy](./content-security-policy.md): register the exact https origins for `frame-src`; without any, it stays `'self'`.

Opening the phone's camera on one page (a barcode scanner) is covered in [Camera](./camera.md): declare `AllowCameraOnThisPage` (alias `camera`) on that page alone; every other page keeps `camera=()`.

Running a script of the module on some panel pages (that scanner, a live preview) is covered in [Panel scripts](./panel-scripts.md): put it under `resources/js/panel/` and list it with its pages in `registerPanelScripts()`; it bundles what it needs, since the panel has no import map.

Mirroring accounts and roles in another system is covered in [Account and role events](./account-events.md): the domain events the core dispatches when an account is anonymized, deactivated or restored, and when roles or role permissions change.

Letting people choose which of the module's mail they receive is covered in [Mail categories](./mail-categories.md): declare the categories, mark each notification and notify the account with `$user->notify()`.

Letting the association change the content of the module's mail (subject, its own text instead of the general lines, sign-off, buttons) is covered in [Editable mails](./editable-mails.md): implement `EditableMailInterface`, return it from `registerEditableMails()` and build the mail with `EditableMailMessage`. Values people wrote in its fixed lines (names, titles, reasons) go through `LiteralMailLine` ([Values written by people in the fixed lines](./editable-mails.md#values-written-by-people-in-the-fixed-lines)).

A field «Información para los inscritos» on each record (an event, a game table, a tournament) that goes with the record's mails and shows on its page to the people registered is covered in [Information for participants](./participant-information.md): validate it with `ParticipantInformationLength`, add it to the mail with `ParticipantInformationMail::addTo()` and draw it with the public component `@/components/records/ParticipantInformation.vue`.

Showing notices in the notification centre (the bell in the header) is covered in [Site notifications](./site-notifications.md): mark a mail category with `site: true`, implement `HasSiteNotification` and add the `site` channel to `via()`.

Private messages belong to the core: modules never keep conversations of their own and never read the `messaging_*` tables. What the core guarantees, and the contracts that let a module open a conversation about its own things, are in [Private messaging](./messaging.md).

Telling open pages at once that something changed (a new post, a like) is covered in [Real time](./realtime.md): offer private channels with `registerRealtimeChannels()`, publish ids and numbers with `RealtimePublisherInterface`, and listen with `useRealtimeChannel`, keeping the page's polling for when it is not live.

Saying what was really used, from the server or the browser (a thread created, a filter applied), is covered in [Usage events](./usage-events.md): declare each event with `registerUsageEvents()`, record it with `UsagePublisherInterface::record()` or `trackUsage()`, and check the declarations with `InteractsWithUsageEvents`; the panel's resources and pages are counted without any work.

Offering blocks the administration places in the footer or inside a popup (a subscription form, a button) is covered in [Site blocks](./site-blocks.md): implement `SiteBlockInterface` with flat settings fields, return it from `registerSiteBlocks()` and draw it with a Vue component; whoever owns a placement resolves the stored blocks with `SiteBlockRendererInterface` and draws them with `SiteBlock.vue`.

Adding sections and counters to the members' public profiles (`/miembros/<handle>`) is covered in [Profile sections](./profile-sections.md): implement `ProfileSectionInterface` (a list or summary drawn with a Vue component) or `ProfileStatInterface` (a number), return them from `registerProfileSections()` and `registerProfileStats()`, and decide what the person viewing may see with the module's own access service. Featured badges (up to three under the name, on the card and next to authors) come from a `ProfileBadgeSourceInterface` returned by `registerProfileBadgeSources()`; a module that shows authors draws them with one `ProfileBadgesInterface::forAuthors()` call per page and `ProfileBadges.vue` (see [Badges](./profile-sections.md#badges)). A module that lists people (a leaderboard, the participants of something) asks which of them the viewer may see, with their address, public name and avatar, through one `VisibleProfilesInterface::among()` call, or `VisibleProfilesOrFailInterface::amongOrFail()` when it must tell a failure from an empty or incomplete list (see [Visible profiles](./profile-sections.md#visible-profiles)).

Telling other modules who took part in the module's things and how (who played or ran a table, who won a tournament), for the achievements module or any other consumer, is covered in [Activity sources](./activity-sources.md): implement `ActivitySourceInterface`, return it from `registerActivitySources()`, report only what any signed-in member can know exists, and call `ActivityPublisherInterface::recorded()` whenever a subject's facts may have changed.

What the module keeps about people (accounts, guests by their email) is declared, exported and erased through [Personal data sources](./personal-data.md): implement `PersonalDataSourceInterface`, return it from `registerPersonalDataSources()` and test it with `PersonalDataSourceTestCase`. Every module that keeps personal data offers one; while one cannot be built, exports and anonymizations fail as a whole.

Offering the payments the module received (membership fees, paid registrations) to other modules, for the treasury module or any other consumer, is covered in [Payment sources](./payment-sources.md): implement `PaymentSourceInterface`, return it from `registerPaymentSources()`, never say who paid outside `describe()`, and announce every payment recorded, changed or withdrawn through `PaymentPublisherInterface`. Consumers read them through `PaymentReaderInterface`, which tells «no such payment» apart from a failure.

Telling the core who took part in an event through the module (its registrations, the players and directors of the event's tables), for the event's surveys and any other consumer, is covered in [Event participants](./event-participants.md): implement `EventParticipantSourceInterface`, return it from `registerEventParticipantSources()`, and read everybody through `EventParticipantsInterface`, which fails closed.

Telling which activities the association held through the module in a period (games, campaign sessions, tournaments), with their place, price, access and how many people attended, for the yearly activity report and any other summary, is covered in [Period activities](./period-activities.md): implement `PeriodActivitySourceInterface`, return it from `registerPeriodActivitySources()`, and read them all through `PeriodActivitiesInterface`, which fails closed per source. Only totals may be shown or stored from it, never account ids.

Telling how much there was of what the module keeps in a period (surveys answered, forum posts, bookings of the venue), only as figures and counting also what not everybody may see, for the internal life in the yearly activity report, is covered in [Period totals](./period-totals.md): implement `PeriodTotalsSourceInterface`, return it from `registerPeriodTotalsSources()`, and read them all through `PeriodTotalsInterface`, which fails closed per source. A figure never carries an id, a name, a title or a date.

Telling whether something the module announced (a survey, a forum discussion) can still be announced, so that nothing closed, hidden or deleted meanwhile goes out to external channels, is covered in [Announced content](./announced-content.md): implement `AnnouncedContentSourceInterface`, return it from `registerAnnouncedContentSources()` and put its type in the event. Whoever sends announcements asks `AnnouncedContentInterface` right before each send, which fails closed.

Offering the association's fees in force (name, amount, period and member type) to other modules, for the transparency portal or any other consumer, is covered in [Fee schedule](./fee-schedule.md): implement `FeeScheduleProviderInterface`, return it from `registerFeeScheduleProvider()` (one module at most: with two, neither counts), and read the fees through `FeeScheduleInterface`, which fails closed (only `Read` is an answer).

Offering the grants the association has been awarded (who gives them, what for, and how much was awarded, received and returned) to other modules, for the transparency portal or any other consumer, is covered in [Received grants](./received-grants.md): implement `ReceivedGrantsProviderInterface`, return it from `registerReceivedGrantsProvider()` (one module at most: with two, neither counts), and read them through `ReceivedGrantsInterface`, which fails closed (only `Read` is an answer). Nothing of them is published until a person decides it, since their texts may name people.

Anonymizing or deleting personal data after some time (guests' data, former members' records) is covered in [Retention policy](./retention-policy.md): read each period through `RetentionPolicyInterface` when the job runs, keep the data when it answers `null` (switched off on purpose) and erase nothing when it throws `RetentionPolicyUnavailableException`; never hard-code a period or fall back to a default.

Offering accounts that are not people and act for the site (the publisher of a forum), asking for their id, showing them as authors and turning an old system account into one is covered in [Bots](./bots.md): implement `BotInterface`, return it from `registerBots()`, ask `BotsInterface::id()` (outside a transaction when you can), add `withBots()` where you resolve author names and never call `withoutGlobalScopes()` without arguments on `UserModel`.

---

## Getting started

### Creating a new module

Use `module:make` to create a module with the standard directory structure:

```bash
docker exec guildforge_app php artisan module:make my-module --display-name="Mi módulo" --description="Gestión de partidas" --author="GuildForge" --repository=owner/guildforge-my-module --core=^3.28
```

The name must be kebab-case, must not exist yet under `modules/` and must not be a reserved name (`core`, `app`, `admin`, `system`, `modules`, `api`, `web`, `auth`, `user`, `filament`, `laravel`, `vendor`, `public`, `storage`). `--display-name` is the name shown in the panel, in Spanish (default: the name in sentence case); `--repository` (`owner/repo`) is where the updater looks for releases; `--core` is the core version the module requires (`^major.minor` or `^major.minor.patch`; default: the minor of the checkout you generate from, see [Module manifest](#module-manifest-modulejson)).

When the module's repository already exists (created on GitHub with its README, issue templates and roadmap workflow) and is cloned into `modules/my-module`, add `--into-existing`: the command fills the folder, never overwrites a file that is there and lists the ones it kept. A folder that already holds a `module.json` is refused.

The generators (`module:make` and every `module:make-*`) only write files, so they run without a database, for instance outside the containers.

The command creates `modules/my-module/` with:
- `module.json`, the service provider and `config/module.php`
- `routes/web.php` and `routes/api.php`
- `lang/es/messages.php` and `resources/js/locales/{es,en}.ts`
- `vite.config.ts` and `vitest.config.ts` (three lines each, on the core's `defineModuleConfig` and `defineModuleTestConfig`), `tsconfig.json` and `resources/css/module.css`, the same build setup the shipped modules use; no `package.json`, since modules build and test with the core's toolchain (see [Build configuration](#build-configuration))
- `phpunit.xml`, `.gitignore`, `.github/workflows/release.yml` and `.github/workflows/tests.yml` (PHPUnit and the quality checks on every pull request, see [module CI/CD](../module-ci-cd.md#pull-request-checks))
- `README.md` with the requirements, installation, tests, quality checks and releases
- `tests/Unit/PermissionSuggestionsTest.php`, which fails if a permission is suggested to the `editor` role (see [Registering permissions](#registering-permissions))
- `tests/js/setup.ts`, `tests/js/support/page.ts` and `resources/js/locales/index.ts`, so a Vitest spec can mount the module's pages (see [Running module tests](#running-module-tests))
- the directory structure for all layers

It ends by printing the next steps. Every `module:make-*` generator does the same: it lists what is left to wire by hand (bindings, routes, policies, widgets…).

### Discovering and enabling

After creating a module, discover and enable it:

```bash
# Register the module in the database
docker exec guildforge_app php artisan module:discover

# Enable it (runs its migrations and seeders the first time it is enabled)
docker exec guildforge_app php artisan module:enable my-module

# Run new migrations of an enabled module
docker exec guildforge_app php artisan module:migrate my-module

# Run the seeders that have not run yet
docker exec guildforge_app php artisan module:seed my-module
```

Enabling checks the module's requirements first (see [Module manifest](#module-manifest-modulejson)): an incompatible module cannot be enabled.

Enabling a module with Vue components also queues the build of its assets. A module installed from a release ZIP brings them already built, so nothing is built. The application and queue containers have no Node: in development, a module cloned or generated without a build is not built there. The log gets a warning, `module:enable` prints the command, and you build it in the Node container:

```bash
docker exec guildforge_node npm run build:module -- my-module
```

### Listing modules

```bash
docker exec guildforge_app php artisan module:list
```

---

## Module structure

> **Note:** Modules live in `base_path('modules')`, which `MODULES_PATH` can override (`config/modules.php`). In the Docker setup that is `src/modules/` on the host. Each module is its own Git repository.

Entries marked `*` are created by `module:make`; the rest come from the generators, the build or by hand.

```
modules/my-module/
├── module.json              * Module manifest
├── README.md                * Requirements, installation, tests, releases
├── vite.config.ts           * Build configuration (the core's defineModuleConfig)
├── vitest.config.ts         * Vitest configuration (the core's defineModuleTestConfig) for tests/js
├── package.json               Only for runtime libraries the core does not bring (dependencies only)
├── package-lock.json          With package.json, from the Node container's npm; commit it
├── tsconfig.json            * TypeScript configuration
├── phpunit.xml              * Test configuration
├── .gitignore               * Ignores node_modules, public/build, PHPUnit caches
├── .github/workflows/
│   └── release.yml          * Release workflow
├── config/
│   ├── module.php           * Module configuration
│   └── settings.php           Default values of the panel settings (optional)
├── database/
│   ├── migrations/          * Migrations
│   └── seeders/               Seeders (by hand)
├── lang/
│   └── es/
│       ├── messages.php     * PHP translations
│       ├── filament.php       Written by the Filament generators
│       └── emails.php         Written by module:make-notification
├── public/build/              Compiled assets (release build only, ignored by Git)
├── resources/
│   ├── css/module.css       * Tailwind utilities for the module's components
│   ├── js/
│   │   ├── locales/         * es.ts, en.ts (frontend translations)
│   │   ├── pages/           * Inertia pages (pages/MyModule/*.vue)
│   │   ├── components/      * Vue components (slots)
│   │   └── types/           * TypeScript types
│   └── views/               * Blade views
├── routes/
│   ├── web.php              *
│   └── api.php              *
├── src/
│   ├── MyModuleServiceProvider.php   *
│   ├── Domain/              * Entities/, ValueObjects/, Repositories/ (+ Enums/, Events/)
│   ├── Application/         * DTOs/, Services/
│   ├── Infrastructure/      * Listeners/, Persistence/Eloquent/{Models,Repositories}/, Services/
│   ├── Notifications/       *
│   ├── Http/                * Controllers/ (+ Api/), Requests/
│   ├── Filament/            * Resources/ (+ RelationManagers/, Widgets/, Pages/)
│   └── Policies/            *
└── tests/
    ├── Unit/                * (with PermissionSuggestionsTest.php)
    ├── Integration/         *
    ├── Feature/             *
    └── js/                  * setup.ts, support/page.ts and the Vitest specs
```

### Module manifest (module.json)

```json
{
    "name": "my-module",
    "displayName": "Mi módulo",
    "version": "1.0.0",
    "repository": "owner/guildforge-my-module",
    "namespace": "Modules\\MyModule",
    "provider": "MyModuleServiceProvider",
    "description": "Gestión de partidas",
    "author": "GuildForge",
    "requires": {
        "core": "^3.6",
        "php": ">=8.5",
        "laravel": ">=13.0",
        "filament": "^5.0",
        "modules": ["another-module:^1.0"],
        "extensions": ["json"]
    },
    "dependencies": ["another-module"],
    "storesUtc": true
}
```

- `name`, `version`, `namespace` and `provider` are required. `name` is the directory name. `namespace` must be `Modules\<StudlyName>` and `provider` `<StudlyName>ServiceProvider`: the panel and the autoloader derive both from the directory name.
- `displayName` is the name shown in the panel.
- `version` is the released version. `module:make` writes `0.0.0`: nothing is published yet, and the first release raises it (see [Releasing a module](#releasing-a-module)).
- `repository` (`owner/repo`) is where updates come from; `module:discover` copies it to the module's record. A module installed without it needs `php artisan module:set-source <name> <owner/repo>` once.
- `requires.modules` and `requires.extensions`, when present, must be lists of strings.
- `storesUtc` (boolean, default `false`) declares that the module stores instants correctly when the core stores UTC (see [Dates and timezones](#dates-and-timezones)). Once the site stores UTC, a module without it is incompatible and the panel lists the reason. `module:make` writes it.
- Other keys (some shipped modules carry a `provides` block) are ignored by the core.

`requires.core` is required: it is the range of GuildForge core versions the module supports, and sites refuse to load, enable, install or update a module whose requirements they do not meet. See [Compatibility requirements](../module-ci-cd.md#compatibility-requirements) for the syntax. The core version (`src/VERSION`) changes whenever the contract modules depend on changes: a minor version for compatible additions, a major one for breaking changes (core classes modules import, `BaseResource`, `ModuleServiceProvider`, or a major version of Filament, Livewire, Laravel or PHP). `module:make` writes the `^major.minor` of the checkout it runs in (`^3.6` on core 3.6.x), or the value of `--core`. The next steps say which one it used: a checkout behind the latest release gives an older minor than the contracts the module uses, so raise it to the core release that brought them, or lower it to the oldest core minor you tested against.

The core may also declare a minimum version for a module (`App\Domain\Modules\CoreModuleMinimumVersions`) when older releases of it would break on that core; releases below it are rejected the same way, pre-releases of the minimum included (`2.2.0-rc.1` is older than `2.2.0`). Extend core models from the module (`EventModel::resolveRelationUsing()` in the service provider), never by asking the core to reference module classes: the core must not import anything from `Modules\`.

### Dates and timezones

The core stores instants in the *storage zone* (`app.timezone`: `Europe/Madrid` or `UTC`, from the `storage_timezone` setting; `UTC` on fresh installs) and shows them in the *display zone* (`APP_DISPLAY_TIMEZONE`). A module must work with both:

- Module models that have instant columns use `App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone`: it converts any `DateTimeInterface` to the storage zone on write. `date` and `immutable_date` casts are calendar days and keep their day.
- Query bindings must be storage-zone instants (`TimezoneServiceInterface::toStorage()`).
- Inject `App\Application\Services\TimezoneServiceInterface` for everything else: `toDisplay()`, `fromDisplayWallTime()`, `toDisplayWallTime()`, `format()`, `today()`, `displayDayRange()` and `displayMonthRange()` for calendar days, and `iso()` to serialize an instant for the browser (always in the display zone). Never use `config('app.timezone')` to show or interpret a date.
- Filament pickers, columns and entries already use the display zone; frontend code reads it through `@/utils/datetime` (`VENUE_TIMEZONE`).
- Module CI stores in UTC (the default in `.env.example`). Tests extending `ModuleTestCase` can call `$this->useUtcStorage()` to pin UTC storage for a case whatever the environment says.

---

## Scaffolding commands

Every generator takes the module name and a class name, writes PHP that follows the module's namespace and kebab-case translation namespace (`my-module::`), merges the translation keys it uses into `lang/es/messages.php`, `filament.php` or `emails.php` (existing keys are kept) and prints the steps left. Labels derived from class names may stay in English: translate them in `lang/es`.

### Domain layer

```bash
# Entity, <Name>Id value object, repository interface, Eloquent model and repository
# (--migration also writes the create_<table>_table migration)
docker exec guildforge_app php artisan module:make-entity my-module Game --migration
```

Files: `src/Domain/Entities/Game.php`, `src/Domain/ValueObjects/GameId.php`, `src/Domain/Repositories/GameRepositoryInterface.php`, `src/Infrastructure/Persistence/Eloquent/Models/GameModel.php` and `src/Infrastructure/Persistence/Eloquent/Repositories/EloquentGameRepository.php`. Bind the repository in the provider's `register()`.

### Application layer

```bash
# DTO (src/Application/DTOs/GameDTO.php)
docker exec guildforge_app php artisan module:make-dto my-module Game

# Response DTO
docker exec guildforge_app php artisan module:make-dto my-module Game --response

# Service (src/Infrastructure/Services/GameService.php); --interface adds
# src/Application/Services/GameServiceInterface.php and implements it
docker exec guildforge_app php artisan module:make-service my-module Game --interface
```

### HTTP layer

Controllers go to `src/Http/Controllers/` (`Api/` for `--api`) and render Inertia pages named `MyModule/<Page>` (see [Public pages](#public-pages-and-frontend-translations)). The command prints the route to add to `routes/web.php` or `routes/api.php`.

```bash
# Controller with an index() page
docker exec guildforge_app php artisan module:make-controller my-module Game

# Resource controller
docker exec guildforge_app php artisan module:make-controller my-module Game --resource

# API controller
docker exec guildforge_app php artisan module:make-controller my-module Game --api

# Invokable controller
docker exec guildforge_app php artisan module:make-controller my-module ShowDashboard --invokable

# Form request (src/Http/Requests/GameRequest.php)
docker exec guildforge_app php artisan module:make-request my-module Game
```

### Filament

```bash
# Resource with List, Create and Edit pages (src/Filament/Resources/), plus its policy
# (src/Policies/GamePolicy.php) and its keys in lang/es/filament.php
docker exec guildforge_app php artisan module:make-filament-resource my-module Game

# RelationManager for a core resource (src/Filament/RelationManagers/)
docker exec guildforge_app php artisan module:make-relation-manager my-module Registrations --resource=Event

# Dashboard widget (src/Filament/Widgets/RegistrationStatsWidget.php)
docker exec guildforge_app php artisan module:make-widget my-module RegistrationStats
```

A generated policy stays inactive until `registerPolicies()` lists it, and a widget until `registerFilamentWidgets()` does (see [Filament integration](#filament-integration)).

### Domain events, enums and notifications

```bash
# Enum (src/Domain/Enums/)
docker exec guildforge_app php artisan module:make-enum my-module RegistrationStatus

# Domain event (src/Domain/Events/)
docker exec guildforge_app php artisan module:make-event my-module RegistrationCreated

# Event listener, synchronous by default (src/Infrastructure/Listeners/)
docker exec guildforge_app php artisan module:make-listener my-module SendRegistrationConfirmation --event=RegistrationCreated

# Queued (async) event listener
docker exec guildforge_app php artisan module:make-listener my-module ProcessHeavyTask --event=RegistrationCreated --queued

# Queued notification (src/Notifications/, ShouldQueue) and its keys in lang/es/emails.php;
# one whose links carry a secret also implements ShouldBeEncrypted
docker exec guildforge_app php artisan module:make-notification my-module RegistrationConfirmation
```

### Frontend

```bash
# Page (resources/js/pages/MyModule/GameList.vue) and its types (resources/js/types/GameList.ts)
docker exec guildforge_app php artisan module:make-vue-page my-module GameList

# Component (resources/js/components/GameCard.vue)
docker exec guildforge_app php artisan module:make-vue-component my-module GameCard
```

### Database

```bash
# Migration that creates a table
docker exec guildforge_app php artisan module:make-migration my-module create_games_table --create=my_module_games

# Migration that modifies a table
docker exec guildforge_app php artisan module:make-migration my-module add_slug_to_games_table --table=my_module_games
```

Module tables must start with the module name followed by `_`, with the hyphens either removed or replaced by underscores (`mymodule_` or `my_module_` for `my-module`). Before running a module's migrations and seeders, the core reads them and refuses:

- `Schema::create/table/drop/dropIfExists/rename` on a core table or on a table without the module's prefix, or with a table name held in a variable;
- `DB::statement()` with DDL on a core table, or with a query held in a variable;
- in seeders: any `Schema::` call, and `delete()`/`truncate()` (or raw `DELETE`/`TRUNCATE`) on a core table.

The same rules apply while the migrations run. Never add foreign keys from module tables to core tables: reference core rows by their UUID.

### Seeders

Create seeders by hand in `database/seeders/`. The core runs the `*Seeder.php` files there, in the namespace `<module namespace>\Database\Seeders`:

```php
<?php

declare(strict_types=1);

namespace Modules\MyModule\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Modules\MyModule\Infrastructure\Persistence\Eloquent\Models\CategoryModel;

final class CategoriesSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['name' => 'Estrategia', 'slug' => 'estrategia'],
            ['name' => 'Rol', 'slug' => 'rol'],
        ];

        foreach ($categories as $category) {
            CategoryModel::query()->updateOrCreate(
                ['slug' => $category['slug']],
                array_merge($category, ['id' => Str::uuid()->toString()]),
            );
        }
    }
}
```

The first `module:enable` runs the migrations and then the seeders. After that, `module:seed` (or `module:enable --seed`) only runs the seeders that have not run yet; an update runs the seeders it adds.

```bash
docker exec guildforge_app php artisan module:seed my-module
```

### Testing

```bash
# Entity unit test, the default (tests/Unit/Domain/Entities/GameTest.php)
docker exec guildforge_app php artisan module:make-test my-module Game --unit

# DTO unit test (tests/Unit/Application/DTOs/)
docker exec guildforge_app php artisan module:make-test my-module Game --dto

# Feature test for a controller made without --resource or --invokable (tests/Feature/Http/Controllers/)
docker exec guildforge_app php artisan module:make-test my-module Game --feature

# Filament resource test (tests/Feature/Filament/)
docker exec guildforge_app php artisan module:make-test my-module Game --filament
```

See [Testing modules](#testing-modules) to run them.

---

## Service provider

The service provider is the entry point of the module. It extends `App\Modules\ModuleServiceProvider`:

```php
<?php

declare(strict_types=1);

namespace Modules\MyModule;

use App\Application\Modules\DTOs\PermissionDTO;
use App\Modules\ModuleServiceProvider;
use Modules\MyModule\Domain\Repositories\GameRepositoryInterface;
use Modules\MyModule\Infrastructure\Persistence\Eloquent\Models\GameModel;
use Modules\MyModule\Infrastructure\Persistence\Eloquent\Repositories\EloquentGameRepository;
use Modules\MyModule\Policies\GamePolicy;

final class MyModuleServiceProvider extends ModuleServiceProvider
{
    public function moduleName(): string
    {
        return 'my-module';
    }

    public function register(): void
    {
        parent::register();

        $this->app->bind(GameRepositoryInterface::class, EloquentGameRepository::class);
    }

    public function boot(): void
    {
        parent::boot();

        // Livewire components, Filament extensions, event listeners…
    }

    public function registerPolicies(): array
    {
        return [
            GameModel::class => GamePolicy::class,
        ];
    }

    public function registerPermissions(): array
    {
        return [
            new PermissionDTO(
                name: 'games.view_any',
                label: __('my-module::messages.permissions.games.view_any'),
                group: __('my-module::messages.title'),
                module: 'my-module',
            ),
            // games.view, games.create, games.update, games.delete…
        ];
    }
}
```

`moduleName()` is the only abstract method: it returns the kebab-case name, which sets the module path, the translation and view namespaces (`my-module::`) and the settings key.

`parent::register()`:
- loads `config/module.php` into `config('modules.my-module')`, also when the configuration is cached. Do not call `mergeConfigFrom()`: it does nothing under `config:cache`, so the values would be missing in production;
- publishes the module settings into `config('modules.settings.my-module')` (see [Module settings](#module-settings)).

`parent::boot()`:
- loads `routes/web.php` with the `web` middleware and `routes/api.php` with the `api` middleware under the `/api` prefix;
- registers `resources/views` and `lang` under the `my-module` namespace;
- registers `database/migrations`;
- registers the policies returned by `registerPolicies()`.

Register dynamic relationships on core models in `register()`, not `boot()` (see [Extending core functionality](#extending-core-functionality)).

The other hooks are read by the core when the module loads: `registerPermissions()`, `registerSlots()`, `registerPagePrefixes()`, `registerRoutes()`, `registerCalendarSources()`, `registerCalendarAttendanceSources()`, `registerSearchSources()`, `registerSurveySubjectSources()`, `registerActivitySources()`, `registerPeriodActivitySources()`, `registerPeriodTotalsSources()`, `registerAnnouncedContentSources()`, `registerMailSubjectTitleSources()`, `registerNamedPeopleSources()`, `registerPaymentSources()`, `registerConversationContexts()`, `registerConversationParties()`, `registerPublicationSources()`, `registerLinkableRecordSources()`, `registerKnowledgeCapabilities()`, `registerMailCategories()`, `registerEditableMails()` and `registerNavigation()`. The panel reads `registerFilamentPages()`, `registerFilamentWidgets()`, `getSettingsPage()` and `getSettingsSchema()`. The full list is in the [quick reference](#serviceprovider-methods).

`onEnable()` and `onDisable()` are declared on the base class, but the core never calls them: set up data in migrations and seeders, which run when the module is first enabled.

---

## Permissions & navigation

### Registering permissions

`registerPermissions()` returns `PermissionDTO`s. Each one is stored with the key `<module>:<name>`, and `name` is `<resource>.<action>`:

```php
public function registerPermissions(): array
{
    return [
        new PermissionDTO(
            name: 'games.view_any',                                   // key: my-module:games.view_any
            label: __('my-module::messages.permissions.games.view_any'),
            group: __('my-module::messages.title'),
            description: null,
            module: 'my-module',
            roles: ['organizacion-de-partidas'],               // suggested, never granted
        ),
    ];
}
```

- Policies check the full key: `$this->authorize($user, 'my-module:games.view_any')` with the `AuthorizesWithPermissions` trait. The policies made by `module:make-filament-resource` check `<module>:<plural>.view_any|view|create|update|delete`; declare those five names.
- Admins pass every check. Other roles need the permission, granted from the role editor in the panel. `roles` lists the roles the module suggests it for: from core 3.16 the role editor marks it *Sugerido para este rol* on those roles, but nobody gets it until an admin ticks it. Never suggest one to `editor`: since core 3.26 it is the core's content role, and module permissions go to the roles each association creates. The `PermissionSuggestionsTest` that `module:make` writes checks it.
- The name must be `<resource>.<action>`, with lowercase letters, digits, `-` and `_` (`settings.manage`, never `manage`). From the core release with #402 the core checks it as the module loads: locally and in tests (the module's CI included) a malformed name throws `InvalidPermissionKeyException`, naming the module and the key; in production that permission is skipped with a warning in the log, and the rest of the module and the other modules load and sync as usual.
- **Admin-only permissions** (core ≥ the release with #434): `adminOnly: true` reserves a permission for the `admin` role, for what runs code on the server or could take the site down. The core reserves `modules.manage` and `updates.apply` this way. No other role can hold one, not even when an admin edits it: the role editor shows it disabled («Solo para la administración»), `RoleServiceInterface` throws `RoleProtectedException`, `RolePermissionGrantsInterface` skips it with a warning, and a copy stored in another role gives nothing (`AuthorizationServiceInterface::getPermissions()` drops it). Ask `App\Application\Authorization\Services\AdminOnlyPermissionRule` whether a key is reserved. Mark one only when you really mean it: nobody but an admin can then do that task.
- `php artisan permissions:sync` stores the definitions in the database (the production container runs it on every start). From the core release with #184 the core also syncs them when the module is enabled or updated, so a new permission shows up in the role editor right away.

### Registered users and association members

From core 3.8, two roles cover the usual audiences (see [Base role and association member role](../architecture.md#base-role-and-association-member-role)):

- **`member`** is held by every account: the core gives it on registration, in the panel, in `make:admin-user` and in the seeders, and `users:assign-member-role` gives it to older accounts. Grant `member` the permissions any signed-in user needs. Never assign or remove `member` from a module. From core 3.8.1 the core keeps it anyway: `AuthorizationServiceInterface::removeRole()` ignores `member`, `syncRoles()` keeps it for a user who holds it, and the role cannot be deleted or renamed in the panel.
- **The association member role** (`socio` by default) is chosen in the site settings. Ask the core whether a user is an association member, and never check a role name, a constant or a module setting of your own:

```php
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;

public function __construct(
    private readonly AssociationMembershipServiceInterface $associationMembership,
) {}

// false when the configured role is missing or invalid: nobody is an association member then
$isMember = $this->associationMembership->isAssociationMember($user);
```

`roleName()` returns the configured role name (for queries such as "users with the role") and `null` when the setting holds a role that cannot be used; handle `null` as "nobody".

**How many association members there are** (core ≥ the release with #1017): never count the role's holders yourself. Ask `AssociationMemberCountInterface::current()`, which answers the members register's figure when a module keeps one and the holders of the association member role otherwise, says which, answers «not configured» rather than a 0, and throws `AssociationMemberCountUnavailableException` when it cannot tell (hide the figure then). See [Association member count](./association-member-count.md).

**Who was an association member on a day, and how many joined and left in a period** (core ≥ the release with #1022): ask `AssociationMemberHistoryInterface`. `membersOn()` answers member, not a member or unknown for each account given, and `movement()` the members at the start, joined, left and at the close, by age when a register is kept. It says where the answer comes from and whether it is approximate, and throws `AssociationMemberHistoryUnavailableException` on a fault. Never show who: only totals. See [Association member history](./association-member-history.md).

**Granting permissions to roles from a migration.** Use `RolePermissionGrantsInterface` (core ≥ the release with #200) and never write `role_permission` yourself: the grant then leaves an entry in the role history (`role_updated` with the permissions added, plus who and from where) and invalidates the authorization cache, like a change made in the role editor. It only adds (nothing a role holds is taken away, and only the permissions it did not have are logged), creates a permission row that does not exist yet from its definition (the row may be missing when the migration runs: when the module is enabled for the first time, on a ZIP update, and on cores before the release with #184) and leaves an existing row as it is. When no role gets the grant, nothing is written.

```php
use App\Application\Authorization\DTOs\PermissionDefinitionDTO;
use App\Application\Authorization\Services\RolePermissionGrantsInterface;

$join = new PermissionDefinitionDTO(
    key: 'mymodule:games.join',
    label: $label,
    resource: 'games',
    action: 'join',
    module: 'mymodule',
);

// Every signed-in user: does nothing on a site without the role
app(RolePermissionGrantsInterface::class)->grantToRole('member', $join);

// A permission split in finer ones: every role holding the old one gets the new ones
app(RolePermissionGrantsInterface::class)->grantToRolesWith('mymodule:games.update', $host, $join);
```

`$label` is the permission's translated label with a literal fallback: a module migrated before it boots has no translations registered. Migrations run in file name order, core and module ones together: a migration granting to `member` goes after the core's `2026_10_14_100002_create_member_role` (core 3.8.0 creates the role there, so it exists once the core is migrated, also on a new install before the seeders run). Leave `down()` empty: roles may have been edited since. Migrations written before #200 (venue-bookings `cancel_own`, tournaments `report_results`/`manage_participants`) wrote the pivot directly and stay as they are, since they have already run.

**Email verification.** Module web routes load in the `web` group, so routes with the `auth` middleware get the core's required email verification (`EnsureEmailIsVerifiedWhenRequired`, see [Required email verification](../architecture.md#required-email-verification)): while the site requires it, accounts that must verify are redirected to `/verificar-email`, or get a `403` on JSON requests. Do not add Laravel's `verified` middleware: it ignores the site setting and the cutoff that exempts accounts created before 3.8.0.

Routes without `auth` are not checked. When such a route also works for guests but acts as the signed-in user when there is one (signing up or checking in, for example), add the `email.verified-if-required` alias: it applies the same rule when someone is signed in and does nothing for guests.

```php
// routes/web.php: guests can join too, so the route has no auth;
// a signed-in user joins as themselves, so the verification rule applies to them
Route::post('/partidas/{gameId}/apuntarse', [GameSignUpController::class, 'store'])
    ->middleware('email.verified-if-required')
    ->name('mymodule.games.join');
```

Elsewhere (a service, a policy, a Livewire component), `App\Application\Services\EmailVerificationPolicyInterface::mustVerify($user)` answers the same question.

A module that uses any of this declares `"core": "^3.8"` in `requires` (see [Module manifest](#module-manifest-modulejson)).

### Panel navigation

`registerNavigation()` returns `NavigationItemDTO`s that describe the module's entries in the admin panel sidebar (routes such as `filament.admin.resources.games.index`):

```php
public function registerNavigation(): array
{
    return [
        new NavigationItemDTO(
            label: __('my-module::messages.navigation.games'),
            route: 'filament.admin.resources.games.index',
            icon: 'heroicon-o-puzzle-piece',
            group: PanelNavigationGroup::Activities->getLabel(),
            sort: 1,
            permissions: ['my-module:games.view_any'],
            module: 'my-module',
        ),
    ];
}
```

The core keeps these items in `ModuleNavigationRegistryInterface` and never copies them into the public menu. The sidebar itself is built by Filament from the module's resources and pages (their navigation group, label, icon and sort) and the core's groups (see [Navigation groups](#navigation-groups)).

### Public menu links

Modules offer their public pages through `registerRoutes()`. Each `ModuleRouteDTO` appears in the page select of the menu editor (*Sitio web → Navegación*), where admins, or roles with the `menu_items.*` permissions, decide which pages go in the header or footer menu:

```php
use App\Application\Modules\DTOs\ModuleRouteDTO;

public function registerRoutes(): array
{
    return [
        new ModuleRouteDTO(
            routeName: 'my_module.games.index',
            label: __('my-module::messages.routes.games'),
            module: $this->moduleName(),
        ),
    ];
}
```

- While the module is not loaded (disabled or incompatible), links to its routes are left out of the public menu; they come back when it loads again.
- Menu items whose `module` column holds the module name are deactivated when it is disabled, reactivated when it is enabled and deleted when it is uninstalled. Enabling it again brings back only the items its disabling switched off (`menu_items.deactivated_with_module`): an item an admin had switched off, or switched on or off while the module was disabled, keeps what they chose (core#1042). Links created in the menu editor carry no module and are kept.
- A link whose route is no longer available is shown in the editor as *Página no disponible: …*, so it can be deactivated or pointed at another page.

#### Links seeded by a module

A module that wants a link in the menu from the start adds it from a seeder with `MenuItemRepositoryInterface::save()` (a `MenuItem` with `module` set to the module's name, so the rules above apply; see the achievements module's `AchievementsMenuLinkSeeder`). Its `visibility` (`MenuVisibility`) decides who sees it, the same in the header, the fixed footer and the links blocks of the configurable footer:

| Value | Who sees the link |
|---|---|
| `public` | Everybody |
| `authenticated` | Signed-in accounts |
| `guests` | Visitors without a session |
| `members` | Association members (core ≥ the release with #1016): signed in, no pending email verification when the site requires it (`EmailVerificationPolicyInterface::mustVerify()`) and `AssociationMembershipServiceInterface::isAssociationMember()`. Accounts created before the site started requiring verification need not verify. Nobody while the association role setting is unusable (`admin`, `editor` or `member`, or a role that does not exist). A check that fails hides these links alone and logs a warning, at most once an hour, with the account id and the exception class |
| `permission` | Signed-in accounts holding any of the item's `permissions` |

- Seed only values the core you require knows: require the core release that brings a value before seeding it. A stored value the running core does not know hides that link alone from everybody, with a warning at most once an hour, and the menu editor shows it as *Visibilidad desconocida* until somebody chooses a valid one; the stored value is kept meanwhile (core ≥ the release with #1035; an older core loses the whole menu). A top-level link with an unknown location gives no warning by itself, since the site only reads the menus it knows: it shows only in the editor's *Ubicación desconocida* tab. `MenuItem::visibility()`, `location()` and `target()` are then `null`. `MenuServiceInterface::userCanSeeItem()` called with a value it does not recognise answers `false` (core ≥ the release with #1016).
- Admins can change the visibility later in the menu editor, and the seeder never runs again, so the module must not rely on it.
- The visibility only hides the way in: the page behind the link checks access again with its own rule.

---

### Marking a menu link (badges)

A module can mark one of its menu links to ask for attention (unread discussions, pending requests) with `useMenuBadges()`, a public-API entry (`@/composables/useMenuBadges`):

```ts
import { clearMenuBadge, setMenuBadge, useMenuBadges } from '@/composables/useMenuBadges';

// Marks the link; the text is what screen readers read after its name
setMenuBadge('forum:forum.index', 'hay 3 temas sin leer');
clearMenuBadge('forum:forum.index');
```

- A link is named by its **key**, `<module>:<route>` (the `key` of each `MenuItem` the menu receives), never by its text or address: an admin can change those. Links with no module or no route (the admin's own) have no key and cannot be marked.
- The core draws a dot in the desktop and mobile menus, and in the button of a dropdown that holds the link; the text sits inside the link, hidden for sighted users. The state lives outside the pages, so it survives Inertia visits and the menu being drawn again.
- Announcing a change is the module's job: keep a visually hidden `role="status"` / `aria-live="polite"` region in a slot such as `after-header` (it must exist before its text changes) and never move the focus.
- Switch the badge off when the module's component unmounts, and never ask for anything without a signed-in user.

## Module settings

Modules can define settings that admins edit in the panel.

### Default values

`config/settings.php` holds the release defaults:

```php
// modules/my-module/config/settings.php
return [
    'api_key' => '',
    'max_items' => 10,
    'features' => [
        'feature_a' => true,
        'feature_b' => false,
    ],
];
```

Use plain values. The file is read on every boot, outside the configuration cache, and once the configuration is cached Laravel no longer loads `.env`, so `env()` there would only see variables of the process environment.

### Where saved settings live

The values saved from the panel are stored in the core's `settings` table under the key `module_settings:<name>` (for example `module_settings:my-module`), as JSON. `config/settings.php` is never written:

- `config('modules.settings.my-module')` holds the defaults with the saved values on top. Nested arrays whose keys are all strings are merged key by key; anything else (lists, arrays with numeric keys, scalars, `null`) replaces the default whole. Keys a new release adds to `config/settings.php` appear with their default value.
- Updates, image syncs and rollbacks replace the module directory but not the saved values, so settings survive them.
- Uninstalling the module with its data deleted removes the row; a plain uninstall keeps it, so a reinstall gets the settings back.
- Core 3.6.0 moved, once, the values that older cores had written into `config/settings.php` from the panel into the table.

### Where settings are edited (core ≥ the release with #666)

*Módulos* is for the module's lifecycle (install, enable, update, uninstall). Its settings live in *Sistema → Configuración*, on a page of the module guarded by a permission of the module:

```php
use Modules\MyModule\Filament\Pages\MyModuleSettings;

public function registerFilamentPages(): array
{
    return [MyModuleSettings::class];
}

public function getSettingsPage(): ?string
{
    return MyModuleSettings::class;
}
```

- `getSettingsPage()` returns the page class (`null` by default). The page is one of the module's own: it is listed in the same provider's `registerFilamentPages()` (a page of the core or of another module is refused), joins the cluster (`$cluster = SettingsCluster::class`) and takes a free sort slot (see *Navigation groups*). The «Configuración» button of the module's card opens it, and only shows to users the page's `canAccess()` lets in, so it never leads to a 403.
- Once a page is declared, the generic settings page (`/admin/modules/<name>/settings`) no longer edits the module and `getSettingsSchema()` is ignored even if it still returns fields. The generic page still requires `modules.configure` before anything else, so an old link redirects to the declared page only for users with that permission; anyone else gets its 403, as before.
- It fails closed (`App\Filament\Support\ModuleSettingsPages`): a declared page that does not exist, is not a Filament page, is not among the module's own pages, is not registered in the panel or is outside the cluster, or a provider or check that throws, gives no button, the generic page answers 404 and a warning (with its `reason`) goes to the log once per request. An access check (`canAccess()`) that throws only hides the button. The generic page never takes over.
- The generic page with `getSettingsSchema()` stays as a fallback for modules without a page of their own (third-party ones), behind `modules.configure`. That permission is not admin-only and is not the module's, so new modules do not rely on it.
- Moving from the schema to a page of your own keeps the saved values as long as the page reads and writes them with `ModuleManagerServiceInterface::getSettings()` / `updateSettings()` (the same `module_settings:<name>` row).

### Settings form schema (fallback)

For modules without a page of their own, override `getSettingsSchema()` in the provider. The core's generic module settings page renders it, reached from the «Configuración» button in *Sistema → Módulos* (permission `modules.configure`):

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

public function getSettingsSchema(): array
{
    return [
        Section::make(__('my-module::settings.api'))
            ->schema([
                TextInput::make('api_key')
                    ->label(__('my-module::settings.api_key'))
                    ->password()
                    ->required(),
                TextInput::make('max_items')
                    ->label(__('my-module::settings.max_items'))
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(100),
            ]),
        Section::make(__('my-module::settings.features'))
            ->schema([
                Toggle::make('features.feature_a')
                    ->label(__('my-module::settings.feature_a')),
                Toggle::make('features.feature_b')
                    ->label(__('my-module::settings.feature_b')),
            ]),
    ];
}
```

A module without a settings schema has no generic settings page.

### Panel code for core 3 (Filament 5)

Core 3.0 runs Filament 5 on Livewire 4. A module that adds panel code declares `"core": "^3.0"` and `"filament": "^5.0"` in `module.json`; releases for core 2 (`"filament": "^3.3"`) are rejected by sites on core 3, and the reverse.

- **Namespaces.** Forms and infolists are schemas: `form(Schema $schema): Schema` and `infolist(Schema $schema): Schema` with `Filament\Schemas\Schema`. Layout components (`Section`, `Grid`, `Fieldset`, `Tabs`, `Group`, `Wizard`) live in `Filament\Schemas\Components`, and `Get`/`Set` in `Filament\Schemas\Components\Utilities`. Every action (row, bulk, header, form) is a `Filament\Actions\*` class; tables use `->recordActions()` and `->toolbarActions()`. `Filament\Support\Enums\Width` replaces `MaxWidth`.
- **Resources** extend `App\Filament\Resources\BaseResource` and type their static properties as Filament 5 does: `protected static string|\BackedEnum|null $navigationIcon`, `protected static string|\UnitEnum|null $navigationGroup`. `php artisan module:make-filament-resource` (and `module:make-relation-manager` and `module:make-widget`) generate this shape.
- **Registering panel code.** The panel only looks at enabled, compatible modules. Resources are discovered from `src/Filament/Resources/*Resource.php`; pages come from `registerFilamentPages()` (declared on `ModuleServiceProvider`, returns page classes); widgets come from a `registerFilamentWidgets()` method on the module's provider (not declared on `ModuleServiceProvider`: the panel calls it only when it exists; `module:make` adds it). There is no `registerFilamentResources()`.
- **Settings.** `getSettingsSchema()` returns schema components (`Filament\Schemas\Components\*` for layout, `Filament\Forms\Components\*` for fields), rendered by the core's generic module settings page while the module declares no page of its own (`getSettingsPage()`). Enum-backed fields are stored as their value (`$enum->value`); inside the form, `$get()` returns the enum instance (compare with `=== MyEnum::Case`).
- **Settings pages of your own** (declared with `getSettingsPage()`, see *Where settings are edited*) that render the core's `filament.pages.simple-settings` view set `protected string $view` (no longer static) and define `form(Schema $schema): Schema` (state path `data`), `getFormActions(): array` and `save(): void`. The view renders `<form wire:submit="save">` with the form and `<x-filament::actions :actions="$this->getFormActions()" />`. Read the values with `ModuleManagerServiceInterface::getSettings()` and save them with `updateSettings()`, so they land in the same `module_settings:<name>` row as the generic page's.
- **Defaults kept from core 2.** The core sets them globally with `configureUsing()`, so the panel behaves as it did on core 2 and module code inherits them too: table filters apply on change (`deferFilters(false)`), page sizes `5, 10, 25, 50, all`; `Section`, `Grid` and `Fieldset` span the full width; `FileUpload`, `ImageColumn` and `ImageEntry` use public visibility. Override them per component when you need otherwise.
- **Every table has an order** (core#1282). Give each table a `->defaultSort()`: whatever it sorts by, the core also sorts by the record's key, so rows sharing a date or a status come once and only once when somebody turns the page. A table with no order at all comes out by its key, which for UUIDs means nothing to whoever reads it. Do not turn it off with `defaultKeySort(false)`: up to core 3.125 it was off everywhere, and pages could skip rows and repeat others.
- **Tables that fit.** Every list table, relation manager and table widget fits at 375, 768, 1024 and 1280 px with the sidebar open: more than one row action goes in a single `ActionGroup` (the ⋯ menu), secondary columns show with `->visibleFrom('sm'|'md'|'xl'|'2xl')` and the main text column wraps (`->wrap()`). A name, an address or a badge without spaces still sets the width of the table: pass `App\Filament\Support\NarrowTable::NAME`, `EMAIL` or `BADGES` to `->extraAttributes(['class' => …])` with the wrap, and `->wrapHeader()` where the heading is what does not fit. In a history, `NarrowTable::until('md', [label => value])` as the `description()` of the main column keeps who, what and when in sight until their columns show (core ≥ the release with #1238). The panel theme compiles those classes, so a module can use them. A table that hides columns adds `App\Filament\Actions\RowDetailsAction::make()` first in that menu, or `RowDetailsAction::makeIconButton()` when it has no other row action (core ≥ the release with #399): it opens a slide-over with every column of the row, drawn as the table draws it, and hides itself from the width where every column already shows. A row menu where it is the only action the person has hides with it (core ≥ the release with #1199), with nothing to do in the module; a menu that sets `extraDropdownAttributes()` passes `merge: true` so as not to lose it. Tables whose rows come from `->records()` (arrays, not models) are supported from core 3.41.1 (#403). Icon and colour columns are centred globally; centre short counters with `->alignCenter()`.
- **Never an empty last page.** Once the last row of a list's last page goes, the list goes to the last page with rows, whatever took it away (core ≥ the release with #1347). `App\Infrastructure\Filament\KeepTablesOnAPageWithRows` does it for every list page, relation manager and table widget, `->records()` included: the module does nothing. Simple pagination, the one Filament gives every table widget, does not say which page is the last: the rows are counted, only when a page comes empty, and a list whose rows do not come from a query goes to its first page. Cursor pages have no number and stay as they are.
- **No panel CSS.** The panel theme (`resources/css/filament/admin/theme.css`, built with Vite) only scans the core's `app/Filament` and `resources/views/filament`: module views and classes are not compiled into it, and modules cannot add a stylesheet to the panel. Style module panel code with Filament components and their props (`badge()`, `color()`, `icon()`, `->extraAttributes()` with existing classes), never with Tailwind classes of your own.
- **Rich text.** `RichEditor` is TipTap. HTML stored with the Trix editor (core 2) loses paragraphs and image captions on its first save: convert it in a migration of the release that moves to core 3, with `app(App\Application\Content\Services\TrixHtmlConverterInterface::class)->convert($html)` (idempotent: converted HTML comes back unchanged). Write the rows with `DB::table()` so `updated_at` and model events stay untouched, and keep a copy of the originals if you want to be able to restore them: the core's conversion (`content:convert-trix`) only covers core tables.
- **Livewire 4.** Its endpoints live under `/livewire-{hash}/`, with a hash that differs per site: never match `livewire/*` by path; use `app(\Livewire\LivewireManager::class)->getUriPrefix()`. Whoever cannot open the panel, signed in or not, sends requests of 64 KB and 100 changes at most, and 120 a minute (`payload.outsider_max_size`, `payload.outsider_max_updates` and the limiter `livewire-outsiders`, core#1351): Livewire is for the panel, so a public page of a module uses Vue.
- **Who may open the panel is asked again on every Livewire request** (core ≥ the release with #1375), before any component of the page is touched, module pages, widgets and tables included: nothing to do in the module. Whoever lost the session (401) or the access (403) with a page open is told so there and keeps what they wrote. It only decides who opens the panel. The permission of each page, table, widget or component of your own is still yours, and Livewire does not run `mount()` again: check it in `canAccess()`, `canView()` or `canViewForRecord()`, which Filament asks on every request, or in `boot()`, never in `mount()` alone. `InteractsWithModulePanel` registers a module's routes without the panel's middleware, so a module test does not see the panel's own check, only yours.
- **Tests.** `ModuleTestCase` enables the module through the same compatibility check as a site, so the module's real `module.json` must accept the core it runs against (`"core": "^3.0"`), or every test fails in `setUp()` with `ModuleIncompatibleException`.

### Accessing settings

```php
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Domain\Modules\ValueObjects\ModuleName;

$moduleManager = app(ModuleManagerServiceInterface::class);

// Defaults with the saved values on top
$settings = $moduleManager->getSettings(new ModuleName('my-module'));

// Save the whole form state (stored in the settings table, never in config/settings.php)
$moduleManager->updateSettings(new ModuleName('my-module'), [
    'api_key' => 'new-key',
    'max_items' => 20,
]);

// Read one value
$apiKey = config('modules.settings.my-module.api_key');
```

`updateSettings()` replaces the stored values with the array it receives, so pass the whole form state, not a single key.

### Settings in queued jobs (core ≥ the release with #825)

`config('modules.settings.my-module')` is filled when the process boots. A web request ends soon after, but a queue worker runs for up to an hour, so the core keeps it current there: before each job (`JobProcessing`), `ModuleSettingsConfigInterface::refresh()` compares the settings version (`SettingsVersionInterface`, the same token `SettingsServiceInterface::get()` reads with) with the one the worker last published with and, when any setting was saved since, publishes every module's settings again. Modules change nothing: a job reading `config('modules.settings.my-module.access')` sees the value saved before it was taken.

- **Cost.** Unchanged, one read of the version from the cache store per job: with `CACHE_STORE=database` (the usual setting) that is one query on the `cache` table per job; with Redis, one Redis call. The job's own settings reads reuse that version, and read the values once. After a save, the next job reads each module's stored settings once (from a single cache read), once per change and worker.
- **Fails closed.** A read that fails (cache or database briefly unreachable) is tried once more after a pause of 1.5 s, so a short cut costs no attempt. If it fails again, the listener throws `ModuleSettingsUnavailableException`: the worker counts a failed attempt and runs the job again later, never with values that may be outdated or with the release defaults in place of what the site saved. Strict reads go through `ModuleSettingsStoreInterface::current()`; `effective()` keeps falling back to the defaults for booting.
- **A long cut.** While the cache stays unreachable, each attempt costs about 1.5 s plus the failed reads. With `--tries=3` and no wait between attempts, a job ends in `failed_jobs` after a cut of about 5 s, like any job that cannot reach its cache.
- **The window left by #722.** When a save commits but the cache can neither store the new version nor forget the old one (see *Reading and writing site settings*), nothing tells the worker: it keeps the old values until the next write to the settings table or until it restarts (`--max-time`, at most an hour).
- **Sync jobs** run inside the request or command that dispatched them and keep its config (a test may set values in it on purpose).
- **Scope.** Only `config('modules.settings.*')`. A module that keeps settings anywhere else for the whole process (a singleton built from them, a static) must read them again per job, for example through a scoped binding. Other long-running processes need nothing: the scheduler starts each run in a fresh process, and Reverb runs no module code (channels are authorized by a web request).

### Reading and writing site settings (core ≥ the release with #722)

`SettingsServiceInterface` (`App\Application\Services`) reads and writes the `settings` table one key at a time (`get()`, `set()`, `getEncrypted()`, `setEncrypted()`). Reads come from a cache shared by every request:

- **Read once per request.** The first `get()` of a request or job brings every setting from the cache, and the rest of them answer from memory (core ≥ the release with #1378): reading ten settings costs the same as reading one, so there is no need to keep them in a variable or a property. A class that lives longer than a request (a singleton) must not keep values either: keep the service and ask it again.
- **`get()` may lag.** A request reads the cache version and the values once and keeps them until it ends, so a write made meanwhile by another request shows up from its next request or job. The writing request reads its own writes at once, and the old values again if they are rolled back. A process that never starts another request or job goes back to the cache every minute.
- **Writes are never hidden by an older read.** `set()` renews the cache version once the transaction commits (at once outside one), instead of forgetting a fixed key: a request that loaded the old rows before the commit can only cache them under a version nobody asks for again. Only a request that starts in the instant between the commit and the renewal may still read the old value, until it ends.
- **Decide a write on `getStored()`.** Code that reads a setting to decide what to write (compare and set, a background check that stores its result only if the setting is still what it checked) reads with `getStored()` or `getStoredEncrypted()`, which go to the table and never to the cache. They do not lock the row: when two processes may write the same key, take a lock first (`Cache::lock()`, or a transaction with `lockForUpdate()` on the row).
- **Writing the table directly** (query builder, a migration): call `clearCache()` afterwards, inside the same transaction if there is one; it waits for the commit by itself. Never forget a cache key of the settings by name: the keys carry the version and change. Without `clearCache()` the change is not seen in the same request, not even after `Cache::flush()`: a test that writes the table by itself calls `clearCache()` before reading.

```php
use App\Application\Services\SettingsServiceInterface;
use Illuminate\Support\Facades\Cache;

$settings = app(SettingsServiceInterface::class);

$checkedKey = $settings->getStoredEncrypted('my-module.api_key');
$healthy = $client->ping($checkedKey);

// Store the result only if nobody changed the key while the check ran. The panel page that
// saves the key takes the same lock, so the check and the save cannot interleave.
Cache::lock('my-module.api_key', 10)->block(5, function () use ($settings, $checkedKey, $healthy): void {
    if ($settings->getStoredEncrypted('my-module.api_key') === $checkedKey) {
        $settings->set('my-module.api_key_healthy', $healthy ? '1' : '0');
    }
});
```

---

## Filament integration

### Navigation groups

The sidebar groups belong to the core (`App\Filament\Support\PanelNavigationGroup`, core ≥ the release with #409). They are grouped by task, not by module, and in this order:

| Group | Holds |
|---|---|
| Contenido | Events, articles, galleries, media library, help guides |
| Actividades | What people play or book: tables, tournaments, venue bookings |
| Comunicación | Announcements, surveys, forum, reported private messages |
| Personas | Users, roles, bots, contacts, achievements |
| Asociación | The association's own records (Ley Orgánica 1/2002, art. 14): members, inventory of assets, transparency portal, activity reports, treasury |
| Sitio web | Hero slides, public menu, footer, «Nosotros», legal pages, link page, cookies |
| Catálogos (collapsed) | Lists other entries use: game systems, publishers, content warnings, genres, tournament profiles, tags |
| Sistema (collapsed) | «Configuración» (every settings page), modules, updates, server errors |

A resource or page names its group with the enum's label, **as a string**:

```php
use App\Filament\Support\PanelNavigationGroup;

public static function getNavigationGroup(): string
{
    return PanelNavigationGroup::Activities->getLabel();
}
```

Never `protected static $navigationGroup = PanelNavigationGroup::Activities`: Filament groups entries by the serialized group, so an enum case and another module that still returns the label as text («Contenido») would become two groups under one heading, and one of them would lose its entries.

Sort slots, so modules never depend on each other's numbers (core entries in brackets):

| Group | Entries (sort) |
|---|---|
| Contenido | [Eventos 10 · Artículos 20 · Galerías 30 · Biblioteca de medios 40 · Guías de ayuda 90] |
| Actividades | game-tables Mesas 10 · tournaments Torneos 20 · venue-bookings Reservas 30 |
| Comunicación | announcements Anuncios 10 · surveys Encuestas 20 · forum Foro 30, Moderación del foro 35 · [Mensajes denunciados 40] |
| Personas | [Usuarios 10 · Roles 20 · Bots 25 · Datos personales 30] · contacts Contactos 40 · achievements Logros 50 |
| Asociación | memberships Socios 10 · inventory Inventario 20 · transparency Transparencia 30 · activity-report Memorias de actividades 40 · treasury Tesorería 50 |
| Sitio web | [Hero slides 10 · Navegación 20 · Pie de página 25 · Nosotros 30 · Páginas legales 40] · link-page Página de enlaces 50 · cookie-consent Cookies 60 |
| Catálogos | game-tables Sistemas de juego 10, Editoriales 20, Avisos de contenido 30, Géneros 35 · tournaments Perfiles de torneo 40 · inventory Categorías de inventario 50, Ubicaciones de inventario 55 · treasury Cuentas de tesorería 60, Partidas de tesorería 65 · transparency Tipos de documento del portal 70 · [Etiquetas 90] |
| Sistema | [Configuración 10 · Módulos 20 · Actualizaciones de módulos 30 · Actualización del core 40 · Errores 50] |

A new module takes a free number in the group that fits and adds its row here.

**Secondary entries** (campaigns under tables, fees under members, templates under surveys…) are children of their main entry. Filament shows them under the parent while one of them is open:

```php
public static function getNavigationParentItem(): ?string
{
    return __('my-module::messages.navigation.games'); // the parent's navigation label
}
```

Return the parent always, without asking who may open it (core ≥ the release with game-tables#439): for whoever does not see the parent in that same group, because it is closed to them or hidden, the entry stands on its own in the group, in the place its `getNavigationSort()` gives it (`App\Filament\Support\PanelNavigation`; Filament would leave it out). Give it a sort that also makes sense there. A page the viewer may not open is never shown, with or without its parent. There are two levels only: an entry hanging from a secondary one stands on its own too.

**Settings pages** join the «Configuración» cluster instead of a group. Their label is short and says what they configure («Mesas», «Reservas»), never «Configuración» again:

```php
use App\Filament\Clusters\SettingsCluster;

protected static ?string $cluster = SettingsCluster::class;

protected static ?int $navigationSort = 130;
```

Core settings use 10–80 (Configuración del sitio 10 · Correo 20 · Contenido de los correos 25 · Estadísticas de correo 30 · Escritorio 40 · Propuestas 50 · Mensajes privados 60 · Analítica 70 · Privacidad 80). Module slots: Anuncios 105 · Banner de cookies 110 · Boletín 115 · Encuestas 120 · Foro 125 · Inscripciones 127 · Logros 128 · Memoria de actividades 129 · Mesas 130 · Notificaciones a canales 140 · Página de enlaces 150 · Reservas 160 · Socios 170 · Torneos 180 · Transparencia 185 · Tesorería 190. A module declares its page with `getSettingsPage()` too, so the «Configuración» button of *Módulos* opens it (see [Module settings](#module-settings)). A clustered page's path and route name gain the cluster prefix (`/admin/configuracion/<slug>`, `filament.admin.configuracion.pages.<slug>`). The core keeps a redirect under the old path and route name, query string included, so existing links and guides keep working; new guides use the new name.

Modules declare no groups of their own: `registerNavigationGroups()` was removed from `ModuleServiceProvider` once every module had migrated (core#429).

### Dropdowns

No dropdown opens the browser's own list (core ≥ the release with #648). In the panel, `Select`, `SelectFilter` and `SelectColumn` default to `native(false)` for the core and every module (`App\Filament\Support\PanelSelects`), and a `Select` with 8 or more fixed options gets `searchable()`; a field that calls `native()` or `searchable(false)` keeps its choice, and one fed by a relationship or a search callback keeps what it configures. On public pages use `FormSelect` from `@/components/form`, never a `<select>`: it adds a search box from 8 options and draws a two-level tree when options carry `level: 1` (a subcategory under its category, see `docs/component-inventory.md`).

### Panel search

The panel's search (Cmd/Ctrl+K) only looks at resources that say what to search (core ≥ the release with #978). Every resource declares one of:

- `protected static ?string $recordTitleAttribute = 'name';`: the column a record is found by and shown with. `module:make-filament-resource` writes it.
- `getGloballySearchableAttributes()`: several columns (`['title', 'barcode']`), or a relation column (`'organization.name'`).
- `protected static bool $isGloballySearchable = false;`: left out on purpose, e.g. records about visitors (cookie consents) or rows without a name of their own.

A resource that says nothing is silently missing from the search. Add context with `getGlobalSearchResultDetails()` (a few short values, labelled with the module's translations) and eager-load what it reads in `getGlobalSearchEloquentQuery()`. The search runs on `getEloquentQuery()`, so it finds only what the list shows the same person, and only for whoever passes `viewAny`.

A result opens the edit page or the view page when the person may use it; otherwise it leads to the resource's list searched by the record's title (`?search=…`, `BaseResource::getGlobalSearchResultUrl()`, core ≥ the release with #982), so the title column must be searchable in the table. Filament's own fallback, the list's «Ver» action (`?tableAction=view`), is not used: Filament points at it whenever the `view` policy passes, whether the table has that action or not. Group headings are the plural label with a capital first letter, however the module writes it.

Pages of different modules may share a plural label (core ≥ the release with #1335). For whoever may search more than one of them, each heading adds the menu entry its page hangs from (`getNavigationParentItem()`) or, without one, its navigation group, as in «Subvenciones (Tesorería)» and «Subvenciones (Transparencia)». A page with neither, such as one inside a cluster, keeps the plain label. The module does nothing for it. Pages with the same name and the same addition, or none, share one heading, so give them different names.

The heading names the parent entry only to whoever sees it in the menu, and the navigation group to everybody else, as the menu does with the page itself (core ≥ the release with game-tables#439): it never names a page closed to the viewer, and the resource has nothing to check.

Check it in the module's tests with the core's helper, which fails for any resource under the given prefix that declares nothing:

```php
use Tests\Support\Filament\AssertsGlobalSearchConvention;

final class PanelSearchTest extends ModuleTestCase
{
    use AssertsGlobalSearchConvention;

    public function test_every_resource_says_how_the_panel_search_finds_it(): void
    {
        $this->assertPanelResourcesDeclareGlobalSearch('Modules\\MyModule\\');
    }
}
```

### Policy registration

Map the Eloquent models the resources use to their policies:

```php
use Modules\MyModule\Infrastructure\Persistence\Eloquent\Models\GameModel;
use Modules\MyModule\Policies\GamePolicy;

public function registerPolicies(): array
{
    return [
        GameModel::class => GamePolicy::class,
    ];
}
```

### Auto-discovery

The panel collects Filament code from enabled, compatible modules:
- **Resources**: discovered from `modules/{name}/src/Filament/Resources/*Resource.php`
- **Pages**: the classes returned by `registerFilamentPages()`
- **Widgets**: the classes returned by `registerFilamentWidgets()`, an optional method on the module's provider (it is not declared on `ModuleServiceProvider`)

### Dashboard widgets

```php
use Modules\MyModule\Filament\Widgets\RegistrationStatsWidget;

public function registerFilamentWidgets(): array
{
    return [
        RegistrationStatsWidget::class,
    ];
}
```

Admins toggle and order dashboard widgets on the dashboard settings page. A table widget reads its row limit with `app(App\Application\Services\DashboardWidgetConfigServiceInterface::class)->getLimit(static::class, 5)`.

Filament asks `canView()` when the dashboard loads and again at every request of the widget, and answers 403 when it is false. A widget shown only while there is something to do (pending reviews, for example) therefore needs both halves apart, or it fails for whoever has it open when the last one is settled:

```php
public static function canView(): bool
{
    return self::mayReview() && self::pending()->exists();
}

// Once it is on the page only the permission counts: with nothing left, the table is empty
#[Filament\Support\Components\Attributes\Unexposed]
public function bootCanAuthorizeAccess(): void
{
    abort_unless(self::mayReview(), 403);
}
```

Give its table an `emptyStateHeading()` of its own, and test both: the last one settled with the widget open (`->call('$refresh')->assertOk()`), and the permission lost meanwhile (`assertForbidden()`).

---

## Public pages and frontend translations

### Routes and controllers

`module:make` writes `routes/web.php` with the prefix `/my-module` and the route name prefix `my_module.`; `routes/api.php` answers under `/api/my-module/` with names prefixed `my_module.api.`. Public URLs are in Spanish. Put write routes behind the `auth` middleware and authorize in the controller (`Gate::authorize()`): a form request's `authorize()` does not call the policy.

Controllers render Inertia pages by name:

```php
return Inertia::render('MyModule/GameList', [
    'games' => $games,
]);
```

### Page prefixes

The first segment of the page name is the module's page prefix, which `registerPagePrefixes()` maps to the module (`module:make` registers `<StudlyName>`):

```php
use App\Application\Modules\DTOs\PagePrefixDTO;

public function registerPagePrefixes(): array
{
    return [
        new PagePrefixDTO(prefix: 'MyModule', module: $this->moduleName(), usesCoreLayout: true),
    ];
}
```

`MyModule/GameList` resolves to `resources/js/pages/MyModule/GameList.vue` (or `resources/js/pages/GameList.vue`). Module prefixes are checked before the core pages, so never use a prefix that matches a core page directory (`Events`, `Articles`, `Profile`…).

**Layout.** From core 3.16, with `usesCoreLayout: true` the core renders its `DefaultLayout` around the prefix's pages and keeps it across visits, also between core and module pages: header, footer and the module slots keep their state. Such pages declare no layout and never import `DefaultLayout` (it would show twice); `module:make` and `module:make-vue-page` generate them that way. A module that sets the flag must require `"core": "^3.16"` in `module.json`: older cores do not know the argument. Without the flag (the default, for modules released before 3.16) the core renders no layout around the pages, and each page wraps its own `<DefaultLayout>`; that copy is bundled into the module build, so it shows the header of the core version the module was built against and remounts on every visit. Either way the page gets the site palette and fonts: the root view puts them in the `<head>` of every page (core ≥ the release with #394), so a page without any layout, such as a standalone page reached from a QR code, still follows the colours and fonts chosen in the panel.

### Public frontend API

A module's frontend may use, at runtime, only what the core publishes for modules: the list in `src/resources/js/public-api.json` (core ≥ 3.21). The page serves every specifier of the list through an import map, so all modules and the site share one instance of each, always the installed core's:

- **Shared packages**: `vue`, `pinia`, `vue-i18n`, `@inertiajs/vue3`, `@unhead/vue` and FullCalendar (`@fullcalendar/vue3` and its `daygrid`, `timegrid`, `interaction` and `themes/classic` plugins). FullCalendar's stylesheets come with the site's CSS.
- **Public entries** of `resources/js`: the form components (`@/components/form`), `ModuleSlot`, the base UI components (`BaseButton`, `BaseCard`, `ConfirmDialog`, `EmptyState`, `LoadingSpinner`), `ParticipantInformation` (`@/components/records/ParticipantInformation.vue`, the «Información para los inscritos» of a record, see [Information for participants](./participant-information.md)), the composables `useAuth`, `useCalendarLocale`, `useFlashMessages`, `useGridLayout`, `useNotifications`, `usePagination`, `useRoutes` and `useVerificationGate`, the contract `@/contracts/cookieConsent`, `@/utils/analytics` (`trackUsage()` and `trackFilter()`, usage analytics, core ≥ the release with #942 and #944, see [docs/analytics.md](../analytics.md#modules) and [usage-events.md](usage-events.md#filters-and-search)) and the utilities `buttonClasses` (the classes of `BaseButton` for a link or any element that cannot be one, core ≥ the release with #893), `calendarTheme`, `cloudinary`, `csrf` and `datetime`. Their exact exports and types are in `public-api.exports.json` and `public-api.api.md`, next to the list.

Everything else under `@/` is private to the core: the module build stops on a runtime import of it, with `"@/…" is not part of the core's public frontend API`. Type imports (`import type { User } from '@/types'`) are fine anywhere: the compiler erases them.

**What a module needs and the core does not publish:**

- A private part of the core's frontend: ask for it in a pull request to the core, which adds it to `public-api.json` in a minor release; the module then requires that core in `requires.core`. A small, stateless piece can also be the module's own code.
- Something several modules should share: it goes to the core as public API, never into another module.
- A third-party library the core does not bring: declare it in the module's `package.json`, in `dependencies` only, with its `package-lock.json` (generated with the Node container's npm). The build bundles it from the module's `node_modules`; the production image and the release run `npm ci` in the module first. A library moves to the core's import map when it keeps state or must be a single instance on the page (Vue plugins, singletons, libraries that register globally, like FullCalendar), or when several modules load it whole on the same pages.
  - **TipTap and ProseMirror under the dev server**: `@tiptap/core`, `@tiptap/pm`, `@tiptap/vue-3` and `prosemirror-model|state|transform|view` always come from the core's copy (`DEV_DEDUPED_PACKAGES` in `scripts/public-api.mjs`), while the module build bundles the module's own. Lock them at the versions the core installs; the quality checks fail on any other version anywhere in the module's `package-lock.json`. A library that breaks with two copies on the page in the same way is added to that list in a pull request to the core.
- `@lucide/vue` is a library the core provides for module builds: undeclared, it is bundled from the core's `node_modules`, and each module carries only the icons it uses.

The module's quality checks reject a `package.json` with `devDependencies`, `peerDependencies` or `optionalDependencies`, with build or test tooling (`vite`, `@vitejs/plugin-vue`, `@tailwindcss/vite`, `tailwindcss`, `vitest`, `@vue/test-utils`, `happy-dom`, `typescript`, `vue-tsc`, `vue`), a shared package or a package of its scope (`@fullcalendar/core`), a package of a scope bundled into the core's shared chunks (`@vue/*`, `@intlify/*`), `@lucide/vue`, or `dependencies` without `package-lock.json`.

**Who answers for what.** The core answers for its contract: its CI fails when a public entry loses an export (`npm run verify:build` against `public-api.exports.json`) or when the types of the API change without the report being regenerated (`npm run check:public-api` against `public-api.api.md`, which also carries the hand-written declarations of `resources/js/types` that module tsconfigs include, such as the Inertia `PageProps`; regenerated with `npm run public-api:report`), so every change to the API shows up in the core's pull request. A module answers for working with the core: its tests run on every pull request and weekly against the core's `main` (`tests.yml`, `schedule`), so a core change that breaks it shows up within a week even without new commits. The core never checks out modules: anyone can write one.

**Versioning.** The public API follows the core's semver: a new entry or export is a minor release; removing or changing one is breaking, and is first deprecated for at least one minor release (the old one keeps working and the guide says what replaces it).

#### Shared packages

The packages above stay out of every module bundle and come from the import map. A module never declares them.

Link core pages through `useRoutes()` (`@/composables/useRoutes`), never with hand-written URLs; for example a consent checkbox links `useRoutes().legal.privacy` (core ≥ 3.16).

#### Signing out

Sign out with `useAuth().logout()` (`@/composables/useAuth`), never with a form or a `router.post()` of the module's own. Before the request, this browser stops receiving the account's push notifications (at most two seconds, then the sign-out goes on anyway; see [Push notifications](../web-push.md)). A module that signs out through a route of its own, to land somewhere else afterwards, passes it (core ≥ the release with #804):

```typescript
import { useAuth } from '@/composables/useAuth';

const { logout } = useAuth();

// The module's route signs out and redirects where it wants
logout({ url: `/partidas/invitaciones/${token}/salir` });
```

- `url` must be a route of this site (a path, or an absolute address of the same origin). Anything else (another site, `//host`, `javascript:`) is ignored and the core's `/cerrar-sesion` is used, so a value read from a link can never post the sign-out elsewhere.
- The route must end the session like the core's does (`Auth::guard('web')->logout()`, invalidate the session and regenerate the token); the server also forgets this browser's push subscription on the `Logout` event, whatever route fires it.
- On a button, call it with parentheses (`@click="logout()"`). `@click="logout"` passes the click event as `options`, which `vue-tsc` rejects (`TS2322`); a module that still does it in plain JavaScript signs out through `/cerrar-sesion`, since only a string `url` counts.

### Frontend translations

Texts for pages and components live in `resources/js/locales/es.ts` and `en.ts`, under one top-level key (`module:make` writes `myModule: { title }`):

```typescript
export default {
    myModule: {
        title: 'Mi módulo',
        games: {
            empty: 'No hay partidas',
        },
    },
};
```

Use them as `$t('myModule.games.empty')`. They are merged into the core's messages when the core is built with the module present; for a module installed afterwards, the server parses the files on each request and sends them to the page. That parser only understands a plain object literal: no imports, variables, spreads or computed keys. vue-i18n gives `@`, `{`, `}` and `|` a meaning: write them as literal interpolations (`'info{\'@\'}example.org'`).

### The site's name and logo

`SiteBrandingServiceInterface` (`App\Application\Services`) gives the site's name (`siteName()`) and its own logos, as uploaded in *Configuración del sitio*. The site can have a logo for the light theme and another for the dark one. `customLogoFor(ColorScheme $scheme)` (core ≥ the release with #422, `App\Domain\Enums\ColorScheme`) returns a `SiteLogoDTO` (`path`, `url`, `isDark`) with that scheme's logo, the other one when the site only has one (`isDark` says which it is, so the page can put it on a suitable background), or `null` when the site has no logo of its own:

```php
use App\Domain\Enums\ColorScheme;

return Inertia::render('MyModule/Show', [
    'logos' => [
        'light' => $branding->customLogoFor(ColorScheme::Light)?->toArray(),
        'dark' => $branding->customLogoFor(ColorScheme::Dark)?->toArray(),
    ],
]);
```

Render both and let the document's `dark` class pick one, so the logo follows the light theme, the dark one and «según el dispositivo» without any script (`dark:hidden` and `dark:block` are in the core safelist):

```vue
<img v-if="logos.light" :src="logos.light.url" :alt="alt" class="dark:hidden" />
<img v-if="logos.dark" :src="logos.dark.url" :alt="alt" class="hidden dark:block" />
```

`customLogoPath()`, `customLogoUrl()` and `customLogoIsDark()` still return a single logo (the light one, else the dark one) for places with no theme, such as link previews and QR codes. The `siteLogoLight` / `siteLogoDark` shared props are for the site's own layout: they fall back to the GuildForge logos, so a module cannot tell them from the site's.

---

## Slot registration

Slots let modules put Vue components into predefined positions of the public site.

### Slot positions

| Slot | Where |
|------|-------|
| `before-header`, `after-header` | Around the site header (`DefaultLayout`) |
| `before-content`, `after-content` | Around the page content (`DefaultLayout`) |
| `before-footer`, `after-footer` | Around the site footer (`DefaultLayout`) |
| `event-detail-actions` | Side column of the event detail page. The page lays the slot out (core#893): one column, `gap-3` between components, and a component that draws nothing leaves no gap, so a component brings no outer margin of its own. Each action is as wide as the column: buttons with `BaseButton` and links with `buttonClasses({ variant, size: 'sm', block: true })` from `@/utils/buttonClasses`, `outline` for secondary actions; only the registration is the solid button. Orders in use: registration 0, game tables 10 and 20, tournament 20, event surveys 30 |
| `subject-discussion` | Conversation of a record (event page; game-tables puts it on its table and campaign pages). The page passes `subjectType` and `subjectId` as props of the slot (`<ModuleSlot name="subject-discussion" :props="{ subjectType, subjectId }" />`), which reach the registered component; with no module filling it, nothing is drawn |
| `game-table-registration`, `campaign-detail-actions` | Game table and campaign pages of the game-tables module |
| `profile-sections` | Tabs of the user profile (uses `profileTab`) |

The core layouts and pages already render these slots: modules only register components.

### SlotRegistrationDTO fields

| Field | Type | Description |
|-------|------|-------------|
| `slot` | string | Slot position (see above) |
| `component` | string | Path of the component relative to the module's `resources/js`, e.g. `components/UpcomingGames.vue` |
| `module` | string | Module name (kebab-case) |
| `order` | int | Sort order (lower = rendered first) |
| `props` | array | Static props passed to the component |
| `dataKeys` | array | Inertia page props passed to the component as props of the same name |
| `profileTab` | array\|null | Tab metadata for the `profile-sections` slot (`tabId`, `icon`, `labelKey`, `badgeKey`, `parentId`, `visibleKey`). `icon` is one of `user`, `lock`, `dice`, `trophy`, `calendar`, `cog`, `pencil-square`, `book-open`, `envelope` and `id-card` (`profileTabIconMap` in `resources/js/utils/icons.ts`; `id-card`: core ≥ the release with #618); any other name shows a neutral puzzle icon. `visibleKey` names a boolean page prop (listed in `dataKeys`) that the module shares per request: when it is `false` the tab is hidden and a `?tab=` pointing at it opens the account tab; a missing key or any other value keeps the tab visible |

### Registering slot components

```php
use App\Application\Modules\DTOs\SlotRegistrationDTO;

public function registerSlots(): array
{
    return [
        new SlotRegistrationDTO(
            slot: 'after-header',
            component: 'components/UpcomingGames.vue',
            module: $this->moduleName(),
            order: 10,
            props: ['limit' => 5],
            dataKeys: ['upcomingGames'],
        ),
    ];
}
```

### Rendering a slot in a module page

A module page can offer a slot of its own with the core's `ModuleSlot` component, as the game-tables pages do:

```vue
<script setup lang="ts">
import ModuleSlot from '@/components/layout/ModuleSlot.vue';
</script>

<template>
    <ModuleSlot name="game-table-registration" />
</template>
```

For custom rendering, `useModuleSlots()` returns `moduleSlots`, `getSlotComponents(slot)` and `hasSlotComponents(slot)`. Each item is already resolved: `{ key, component, props, registration }`, with the `dataKeys` merged into `props`.

```vue
<script setup lang="ts">
import { useModuleSlots } from '@/composables/useModuleSlots';

const { getSlotComponents, hasSlotComponents } = useModuleSlots();
</script>

<template>
    <aside v-if="hasSlotComponents('after-content')">
        <component
            :is="item.component"
            v-for="item in getSlotComponents('after-content')"
            :key="item.key"
            v-bind="item.props"
        />
    </aside>
</template>
```

New slot positions are added to the core (`SlotPosition` in `resources/js/types/slots.ts`).

---

## SEO of public pages

Link previews (WhatsApp, Facebook, Telegram, Discord) and search engines read the HTML the server renders; SSR is off, so client-side `useHead` is invisible to them.

Every public module page sends a `seo` prop built by the core factory (core ^3.1):

```php
use App\Application\Seo\DTOs\SeoPageDTO;
use App\Application\Seo\DTOs\SeoScheduleDTO;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;

return Inertia::render('GameTables/Show', [
    'table' => $resource,
    'seo' => $this->seo->forPage(new SeoPageDTO(
        title: $table->title,
        description: $table->synopsis,          // HTML is stripped, cut to 160 chars
        imagePublicId: $table->imagePublicId,   // falls back to the site's own logo
        schedule: new SeoScheduleDTO($start, $end, $table->location), // adds date/place and Event JSON-LD
    ))->toArray(),
]);
```

- Private pages (my bookings, create, edit, check-in…) pass `noindex: true`.
- Pages do not call `useSeo()`; the app root applies the `seo` prop. Pages without one get the site defaults.
- The factory never throws; on failure it returns the site defaults.

---

## Building module assets

Modules with Vue pages or components ship them compiled. Assets are built in CI (or in the node container), never on the site: the PHP containers of the development and production images have no Node.

### Build configuration

`module:make` writes a `vite.config.ts` of three lines; the configuration itself is the core's (`src/vite.module.config.ts`):

```typescript
import { defineModuleConfig } from '../../vite.module.config.ts';

export default defineModuleConfig({ name: 'my-module', root: import.meta.dirname });
```

The path is the same in development (`src/modules/<name>`), in the production image and in the release workflow (`modules/<name>` inside the core). `defineModuleConfig` builds with the core's Vite and plugins, and holds what the core and the release workflow rely on:

- **Entries**: every `.vue` file under `resources/js/components` and `resources/js/pages`, keyed by its path (`resources/js/components/GameCard.vue`), every `.ts` file under `resources/js/panel` (scripts of the admin panel, which may import neither a shared package nor the core's public API: see [Panel scripts](./panel-scripts.md)), plus `resources/css/module.css` as the `module-styles` entry when it exists.
- **Manifest**: `manifest.json`, at the root of the output directory (not `.vite/manifest.json`): the site looks for `/build/modules/<name>/manifest.json`.
- **Output**: the core's `public/build/modules/<name>/` with `base: '/build/modules/<name>/'`; with `MODULE_STANDALONE_OUTPUT=true`, the module's own `public/build/` with `base: '/'`, as the release workflow builds (it fails without `public/build/manifest.json`).
- **Externals**: every specifier of the [public frontend API](#public-frontend-api), served by the import map.
- **Guard**: the build stops on a runtime import of a private part of the core (through `@/` or a relative path into the core's `resources/js`), on a subpath of a shared package the core does not share (`@fullcalendar/vue3/locales/es`) and on a package the module does not declare in `dependencies`.

`tsconfig.json` type-checks the module against the core: `@/*` points to the host's `resources/js`, the import map packages resolve to the host's `node_modules` (their types are the host's copies, so `$t` and the Inertia page props are typed) and the host's `resources/js/types` declarations are included. Run it with `docker exec guildforge_node sh -c 'cd modules/my-module && ../../node_modules/.bin/vue-tsc --noEmit -p tsconfig.json'`; the quality checks run it too.

Modules released before core 3.21 brought their own `package.json` with Vite and their own `vite.config.ts`. Core 3.25 no longer runs a module's own Vite: a `vite.config.ts` without `defineModuleConfig` fails `module:build`, the quality checks, the release workflow and the production image. Assets already inside an installed module's ZIP keep loading. Move a module to `defineModuleConfig` by replacing its `vite.config.ts` (and `vitest.config.ts`, see [Running module tests](#running-module-tests)) with the three-line versions, deleting `package.json` and `package-lock.json` (or keeping only `dependencies`) and requiring the core that ships `defineModuleConfig` in `module.json`.

### Building in development

```bash
docker exec guildforge_node npm run build:module -- my-module
```

The assets land in `public/build/modules/my-module/`. With the Vite dev server running (`make up` starts it), the site loads module pages and slot components from their sources with hot reload, so a build is only needed to try the built output. A module with runtime libraries of its own needs `npm ci` in its directory first.

To reproduce the release output (the module's own `public/build/`):

```bash
docker exec -e MODULE_STANDALONE_OUTPUT=true guildforge_node npm run build:module -- my-module
```

`make module-zip` builds that output and packages the module as the release workflow does (see [Releasing a module](#releasing-a-module)).

`php artisan module:build` and the listener that builds a module when it is enabled run the build (`scripts/build-module.sh`) inside the PHP process. Neither PHP image has Node, so in both they only log a failure.

### How assets reach a site

The release ZIP carries the compiled assets in `public/build/`. Installing the ZIP, updating the module and `php artisan module:publish-build-assets` (run on every start of the production container) copy them to `public/build/modules/<name>/`:

```
public/build/modules/my-module/
├── manifest.json        # Maps source paths to built files
└── assets/
    ├── GameCard-[hash].js
    ├── module-styles-[hash].css
    └── …
```

### Loading flow

1. A page or slot names a module component (`components/GameCard.vue`) or page (`MyModule/GameList`).
2. On a built site, the browser fetches `/build/modules/<module>/manifest.json`, finds `resources/js/<path>` in it and imports the built file; its imports of the public frontend API resolve through the import map to the site's own chunks. Under the dev server, slot components and pages come from the sources instead.
3. The module's CSS (the `module-styles` entry and any CSS attached to the loaded chunk) is added to the document once, inside the `module-utilities` cascade layer. Under the dev server it is `resources/css/module.css` compiled from the sources instead (see [Loading the stylesheet](#loading-the-stylesheet)).
4. The component renders with the props of its registration.

---

## Tailwind CSS in modules

This section is about the public site: panel code cannot bring its own CSS (see [Panel code for core 3](#panel-code-for-core-3-filament-5)).

The core stylesheet never sees module sources: `src/modules/*` is ignored by Git, so Tailwind skips it, and modules are absent when CI builds the core. A class a module uses only exists if the core's own sources or its safelist already produce it, or if the module compiles it. This holds under the dev server too: it attaches the module stylesheet compiled from the sources (see [Loading the stylesheet](#loading-the-stylesheet)), so a class missing there is missing on a built site as well.

### Module stylesheet

Every module with a frontend ships `resources/css/module.css` (written by `module:make`) as the `module-styles` build entry:

```css
@import 'tailwindcss/theme' theme(reference);
@import 'tailwindcss/utilities';

@custom-variant dark (&:where(.dark, .dark *));

@theme reference {
    /* Mirror of the core's colour tokens (page, surface, primary-*, accent-*,
       neutral-*, success, error…), each pointing at the variable the core defines */
    --color-surface: var(--color-bg-surface);
    /* … */
}

@source '../js/**/*.vue';
@source '../js/**/*.ts';
```

- `theme(reference)` and `@theme reference` reference the core's palette without re-emitting it, so the file only holds the utilities the module's own sources use, pointing at the core's variables.
- `@custom-variant dark` makes `dark:` follow the core's `.dark` class.
- Do not `@import 'tailwindcss'`: it would emit preflight and the default theme again.
- Keep the token list in sync with the core's `resources/css/app.css` (the generated file mirrors it).

### Standard palette variables

With the theme by reference, a colour written as a variable (`bg-(--color-teal-700) dark:bg-(--color-teal-300)`, the way a module's `dark:` variant beats a plain class of the core) compiles to `var(--color-teal-700)` with no fallback: the value has to come from the core's stylesheet. Tailwind only emits the variables of the colours the core's own sources use, so the core guarantees a fixed set on `:root` whatever its sources name (core ≥ the release with #869):

| Colours | Variables |
|---|---|
| `slate`, `red`, `orange`, `amber`, `green`, `teal`, `sky`, `blue`, `violet`, `pink` (the profile badge colours) | every tone: `--color-<scale>-50`, `100`, `200`, `300`, `400`, `500`, `600`, `700`, `800`, `900`, `950` |
| `white`, `black` | `--color-white`, `--color-black` |

- The site palettes `primary-*`, `accent-*` and `neutral-*` (50 to 950) always exist too: the theme settings write them.
- Never use as a variable a standard colour outside these lists (`--color-indigo-500`, `--color-zinc-700`…): it may exist today by chance and vanish with any change to the core's sources, leaving the element without a colour and without any error. Use a listed colour, or `[--theme(--color-indigo-500)]`, which compiles the value in with a fallback.
- Plain classes (`bg-indigo-500`) are unaffected: the module's sheet compiles them with their own value.
- The list lives in the core's `scripts/module-palette.mjs`, which writes `resources/css/module-palette.css` (`@theme static`); `verify:build` fails if the built stylesheet lacks any of them.

**Asking for another scale or tone.** A pull request to the core adds it to `scripts/module-palette.mjs` (`MODULE_PALETTE_SCALES`, `MODULE_PALETTE_TONES` or `MODULE_PALETTE_COLOURS`), runs `npm run palette:css` to write `resources/css/module-palette.css` again, and adds it to the table above. The module that uses it then requires that core release in `module.json` (`requires.core`), so no site runs it on a core without the variable.

### Loading the stylesheet

The site adds the stylesheet once, when it loads a page or slot component of that module, and always inside the `module-utilities` cascade layer: above the core's `base` (a module's `text-2xl` beats the `h1` reset) and below the core's `utilities` (the core wins a tie). A `<link>` cannot carry a layer, so `attachModuleStylesheet()` (`resources/js/utils/moduleStyles.ts`) adds a `<style>` with `@import url(…) layer(module-utilities)`.

| | Where the stylesheet comes from |
|---|---|
| Built site | The module's build: the `module-styles` entry of `/build/modules/<module>/manifest.json`, plus any CSS attached to the loaded chunk (see [Loading flow](#loading-flow)) |
| Dev server | `resources/css/module.css` compiled by the core's dev server from the module's sources (`http://localhost:5173/modules/<module>/resources/css/module.css`), for the pages and components it loads from those sources. A module without sources (installed from a ZIP) falls back to its build |

Under the dev server the stylesheet follows the sources: a change to a module's `.vue` or `.ts` makes Tailwind rescan them, and the core imports the sheet again without reloading the page; a change to `module.css` itself reloads the page. The test suite attaches no module stylesheet.

### Page title band

A list page opens with a title band: the core's `page-band` class (background, shadow and its dark-mode colour, defined in `resources/css/app.css`, so a module uses it without compiling anything and without a `dark:` variant). Inside, the same container as the header and a `py-6` padding:

```vue
<div data-testid="page-band" class="page-band">
    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <h1 class="text-3xl font-bold tracking-tight text-base-primary">…</h1>
        <p class="mt-2 text-lg text-base-secondary">…</p>
    </div>
</div>
```

Actions for the whole list (a list/calendar toggle, «create» buttons) go at the top right of the band, also on phones.

### Fixed colour scheme

A piece that must look light or dark whatever the page's mode (a banner theme the site chooses, say) asks the core for that scheme with `data-color-scheme="light"` or `data-color-scheme="dark"` on its root element. The element and everything inside it get the site's own tokens for that scheme: the palette chosen in *Configuración del sitio → Apariencia*, the muted text and primary colours computed for it, the button colours and `color-scheme` (native controls), from `app.css` and from the site theme (`ThemeSettingsService`) alike (core ≥ the release with #640).

```vue
<div :data-color-scheme="theme === 'dark' ? 'dark' : theme === 'light' ? 'light' : undefined" class="bg-surface text-base-primary border-default">
    …
</div>
```

- Never copy colour values into a module: a copy misses the next palette change and every site's own palette.
- Inside the element use the semantic utilities (`bg-surface`, `text-base-primary`, `border-default`, `text-primary-link`…). `dark:` utilities and the core's `.dark …` rules follow the page's mode, not the attribute.
- Leave the attribute out to follow the page's mode.

### Core safelist

The core also safelists common utilities and the semantic design tokens, at a cost of +15-25KB gzipped CSS shared by all modules. These classes exist without the module stylesheet, including in dynamic bindings.

**Available utility categories:**

| Category | Examples |
|----------|----------|
| Layout | `flex`, `grid`, `block`, `hidden`, `inline-flex`, `items-*`, `justify-*`, `flex-col`, `grid-cols-*` |
| Spacing | `p-*`, `m-*`, `px-*`, `py-*`, `gap-*`, `space-x-*`, `space-y-*` (scale 0-16) |
| Sizing | `w-*`, `h-*`, `min-w-*`, `max-w-*`, `size-*`, fractions (`w-1/2`, `w-1/3`, etc.) |
| Typography | `text-{xs,sm,base,lg,xl,2xl,3xl}`, `font-*`, `leading-*`, `truncate`, `line-clamp-*` |
| Borders | `rounded-*`, `border-*`, `divide-*` |
| Effects | `shadow-*`, `opacity-*`, `blur-*`, `backdrop-blur-*` |
| Transitions | `transition-*`, `duration-*`, `ease-*`, `animate-*` |
| Transform | `scale-*`, `rotate-*`, `translate-*`, `skew-*` |
| Position | `absolute`, `relative`, `fixed`, `sticky`, `z-*`, `inset-*`, `top/right/bottom/left-*` |
| Cursor | `cursor-pointer`, `cursor-default`, `cursor-not-allowed`, `cursor-grab` |
| Overflow | `overflow-*`, `overscroll-*` |

**Semantic design system classes:**

```css
/* Backgrounds */
bg-page, bg-surface, bg-elevated, bg-muted, bg-primary, bg-primary-light, hover:bg-primary-light

/* Text */
text-base-primary, text-base-secondary, text-base-muted, text-base-inverted, text-primary

/* Borders */
border-default, border-strong, border-primary, hover:border-primary

/* Rings, which need a width of their own: `ring-2 ring-primary` */
ring-primary

/* Focus, with `focus:` or `focus-visible:` (they need a width of their own: `focus:ring-2 focus:ring-primary`) */
ring-primary, border-primary, outline-primary, ring-error, border-error (these two win over the primary ones)

/* Status colors */
bg-success, bg-error, bg-warning, bg-info
text-success, text-error, text-warning, text-info
border-success, border-error, border-warning, border-info
```

**Responsive prefixes** (`sm:`, `md:`, `lg:`, `xl:`) are available for layout, sizing, typography, and spacing utilities.

**State variants:**

| Variant | Available modifiers |
|---------|---------------------|
| `hover:` | opacity, scale, underline, shadow |
| `focus:` | outline, ring |
| `active:` | scale, opacity |
| `disabled:` | opacity, cursor, pointer-events |
| `group-hover:` | opacity, visibility, scale, translate |
| `dark:` | display, opacity, border |

**Example usage in Vue component:**

```vue
<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
    columns: number;
    gap: number;
    variant: 'primary' | 'secondary';
}>();

// Dynamic class binding using safelisted utilities
const gridClasses = computed(() => [
    `grid-cols-${props.columns}`,
    `gap-${props.gap}`,
    props.variant === 'primary' ? 'bg-primary-light' : 'bg-surface',
]);
</script>

<template>
    <div :class="['grid', ...gridClasses]">
        <slot />
    </div>
</template>
```

Anything outside the safelist (arbitrary values, uncommon utilities, variants not listed above) relies on the module stylesheet.

---

## Module installation

### Installing from the admin panel

In *Sistema → Módulos* (admins only), with maintenance mode on, use *Instalar / actualizar* to upload the release ZIP. A ZIP of a module that is already installed updates it. Updates from GitHub releases are covered in [Updating installed modules](../module-ci-cd.md#updating-installed-modules).

### Programmatic installation

```php
use App\Application\Modules\Services\ModuleInstallerInterface;

$moduleInstaller = app(ModuleInstallerInterface::class);
$manifest = $moduleInstaller->installFromZip($uploadedFile);

// $manifest is the parsed module.json
echo "Installed: {$manifest->name} v{$manifest->version}";
```

### Uninstallation

```php
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Domain\Modules\ValueObjects\ModuleName;

$moduleManager = app(ModuleManagerServiceInterface::class);
$moduleManager->uninstall(new ModuleName('my-module'), deleteData: false);
```

Steps:
1. Fail if an enabled module depends on it, or if what it leaves behind could not be noted down (step 5): nothing is touched then.
2. Disable it.
3. Only with `deleteData: true`: undo all its migrations (`migrate:reset --path`: every migration of the module, whenever it ran and whatever the core or other modules migrated after it), forget which seeders ran and delete its saved settings. If a migration cannot be undone the uninstall stops here with `ModuleCannotUninstallException` and the module stays installed (disabled), so it can be tried again.
4. Delete the module directory.
5. Delete its database record. Without `deleteData`, and unless the module says it keeps nothing about people or was never enabled, it is noted down in `uninstalled_modules`, with the version whose data stays, in the same transaction, so personal data exports and erasures go on naming it ([personal data](./personal-data.md#failing-closed)). Turning the module on again, or uninstalling it deleting its data, takes the note away. What it said in the privacy policy is kept in the same transaction and lasts as long as the note ([privacy policy pieces](./privacy-policy-pieces.md#when-the-module-is-not-there-to-say-it-core1288)).
6. Dispatch `ModuleUninstalled`; the menu items that carry the module's name are deleted.

Uninstalling with data only cleans what the module keeps in its own tables and in `module_settings:<name>`: store every setting of your own there (or in a table of the module), never under other keys of `settings`, or it stays behind.

### Warning before a module stops running

A module may have work half done that waits for good once it is off, or that is lost with its data: deletions still to be made at a provider, messages not sent yet. It says so with an optional method of its provider (core ≥ the release with #1379):

```php
use App\Domain\Modules\Enums\ModuleRemoval;

public function warningsBeforeRemoval(ModuleRemoval $removal): array
{
    $pending = DB::table('mymodule_pending')->count();

    if ($pending === 0) {
        return [];
    }

    return [trans_choice($removal === ModuleRemoval::UninstallDeletingData
        ? 'my-module::messages.pending_lost'
        : 'my-module::messages.pending_waits', $pending, ['count' => $pending])];
}
```

- `$removal` says what is about to happen: `Disable`, `UninstallKeepingData` or `UninstallDeletingData`. What waits in the first two may be lost in the third, so give each its own text.
- Return one short text for each thing (up to 5, cut to 400 characters), in plain words and with its number. They are always drawn as text: no HTML and no Markdown. Return an empty list when there is nothing to say, and the module is turned off at once, as any other.
- **It only warns.** Whoever is in charge may go on. Uninstalling with `UninstallDeletingData` asks them to tick a box first when there is any text. `module:disable` writes the texts and goes on.
- **When it is not asked**: a module just discovered, never turned on and with none of its migrations run, has nothing to say; one put back over the data of an earlier installation is asked. Nor is a module that others need asked before turning it off, since it cannot be turned off, nor any module before an update, a rollback or a deployment.
- **It is asked of a module that is off too**, which is how it is uninstalled, on a provider that was neither registered nor booted. Read your tables with the query builder and use your translations; your configuration, settings (`config()`), routes and container bindings are not there. Never call another service: somebody is waiting for the dialog. It is only a question: whatever you write in the database is undone and what you leave for `DB::afterCommit()` never runs, unless you call `DB::commit()` without a transaction of your own or use another connection. On PostgreSQL a query gives up after 5 seconds, or 2 waiting for a lock.
- If it throws, returns something that is not a text or cannot be read (broken UTF-8), or the module cannot run on this core, people are told that it could not be checked and can go on all the same. The texts that can be read are still shown. The log keeps the module and the exception's class, never its message.

The core asks through `App\Application\Modules\Services\ModuleRemovalWarningsInterface`, which never throws. What no code can catch (a PHP fatal error, running out of memory, an endless loop) ends the request, so the dialog does not open: the page says so and points to its help guide. Two commands get such a module out (core ≥ the release with #1391):

```bash
php artisan module:disable <name> --without-asking     # turns it off
php artisan module:uninstall <name> --without-asking   # uninstalls it once it is off, keeping its data
```

`module:uninstall` does what the panel does, only for a disabled module. Without `--without-asking` it asks the module and writes its texts, like the dialog.

- **What nobody could ask is taken for the worst.** It is noted that an installed module may leave personal data behind, whatever it would have said, and the last copy kept of its pieces of the privacy policy stays.
- **Deleting the data never says it is gone while its tables are there**, asked or not and from the panel too. Once its migrations are undone, the core looks for tables with its prefix (`gametables_` or `game_tables_`; those of a known module with a longer one, such as `forum-bridge` for `forum`, are not its own). If there are any, because the files of the migrations that created them are missing, or they cannot be listed, it is noted that it may leave data behind, whatever `keepsNoPersonalData()` says. So name every table with the prefix, also in raw SQL: one without it is not found.
- **`--delete-data` still runs the module's code**: its migrations are undone. One that breaks there stops halfway: the tables of the later migrations are gone, the module stays installed and turned off, and running it again starts from the one that broke. Uninstall it keeping its data, or install a version whose `down()` works. Never turn it on without `module:migrate <name>` first: enabling an installed module does not run its migrations.
- **Confirmation**: one question to keep the data, and two (the second one, typing the name) to delete it. With nobody to answer (`--no-interaction`) it does nothing without `--force`.
- **A linked folder** is only unlinked: what it leads to stays.
- **Cut short** while deleting the files, it can be run again. The log has one line when an uninstall starts (`Uninstalling a module`) and another when it ends (`Module uninstalled`), from the panel too: a first one without the second did not finish, because it was cut short, or because a migration could not be undone or its files could not be deleted. If the process died, the queue workers may wait up to 15 minutes, or until the next change of a module ends.

A module that is on and whose provider does not even compile stops every request and command, these ones too: replace its files first.

### Module events

| Event | Fields | Dispatched |
|-------|--------|------------|
| `ModuleInstalled` | moduleName, moduleVersion, modulePath | After a ZIP installation |
| `ModuleUpdated` | moduleName, previousVersion, newVersion, modulePath | After an update from a ZIP (updates from GitHub releases do not dispatch it) |
| `ModuleEnabled` | moduleId, moduleName | After enabling |
| `ModuleDisabled` | moduleId, moduleName | After disabling |
| `ModuleUninstalled` | moduleName, moduleVersion | After uninstalling |

All live in `App\Domain\Modules\Events`.

---

## Testing modules

### Running module tests

Module tests run inside the host application with the module's own `phpunit.xml`; `php artisan test` only runs the host's suites and never the modules'.

```bash
docker exec -e XDEBUG_MODE=off guildforge_app vendor/bin/phpunit -c modules/my-module/phpunit.xml
```

The core's test bootstrap stops the run when Xdebug is in `develop` mode (the container's default): there, Xdebug keeps the local variables of recent exceptions, and a Filament action test can pass without running the action, depending on the tests that ran before. CI does not load Xdebug.

`module:make` writes `phpunit.xml` as the shipped modules have it: it boots `tests/bootstrap.php`, runs the `tests/Unit`, `tests/Integration` and `tests/Feature` suites on SQLite in memory, and its `APP_CONFIG_CACHE`/`APP_ROUTES_CACHE`/`APP_EVENTS_CACHE` block keeps tests away from the bootstrap caches of the container. Keep that block. The release workflow runs the same file (see [Releasing a module](#releasing-a-module)), but on PostgreSQL, as the sites do: SQLite stores dates as text and takes any value in a UUID column, so some failures only show there. Before publishing changes that touch queries or migrations, run the suite against PostgreSQL too; real variables take precedence over the ones in `phpunit.xml`:

```bash
docker exec -e XDEBUG_MODE=off -e DB_CONNECTION=pgsql -e DB_HOST=guildforge_db -e DB_DATABASE=my_module_test \
    guildforge_app php artisan test --parallel --processes=4 --configuration=modules/my-module/phpunit.xml
```

Laravel creates one database per process (`my_module_test_test_1`…); drop them when done. Migrations must still work on both databases.

`tests/bootstrap.php` loads the core's test bootstrap (which clears a stale config cache and the compiled views before the suite, and gives each process its own compiled views and provider manifests when `vendor/bin/paratest` is called directly; prefer `php artisan test --parallel`) and then maps the module's test namespace to `tests/`:

```php
require __DIR__.'/../../../tests/bootstrap.php';

$loader = require __DIR__.'/../../../vendor/autoload.php';
$loader->addPsr4('Modules\\MyModule\\Tests\\', __DIR__);
```

The module autoloader only maps `src/`. PHPUnit loads the `*Test.php` files by path, but shared helpers (fakes, traits, builders) are only found through that mapping: put them under `tests/Support` with the `Modules\MyModule\Tests\Support` namespace. Modules created before this file existed boot `../../vendor/autoload.php` or their own `tests/bootstrap.php`; copy the one above (with the module's namespace) and point `bootstrap` in `phpunit.xml` at it the next time the module is touched.

Vue tests (`tests/js/**/*.spec.ts`) run with the core's Vitest, Vue Test Utils and happy-dom. The `vitest.config.ts` that `module:make` writes is three lines on the core's configuration (`src/vitest.module.config.ts`: the `@` alias to the core's `resources/js`, one Vue copy, `tests/js/setup.ts` when it exists):

```typescript
import { defineModuleTestConfig } from '../../vitest.module.config.ts';

export default defineModuleTestConfig({ root: import.meta.dirname });
```

```bash
docker exec guildforge_node sh -c 'cd modules/my-module && ../../node_modules/.bin/vitest run'
```

`module:make` also writes `tests/js/setup.ts`: it loads the core's texts with the module's on top (`resources/js/locales/index.ts`), mocks Inertia (`usePage()` returns the page in `tests/js/support/page.ts`, whose `signIn()` adds a user; the router and `Link` are spies and anchors) and renders only the slot of the site layout. `module:make-vue-page` writes a spec next to each page (`tests/js/<Page>.spec.ts`) that mounts it and checks its title.

The quality checks run it too once `tests/js` has a spec (`make check MODULE=my-module`), after building the module into a scratch directory, so a private import of the core fails in the module's pull request.

### Using ModuleTestCase

Feature tests extend `Tests\Support\Modules\ModuleTestCase`. With `$autoEnableModule`, every test discovers the modules and enables this one (through the same compatibility check as a site) and boots its provider:

```php
<?php

declare(strict_types=1);

namespace Modules\MyModule\Tests\Feature\Http\Controllers;

use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Modules\ModuleTestCase;

final class GameControllerTest extends ModuleTestCase
{
    protected ?string $moduleName = 'my-module';

    protected bool $autoEnableModule = true;

    #[Test]
    public function it_lists_the_games(): void
    {
        $this->get(route('my_module.games.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('MyModule/GameList', false));
    }
}
```

- Since core 3.6.0, `enableModule()` refreshes the router's name lookups, so `route()` finds the module's routes. Against an older core, request the URL (`$this->get('/my-module/games')`).
- `enableModule()` also drops the translations loaded before the module booted. The first test of a PHPUnit process runs `migrate:fresh`, and a module migration that calls `__()` on the module's own keys used to leave that group cached empty, so the first test saw raw keys. On core 3.10.1 or older, call `app('translator')->setLoaded([])` after enabling the module.
- Pass `false` as the second argument of `component()`: module pages are not in the host's pages directory.
- The module's `module.json` must accept the core the tests run on, or `setUp()` fails with `ModuleIncompatibleException`.

### Testing panel code

The panel is built before a test enables the module, so its resources and pages are not registered. `Tests\Support\Modules\InteractsWithModulePanel` puts them on the panel:

```php
use Livewire\Livewire;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

final class GameResourceTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'my-module';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([GameResource::class]);
        $this->actingAsPanelAdmin();
    }

    public function test_the_list_page_renders(): void
    {
        Livewire::test(ListGames::class)->assertOk();
    }
}
```

`module:make-test my-module Game --filament` generates a test of this shape.

---

## Best practices

### 1. Follow DDD architecture

- Keep domain logic in `Domain/`
- Use DTOs for data transfer
- Implement repository interfaces

### 2. Use translations

```php
// In PHP: the kebab-case module namespace
__('my-module::messages.created')
```

```vue
<!-- In Vue: the top-level key of resources/js/locales/es.ts -->
{{ $t('myModule.messages.created') }}
```

**Punctuation.** Texts people read (translations, help guides, mails) use straight quotes (`"`), never angle quotes, and no semicolons: write two sentences, a comma or a colon instead. In guides, names of buttons, tabs and fields go in bold, without quotes. This is a style rule, not a check: use one of those marks when the text really needs it.

### 3. Prefix database tables

Name tables `my_module_*` (or `mymodule_*`): migrations that touch any other table are refused (see [Database](#database)).

```php
Schema::create('my_module_games', function (Blueprint $table): void {
    $table->uuid('id')->primary();
    // …
});
```

### 4. Register Filament resources

Keep resources in `src/Filament/Resources/` with the `Resource` suffix so the panel discovers them, and register pages and widgets from the service provider (see [Auto-discovery](#auto-discovery)).

### 5. Handle module dependencies

Declare dependencies in `module.json`:

```json
{
    "requires": {
        "modules": ["base-module:^1.0"]
    },
    "dependencies": ["base-module"]
}
```

### 6. Read configuration and translations directly

```php
// config/module.php, loaded by parent::register()
config('modules.my-module.setting_key');

// Panel settings (defaults with the saved values on top)
config('modules.settings.my-module.max_items');

// Translations
__('my-module::messages.success');
```

The helpers in `app/Modules/helpers.php`:

| Helper | What it does |
|--------|--------------|
| `module_path('my-module', 'config')` | Absolute path inside the module |
| `module_enabled('my-module')` | Whether the module is enabled |
| `module_route('my-module', 'games.index')` | URL of the route `my_module.games.index` (snake_case module prefix, as `module:make` names routes) |
| `module_asset('my-module', 'img/logo.png')` | URL of `public/modules/my-module/img/logo.png`, which `module:publish-assets` copies from the module's `resources/assets` |
| `module_config()`, `module_trans()` | Read `config('modules.<name>.<key>')` and the `<name>::` translation namespace the base provider registers, falling back to the snake_case `<snake_name>` key and namespace for modules written against earlier versions. `config()` and `__()` as above do the same without the helper |
| `module()` | Without an argument, the module context service; `module('my-module')` makes that module the current one. `App\Modules\Facades\Module` is the same service (`Module::config()` behaves like `module_config()`) |

### 7. Use domain events for side effects

Don't put email sending or cascading updates in services. Use events and listeners instead:

```php
// Bad: side effects in the service
public function createRegistration(CreateRegistrationDTO $dto): Registration
{
    $registration = $this->repository->save($registration);

    // Couples registration logic to email
    Mail::to($user)->send(new RegistrationConfirmation($registration));

    return $registration;
}

// Good: dispatch an event, let listeners handle side effects
public function createRegistration(CreateRegistrationDTO $dto): Registration
{
    $registration = $this->repository->save($registration);

    RegistrationCreated::dispatch(
        $registration->getId()->toString(),
        $registration->getEventId()->toString(),
        $registration->getUserId()->toString()
    );

    return $registration;
}
```

### 8. Validate state transitions in entities

Don't allow invalid state changes. Use enums with `canTransitionTo()`:

```php
// Bad: no validation
public function cancel(): void
{
    $this->status = RegistrationStatus::Cancelled; // What if already attended?
}

// Good: validate the transition
public function cancel(): void
{
    if (! $this->status->canTransitionTo(RegistrationStatus::Cancelled)) {
        throw InvalidStateTransitionException::fromTo(
            $this->status->value,
            RegistrationStatus::Cancelled->value,
            'Cannot cancel registration in current state'
        );
    }

    $this->status = RegistrationStatus::Cancelled;
}
```

### 9. Register Livewire components for RelationManagers

Without this, RelationManagers don't work:

```php
private function registerLivewireComponents(): void
{
    if (! class_exists(Livewire::class)) {
        return;
    }

    Livewire::component(
        'modules.my-module.filament.relation-managers.registrations-relation-manager',
        RegistrationsRelationManager::class
    );
}
```

### 10. Use `register()` for model extensions

Dynamic relationships must be registered before Filament boots:

```php
// Bad: in boot(), too late, Filament is already initialized
public function boot(): void
{
    EventModel::resolveRelationUsing('registrations', function ($model) {
        return $model->hasMany(RegistrationModel::class);
    });
}

// Good: in register(), before Filament boots
public function register(): void
{
    parent::register();

    EventModel::resolveRelationUsing('registrations', function ($model) {
        return $model->hasMany(RegistrationModel::class, 'event_id', 'id');
    });
}
```

### 11. Mark sensitive parameters

The production image sets `zend.exception_ignore_args=On`, so stack traces leave out call arguments. Another installation may run with a different `php.ini`, where a logged exception would print the first 15 characters of every argument to `laravel.log` and `failed_jobs.exception`. Mark parameters that hold secrets or personal data (API keys, tokens, passwords, email addresses) with `#[\SensitiveParameter]`: PHP then replaces them with a `SensitiveParameterValue` in every trace, whatever the setting:

```php
public function subscribe(
    #[\SensitiveParameter] string $email,
    #[\SensitiveParameter] string $apiKey,
): void {
    // ...
}
```

Promoted constructor properties take the attribute too (a value object holding a key, for example).

The message of an exception ends up in the same places, which no erasure of personal data reaches. The core takes the values out of two kinds of errors where they are born (core ≥ the release with #1291), so a module may `report()` them or log their message as they are:

- **Queries**: a `QueryException` and its cause keep the class, the SQLSTATE, the query with `?`, the constraint and the column. The values are gone from the query and from what PostgreSQL answers (`DETAIL`, `CONTEXT`, the quoted value of a wrong type). Decide by class, `getCode()` or, for a repeated key, `$exception->columns`, never by reading a value in the message. `getBindings()` still has the values: never log it.
- **Mails** sent through Laravel's mailer: the addresses in the error are replaced by `…`.

Anything else is up to the module: do not put a name, an address or a text somebody wrote in the message of your own exceptions, and for the errors of an external service log ids and the exception's class.

### 12. Delete uploaded files with personal data

A file uploaded through a panel form (`FileUpload`, a Livewire upload) waits in Livewire's temporary directory until the code using it stores or deletes it. A file left behind (a dialog or tab closed before saving) is deleted by the core's hourly `uploads:prune-temporary` (core ≥ the release with #827) once it is six hours old, on whichever disk Livewire uploads to. Livewire never touches the file again while the form stays open, so a form saved more than six hours after the upload loses it and the person uploads it again.

When the file holds personal data (an import of members or attendees), do not wait for the pruning: delete it as soon as the module is done with it, also when the confirmation fails, and never keep it elsewhere for later. `TemporaryUploadedFile::delete()` leaves its `.json` metadata behind, so delete both:

```php
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

$file->delete();
FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($file->getFilename().'.json', false));
```

A disk configured with `'report' => true` reports a failed delete with its exception, whose message names the path (and so the file).

---

### 13. Write values people wrote as text in mail lines

A mail's lines are Markdown: a name, title, place or reason a person wrote must never open a link or format the mail. Build those lines (and the greeting) with `LiteralMailLine`, in every mail of the module, editable or not: escaped in the HTML part, as written in the plain text part. See [Values written by people in the fixed lines](./editable-mails.md#values-written-by-people-in-the-fixed-lines).

## Legal notices in emails

A module that puts a legal notice (data protection text, for example) in an email can let the administrators edit it from *Páginas legales → Avisos en correos* (core ^3.14). Register the notice while booting, only when the core offers the registry, so the module keeps working with an older core:

```php
use App\Application\Legal\DTOs\LegalMailNoticeDTO;
use App\Application\Legal\Services\LegalMailNoticeRegistryInterface;
use Illuminate\Notifications\AnonymousNotifiable;
use Modules\MyModule\Notifications\InvitationNotification;

if (interface_exists(LegalMailNoticeRegistryInterface::class)) {
    $this->app->make(LegalMailNoticeRegistryInterface::class)->register(new LegalMailNoticeDTO(
        key: 'my-module.invitation',            // unique; the text is saved as `legal_mail_notice:<key>`
        module: 'my-module',
        label: __('my-module::admin.notice.label'),
        help: __('my-module::admin.notice.help'),
        defaultContent: "First paragraph.\n\nSecond paragraph, with :site.",
        placeholders: [':site', ':inviter'],    // listed under the field
        // The whole email as HTML: the module's own notification with sample data and the form's text
        preview: fn (string $content): string => (string) (new InvitationNotification(
            inviterName: 'John Doe',
            eventTitle: 'Sample event',
            legalText: $content,
        ))->toMail(new AnonymousNotifiable)->render(),
    ));
}
```

The notification takes the text to show as an optional argument (`legalText`, `null` when it is really sent):

```php
use App\Application\Legal\Services\LegalMailNoticeServiceInterface;
use App\Notifications\Support\LiteralMailLine;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;

public function toMail(object $notifiable): MailMessage
{
    // The inviter's name was written by a person: text, never Markdown (LiteralMailLine)
    $message = (new MailMessage)->line(LiteralMailLine::translated('my-module::emails.invitation.intro', ['inviter' => $this->inviterName]));
    $replacements = [':site' => (string) config('app.name'), ':inviter' => $this->inviterName];

    // The saved text (or the default one) when sent; the form's text in the preview
    $paragraphs = $this->legalText === null
        ? app(LegalMailNoticeServiceInterface::class)->paragraphs('my-module.invitation', $replacements)
        : array_map(fn (string $paragraph): string => strtr(trim($paragraph), $replacements), preg_split('/\n\s*\n/', $this->legalText) ?: []);

    // Escaped, on one line and wrapped in <p>: the Markdown mail template never formats it
    foreach ($paragraphs as $paragraph) {
        $message->line(new HtmlString('<p>'.str_replace(["\r\n", "\r", "\n"], ' ', e($paragraph)).'</p>'));
    }

    return $message;
}
```

- The text is plain text: blank lines separate paragraphs. Empty means the default text: the field shows the default while nothing is saved, saving it unchanged stores an empty value (so the site follows later changes of the default) and *Restaurar texto por defecto* puts it back in the field.
- When building the email, call `LegalMailNoticeServiceInterface::paragraphs($key, [':site' => $site, …])` and escape each paragraph when rendering it.
- `LegalMailNoticeServiceInterface::entity()` returns the data controller (`name`, `email`, `dpoEmail`) from the *Datos de la asociación* tab; the name falls back to the site name.
- The preview shows the whole email with the text in the form, even if it is not saved yet. Use sample data, never real people.

---

## Cookies set by a module

A module that sets its own cookie declares it in the core's registry (core ^3.18), so a cookie consent module can list it in the banner, and the cookie policy lists it by itself (core ≥ the release with #1307, see [Labels of the cookie policy](#labels-of-the-cookie-policy)). Declaring needs nothing else installed. Never import another module's classes for this.

```php
use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;

// In boot(): runs when the registry is first resolved (or at once if it already was),
// so the module's translations are loaded by then
$this->callAfterResolving(CookieDeclarationRegistryInterface::class, function (CookieDeclarationRegistryInterface $registry): void {
    $registry->declare(new DeclaredCookieDTO(
        name: 'my_module_cookie',
        categorySlug: 'preferences',               // a consent category: necessary, preferences, analytics…
        provider: (string) config('app.name'),
        purpose: (string) __('my-module::messages.cookies.purpose'),
        duration: (string) __('my-module::messages.cookies.duration'),
        // type: CookieType::ThirdParty (App\Domain\Cookies\Enums) for a cookie a third party sets
    ));
});
```

- Declaring the same name again replaces the earlier entry.
- The cookie consent module creates each declared cookie once, in its category; after that the administrators manage it from the panel.
- The purpose is published text, read by visitors: one or two short sentences that say what it is for and when it exists.
- The core declares its own the same way (`App\Infrastructure\Cookies\CoreCookies`, category `necessary`): the session, `XSRF-TOKEN`, `remember_<guard>_*` and `two_factor_remember`, with the names and lifetimes of the configuration. A test that counts what the registry holds counts them too.

### What a module keeps in the browser without a cookie

`localStorage` and `sessionStorage` are declared too (core ≥ the release with #1307), so the cookie policy lists them next to the cookies:

```php
use App\Application\Cookies\DTOs\DeclaredBrowserStorageDTO;
use App\Application\Cookies\Services\BrowserStorageRegistryInterface;
use App\Domain\Cookies\Enums\BrowserStorageKind;

$this->callAfterResolving(BrowserStorageRegistryInterface::class, function (BrowserStorageRegistryInterface $registry): void {
    $registry->declare('my-module', new DeclaredBrowserStorageDTO(
        name: 'my_module_draft_*',                 // the key, ending in * when it changes
        purpose: (string) __('my-module::messages.storage.draft'),
        kind: BrowserStorageKind::Session,         // Session: until the tab closes. Local: until the data is cleared
    ));
});
```

Until a module declares its own, the core speaks for the ones it knows (`App\Infrastructure\Cookies\ModuleReserves`). The first declaration of a module replaces everything the core said for it, so declare all its keys at once.

### Labels of the cookie policy

A legal page may hold these labels (`App\Domain\Legal\Enums\SiteLabel`), worked out each time it is shown from the modules running at that moment:

| Label | What it shows |
|---|---|
| `{{tabla_cookies}}` | The table of declared cookies: name, type, purpose and duration. Without a module that declares `providesCookieConsent()`, only the `necessary` ones: the others are never set |
| `{{tabla_almacenamiento}}` | The table of what is kept in the browser without a cookie |
| `{{contenido_incrustado}}` | The map of «Nosotros» when the site has a location, and the services pages may embed, from the origins registered for `frame-src` (see [Content Security Policy](./content-security-policy.md)), or that there is none |
| `{{cambiar_cookies}}` | How to change the choice of cookies. With a module that declares `providesCookieConsent()`, a link to its route `<module>.preferences` when it exists |
| `{{denunciar_contenido}}` | Where a message can be reported from the site, or nothing |

A list is whole or not shown: when a declaration throws, or an enabled module did not load, the page shows a sentence that says so and a warning is logged once a day (`site_labels:warned:`).

### Cookie consent in the browser

Before reading or writing a cookie that needs consent, a module's frontend asks the core's contract, a public entry of the [public frontend API](#public-frontend-api) (core ^3.19), never a global or an event of another module:

```typescript
import { computed } from 'vue';
import { hasCookieConsent } from '@/contracts/cookieConsent';

// Reactive: follows the banner registering after this component and the visitor changing their mind
const canRemember = computed(() => hasCookieConsent('preferences'));

if (hasCookieConsent('preferences')) {
    document.cookie = 'my_module_cookie=…; Max-Age=7776000; Path=/; SameSite=Lax';
}
```

- Without a cookie consent module on the page, or if it fails, the answer is no consent: the cookie is never written.
- `hasCookieConsent()` reads reactive state: a `computed`, a `watch` or a template that calls it runs again when consent changes, so no listener is needed (`watch(() => hasCookieConsent('preferences'), …)` for side effects).
- The cookie consent module is the provider: it calls `registerCookieConsentProvider({ hasConsent })` once its configuration is known and `notifyCookieConsentChanged()` after the visitor saves a choice. A later registration replaces the earlier one.
- **Withdrawing the provider (core#710).** `registerCookieConsentProvider()` returns the function that withdraws it: call it when the component that registered it unmounts (for example `onBeforeUnmount(unregister)`), or the provider would stay registered saying the banner is still waiting, with nobody left to answer it. Withdrawing tells readers and whoever waits (`hasCookieConsent()` goes back to no consent, `hasCookieConsentDecided()` to `false`), never runs the `onCookieConsentDecided()` listeners, and does nothing if a later registration already replaced this one (so it is safe to call twice, or from a stale component). A `whenConsentDecided()` that was waiting then behaves as if the provider had not registered yet: it resolves at once if the page declares no consent module any more, otherwise after `CONSENT_PROVIDER_TIMEOUT_MS`, or sooner if a provider registers again and the visitor answers. Providers that ignore the return value keep working as before.
- **Waiting for the banner (core#700).** A module that must not appear over the banner (pop-ups, overlays) calls `await whenConsentDecided()` from the same entry: it resolves at once when no module is the provider or the banner is not waiting for an answer, and otherwise when it stops waiting (the visitor accepts, rejects or saves preferences). `hasCookieConsentDecided()` (reactive) and `onCookieConsentDecided(listener)` (returns the unsubscribe function) are the lower-level pieces; the listener runs only after `notifyCookieConsentDecided()`, never after `notifyCookieConsentChanged()`. If the page declares a provider that never registers (its bundle failed), `whenConsentDecided()` gives up after `CONSENT_PROVIDER_TIMEOUT_MS` (20 s: the 15 s the core allows a lazy slot component to load, `SLOT_COMPONENT_TIMEOUT_MS`, plus 5 s) and resolves; once the provider has registered it waits with no limit. If the provider arrives after that, check `hasCookieConsentDecided()` again: a window opened in the meantime must close when it turns `false`. Pass `{ signal }` (an `AbortSignal`, for example aborted on unmount) to cancel the wait: the promise then rejects with the signal's reason, so catch it; without a signal it never rejects.
- **Declaring the provider.** The consent module overrides `ModuleServiceProvider::providesCookieConsent(): bool` (`true`; default `false`). The core shares it as the Inertia prop `cookieConsentModule` (`hasCookieConsentModule()` in the contract), for any enabled module whatever its name, so «no module» is told apart from «not loaded yet».
- **What the provider implements.** `hasDecided(): boolean` means «the banner is not waiting for an answer»: the visitor answered it, or it is not showing (for example its configuration did not arrive); it is not «a saved decision exists», or an active module without a banner would hold everyone back. Call `notifyCookieConsentChanged()` whenever its state changes (configuration arrived, banner shown or hidden; it is safe to call on every page visit) and `notifyCookieConsentDecided()` only when the visitor answers. A provider without `hasDecided()` is treated as decided (it cannot tell, so nothing waits for it).
- In Vitest the contract resolves to the core's source through the `@` alias of `defineModuleTestConfig`: register a provider in the test instead of faking globals.

## Announcing forum discussions

When someone starts a discussion in the forum linked to the site, the forum module dispatches the core event `App\Domain\Forum\Events\ForumDiscussionStarted` (the core release with core#475), once per discussion, only for discussions a guest can see and only for the tags its settings choose. It carries `discussionId`, `title`, `url` (absolute http(s)), `excerpt` (plain text, may be empty) and `tags` (names): no author and nothing personal. Its `sourceType` says who tells whether the discussion can still be announced when the message goes out, seconds or minutes later (see [Announced content](./announced-content.md)). A module that posts to external channels listens to it; neither side imports the other, and with no listener nothing happens.

```php
use App\Domain\Forum\Events\ForumDiscussionStarted;
use Illuminate\Support\Facades\Event;

Event::listen(ForumDiscussionStarted::class, AnnounceForumDiscussion::class);
```

## Announcing general surveys

When a general survey (one not about a module's record) opens and whoever made it asked to announce it, the surveys module dispatches the core event `App\Domain\Surveys\Events\GeneralSurveyOpened` (core ^3.30) once the opening has committed. A module that posts to external channels listens to it; neither side imports the other, and with no listener nothing happens.

```php
use App\Domain\Surveys\Events\GeneralSurveyOpened;
use Illuminate\Support\Facades\Event;

// In boot()
Event::listen(GeneralSurveyOpened::class, AnnounceGeneralSurvey::class);

final readonly class AnnounceGeneralSurvey
{
    public function handle(GeneralSurveyOpened $event): void
    {
        // $event->surveyId, $event->title, $event->description (?string), $event->isPoll,
        // $event->closesAt (?DateTimeImmutable, an instant), $event->url (absolute http(s))
    }
}
```

- It is dispatched only the first time the survey opens: reopening after a review does not announce it again.
- `url` is the survey's public link when it has one, otherwise the page that asks to sign in, where only the audience may answer.
- `sourceType` says who tells whether the survey can still be announced when the message goes out (see [Announced content](./announced-content.md)). Ask right before sending: it may have been closed meanwhile.
- It carries nothing personal (no author, no audience), so it can be posted publicly as it is. Show `closesAt` in the display timezone through `TimezoneServiceInterface`.

## Choosing the end survey in a subject's form

A module that offers survey subjects can let the panel form of each subject choose which survey goes out when it ends: its type's template (the default), another template, a survey of its own prepared from a template, or none. The module only adds the core's field (core ^3.31); the options and the stored choice belong to the surveys module, through `App\Application\Surveys\Contracts\SubjectEndSurveyChoiceInterface`. The core binds a default that offers nothing, so without the surveys module the field stays hidden.

```php
use App\Filament\Forms\Components\EndSurveyField;

// In the resource form, for a type the module offers as a survey subject
EndSurveyField::forSubject('example-thing'),

// When the type depends on the form
EndSurveyField::forSubject(fn (Get $get): string => filled($get('parent_id')) ? 'example-part' : 'example-thing'),
```

- The field saves itself once the record exists (on create, right after the record is created), so the pages need no hook. A form saved by hand, such as a relation manager with its own `save()`, calls `$this->form->model($record)->saveRelationships()` after saving the record.
- Saving the subject never fails because of it: someone who may not choose gets a warning and the type's survey is used, and a choice that can no longer change (the survey already went out) is shown disabled with the reason and a link to the survey.
- A subject the module does not offer as a survey subject yet (an unpublished event, say) can still keep a template or none; an own survey cannot be prepared for it, so its template to start from is kept instead and the field says so.
- Its fields (`end_survey`, `end_survey_base`) are not dehydrated, so they never reach the model.
- When the surveys module names its help guide (`EndSurveyChoiceDTO::$guideId`, core ^3.35), the field shows a «?» that opens it in a new tab, so the form being filled is kept. It only appears to who may see the guide.

## Linking a subject's page to its surveys

A subject's public page (a table, a tournament, an event…) can show a block with its surveys. The module asks `App\Application\Surveys\Contracts\SurveySubjectLinksInterface` (core ^3.29) for the signed-in person and renders what comes back; the core binds a default that answers with nothing, so without the surveys module the page shows nothing new.

```php
use App\Application\Surveys\Contracts\SurveySubjectLinksInterface;

$links = app(SurveySubjectLinksInterface::class)->forSubject('example-thing', $thing->id, auth()->id());

// $links->manageUrl: the subject's surveys page, only for whoever manages the subject
// $links->surveys: list<SurveyLinkDTO> with title, url and action (respond or view_results)
// $links->guideId: the help guide for this person (core ^3.35), or null
```

- Hide the block when `$links->isEmpty()`. The guide alone does not count as a link.
- Show `HelpLink` next to the block's title with `$links->guideId` when it is not null: the surveys module picks the guide for answering or for managing, so the page never names another module's guide. `HelpLink` already hides itself from who may not see it.

---

## Extending core functionality

Modules can extend core entities, Filament resources, and add new relationships without modifying core code.

### Dynamic model relationships

Add relationships to core models (Article, Event, Gallery, Photo, etc.) using `resolveRelationUsing()`:

```php
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use Modules\MyModule\Infrastructure\Persistence\Eloquent\Models\RegistrationModel;

public function register(): void
{
    parent::register();

    // IMPORTANT: Must be in register(), not boot()
    // Dynamic relationships must be registered before Filament boots
    EventModel::resolveRelationUsing('registrations', function (EventModel $model) {
        return $model->hasMany(RegistrationModel::class, 'event_id', 'id');
    });
}
```

**Important notes:**
- Must be called in `register()`, not `boot()` (Filament needs these before booting)
- The method is idempotent (safe to call multiple times)
- No foreign key constraints between module tables and core tables (use UUIDs)
- The relationship name becomes accessible as `$event->registrations`

**Real-world example:**

The event-registrations module adds a `registrations` relationship to `EventModel` to track user sign-ups for events.

### Extending Filament resources

Add RelationManagers to existing core Resources using the `HasExtendableRelations` trait:

```php
use App\Filament\Resources\EventResource;
use Livewire\Livewire;
use Modules\MyModule\Filament\RelationManagers\RegistrationsRelationManager;

public function boot(): void
{
    parent::boot();

    $this->registerLivewireComponents();
    $this->registerFilamentExtensions();
}

private function registerFilamentExtensions(): void
{
    // Check if the resource exists (core might not have it loaded)
    if (class_exists(EventResource::class)) {
        EventResource::extendRelations([
            RegistrationsRelationManager::class,
        ]);
    }
}

private function registerLivewireComponents(): void
{
    if (! class_exists(Livewire::class)) {
        return;
    }

    // Register the RelationManager as a Livewire component
    // Naming convention: modules.{module-name}.filament.relation-managers.{name}
    Livewire::component(
        'modules.my-module.filament.relation-managers.registrations-relation-manager',
        RegistrationsRelationManager::class
    );
}
```

**Key points:**
- Core resources that support extension use the `HasExtendableRelations` trait
- RelationManagers must be registered as Livewire components
- Use strict naming convention: `modules.{module-name}.filament.relation-managers.{kebab-case-name}`
- Check for class existence before extending (graceful degradation)

**Validation:**

The `HasExtendableRelations` trait automatically filters out RelationManagers whose relationships don't exist on the model. This prevents errors when a module is disabled but its RelationManager was cached.

### Extending Filament form sections

Add form sections to a core resource with the `HasExtendableFormSections` trait:

```php
use App\Filament\Resources\EventResource;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

private function registerFilamentExtensions(): void
{
    if (class_exists(EventResource::class)) {
        EventResource::extendFormSections([
            Section::make(__('my-module::labels.registration_settings'))
                ->schema([
                    Toggle::make('registration_enabled')
                        ->label(__('my-module::labels.allow_registration')),
                    TextInput::make('max_registrations')
                        ->numeric()
                        ->label(__('my-module::labels.capacity')),
                ]),
        ]);
    }
}
```

`EventResource` is the only core resource that uses `HasExtendableRelations` and `HasExtendableFormSections`.

---

## Domain events and listeners

Use domain events to decouple side effects from core business logic. Events represent things that have happened in your domain.

### Creating domain events

Domain events use Laravel's `Dispatchable` and `SerializesModels` traits:

```php
<?php

declare(strict_types=1);

namespace Modules\MyModule\Domain\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class RegistrationCreated
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly string $registrationId,
        public readonly string $eventId,
        public readonly string $userId,
    ) {}
}
```

**Scaffolding command:**
```bash
docker exec guildforge_app php artisan module:make-event my-module RegistrationCreated
```

### Creating event listeners

Listeners live in `Infrastructure\Listeners` and handle side effects when events occur.

**Synchronous listener** (default):

```php
<?php

declare(strict_types=1);

namespace Modules\MyModule\Infrastructure\Listeners;

use Modules\MyModule\Domain\Events\RegistrationCreated;
use Modules\MyModule\Notifications\RegistrationConfirmationNotification;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

final readonly class SendRegistrationConfirmation
{
    public function handle(RegistrationCreated $event): void
    {
        $user = UserModel::find($event->userId);

        if ($user !== null) {
            $user->notify(new RegistrationConfirmationNotification(
                $event->registrationId,
                $event->eventId
            ));
        }
    }
}
```

**Queued (async) listener:**

```php
<?php

declare(strict_types=1);

namespace Modules\MyModule\Infrastructure\Listeners;

use Modules\MyModule\Domain\Events\RegistrationCreated;
use Illuminate\Contracts\Queue\ShouldQueue;

final class ProcessHeavyTask implements ShouldQueue
{
    public function handle(RegistrationCreated $event): void
    {
        // Heavy processing logic
    }

    public function failed(RegistrationCreated $event, \Throwable $exception): void
    {
        report($exception);
    }
}
```

The queue workers of the development and production images only consume the default queue: leave `$queue` unset. A listener sent to another queue (`public string $queue = 'listeners';`) is never run.

Jobs your module queues while it is being enabled or updated (from its seeders, observers or listeners of `ModuleEnabled` / `ModuleUpdated`) are safe: the queue workers wait until the change ends and the ones started before it stop and start again with your module loaded, so the job is never unserialized without its class. Nothing to do in the module (core#624).

**Scaffolding commands:**
```bash
# Synchronous (default)
docker exec guildforge_app php artisan module:make-listener my-module SendRegistrationConfirmation --event=RegistrationCreated

# Queued (async)
docker exec guildforge_app php artisan module:make-listener my-module ProcessHeavyTask --event=RegistrationCreated --queued
```

### Creating notifications

Notifications use Laravel's notification system with i18n support:

```php
<?php

declare(strict_types=1);

namespace Modules\MyModule\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class RegistrationConfirmation extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $registrationId,
        public readonly string $eventId,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject(__('my-module::emails.registration_confirmation.subject'))
            ->greeting(__('my-module::emails.registration_confirmation.greeting'))
            ->line(__('my-module::emails.registration_confirmation.intro'));
    }
}
```

**Scaffolding command:**
```bash
docker exec guildforge_app php artisan module:make-notification my-module RegistrationConfirmation
```

### Registering event listeners

Register listeners in your ServiceProvider's `boot()` method:

```php
use Illuminate\Support\Facades\Event;
use Modules\MyModule\Domain\Events\RegistrationCreated;
use Modules\MyModule\Domain\Events\RegistrationCancelled;
use Modules\MyModule\Infrastructure\Listeners\SendRegistrationConfirmation;
use Modules\MyModule\Infrastructure\Listeners\NotifyEventOrganizer;
use Modules\MyModule\Infrastructure\Listeners\UpdateEventCapacity;

public function boot(): void
{
    parent::boot();

    $this->registerEventListeners();
}

private function registerEventListeners(): void
{
    Event::listen(RegistrationCreated::class, SendRegistrationConfirmation::class);
    Event::listen(RegistrationCreated::class, NotifyEventOrganizer::class);
    Event::listen(RegistrationCreated::class, UpdateEventCapacity::class);

    Event::listen(RegistrationCancelled::class, UpdateEventCapacity::class);
}
```

**Why use events and listeners?**
- **Decoupling**: The core domain logic doesn't know about email sending
- **Single responsibility**: Each listener has one job
- **Easy to extend**: Add new listeners without modifying existing code
- **Testable**: Mock events in tests

---

## State machine pattern

State machines ensure entities can only transition through valid states.

### Creating state enums

```php
<?php

declare(strict_types=1);

namespace Modules\MyModule\Domain\Enums;

enum RegistrationStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    case Attended = 'attended';
    case NoShow = 'no_show';

    /**
     * Determine if transition to new state is allowed.
     */
    public function canTransitionTo(self $newState): bool
    {
        return match($this) {
            self::Pending => in_array($newState, [self::Confirmed, self::Cancelled], true),
            self::Confirmed => in_array($newState, [self::Cancelled, self::Attended, self::NoShow], true),
            self::Cancelled => false, // Final state
            self::Attended => false,  // Final state
            self::NoShow => false,    // Final state
        };
    }

    /**
     * Get all valid next states from current state.
     *
     * @return array<self>
     */
    public function allowedTransitions(): array
    {
        return match($this) {
            self::Pending => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Cancelled, self::Attended, self::NoShow],
            self::Cancelled, self::Attended, self::NoShow => [],
        };
    }

    /**
     * Get translated label for the state.
     */
    public function label(): string
    {
        return match($this) {
            self::Pending => __('my-module::states.pending'),
            self::Confirmed => __('my-module::states.confirmed'),
            self::Cancelled => __('my-module::states.cancelled'),
            self::Attended => __('my-module::states.attended'),
            self::NoShow => __('my-module::states.no_show'),
        };
    }

    /**
     * Get CSS color class for badges.
     */
    public function color(): string
    {
        return match($this) {
            self::Pending => 'warning',
            self::Confirmed => 'success',
            self::Cancelled => 'danger',
            self::Attended => 'info',
            self::NoShow => 'gray',
        };
    }
}
```

**Scaffolding command:**
```bash
docker exec guildforge_app php artisan module:make-enum my-module RegistrationStatus
```

### Using state machines in entities

```php
use Modules\MyModule\Domain\Enums\RegistrationStatus;
use Modules\MyModule\Domain\Exceptions\InvalidStateTransitionException;

final class Registration
{
    public function __construct(
        private RegistrationId $id,
        private EventId $eventId,
        private UserId $userId,
        private RegistrationStatus $status,
    ) {}

    public function confirm(): void
    {
        $newStatus = RegistrationStatus::Confirmed;

        if (! $this->status->canTransitionTo($newStatus)) {
            throw InvalidStateTransitionException::fromTo(
                $this->status->value,
                $newStatus->value,
                'Cannot confirm registration in current state'
            );
        }

        $this->status = $newStatus;
    }

    public function cancel(): void
    {
        $newStatus = RegistrationStatus::Cancelled;

        if (! $this->status->canTransitionTo($newStatus)) {
            throw InvalidStateTransitionException::fromTo(
                $this->status->value,
                $newStatus->value,
                'Cannot cancel registration in current state'
            );
        }

        $this->status = $newStatus;
    }

    public function markAttended(): void
    {
        $newStatus = RegistrationStatus::Attended;

        if (! $this->status->canTransitionTo($newStatus)) {
            throw InvalidStateTransitionException::fromTo(
                $this->status->value,
                $newStatus->value,
                'Cannot mark as attended in current state'
            );
        }

        $this->status = $newStatus;
    }

    public function getStatus(): RegistrationStatus
    {
        return $this->status;
    }
}
```

**Benefits:**
- **Compile-time safety**: Invalid transitions are caught immediately
- **Self-documenting**: The enum shows all possible states and transitions
- **Easy to test**: Just test the transition logic in one place
- **Prevents invalid data**: No way to bypass validation

---

## Releasing a module

A module starts at `version` `0.0.0`; its first release is the one that sets `1.0.0` (raise `version` in `module.json` and push the `v1.0.0` tag).

Releases are built by the reusable workflow in the host repository, which `.github/workflows/release.yml` (written by `module:make`) calls when a `v*.*.*` tag is pushed. It validates `module.json`, runs the module's tests inside the host, builds the assets with `MODULE_STANDALONE_OUTPUT=true` and publishes the ZIP, its checksum and `module.json`. See [CI/CD for module distribution](../module-ci-cd.md).

To build the same ZIP locally, run `make module-zip` on the host and pick the module: it writes `dist/<name>-<version>.zip` and its `.sha256`.

---

## Quick reference

### Management commands

| Command | Description |
|---------|-------------|
| `module:list` | List all modules |
| `module:discover` | Register the modules found on disk |
| `module:enable {module}` | Enable a module (runs migrations and seeders the first time) |
| `module:enable {module} --migrate --seed` | Enable and run pending migrations and seeders |
| `module:disable {module} {--without-asking}` | Disable a module, saying first what it leaves pending; `--without-asking` does not ask it, for one that breaks or hangs when asked |
| `module:uninstall {module} {--without-asking} {--delete-data} {--force}` | Uninstall a disabled module, keeping its data unless `--delete-data`; `--without-asking` runs none of its code but the migrations that delete its data, for one that breaks or hangs when asked |
| `module:migrate {module}` | Run module migrations |
| `module:migrate {module} --rollback [--step=N]` | Roll back module migrations |
| `module:seed {module}` | Run the seeders that have not run yet |
| `module:publish-assets [module] [--all]` | Copy `resources/assets` to `public/modules/<name>` |
| `module:publish-build-assets` | Copy every module's `public/build` to `public/build/modules/<name>` |
| `module:build {module} [--all] [--force]` | Build Vue assets in the PHP process (needs Node there) |
| `module:check-updates [--force]` | Check GitHub for module updates (`--force` ignores the cache) |
| `module:update [name] [--all] [--dry-run] [--force]` | Update a module or all modules |
| `module:set-source {name} {owner/repo}` | Set the repository a module is updated from |
| `module:sync-from-image {path}` | Sync modules from the Docker image, keeping modules updated from a ZIP |

### Scaffolding commands

| Command | Description |
|---------|-------------|
| `module:make {name} [--display-name=] [--description=] [--author=] [--repository=]` | Create a module |
| `module:make-entity {module} {name} [--migration]` | Entity, ID value object, repository interface, model and repository |
| `module:make-controller {module} {name} [--resource\|--api\|--invokable]` | Controller |
| `module:make-request {module} {name}` | Form request |
| `module:make-service {module} {name} [--interface]` | Service |
| `module:make-dto {module} {name} [--response]` | DTO |
| `module:make-migration {module} {name} [--create=] [--table=]` | Migration |
| `module:make-test {module} {name} [--unit\|--dto\|--feature\|--filament]` | Test (`--unit` is the default) |
| `module:make-filament-resource {module} {name}` | Filament resource and policy |
| `module:make-relation-manager {module} {name} [--resource=]` | Filament RelationManager for a core resource |
| `module:make-widget {module} {name}` | Filament widget |
| `module:make-enum {module} {name}` | Enum |
| `module:make-event {module} {name}` | Domain event |
| `module:make-listener {module} {name} [--event=] [--queued]` | Event listener |
| `module:make-notification {module} {name}` | Notification |
| `module:make-vue-page {module} {name}` | Vue page and its types |
| `module:make-vue-component {module} {name}` | Vue component |

### ServiceProvider methods

| Method | Returns | Description |
|--------|---------|-------------|
| `moduleName()` | `string` | Kebab-case module name (abstract, required) |
| `registerPermissions()` | `PermissionDTO[]` | Module permissions |
| `registerNavigation()` | `NavigationItemDTO[]` | Panel navigation items (never copied into the public menu) |
| `registerRoutes()` | `ModuleRouteDTO[]` | Public pages offered in the menu editor |
| `registerPagePrefixes()` | `PagePrefixDTO[]` | Inertia page prefixes of the module |
| `registerSlots()` | `SlotRegistrationDTO[]` | Slot component registrations |
| `registerCalendarSources()` | `class-string<CalendarEntrySourceInterface>[]` | Sources of public calendar entries; fill `details` with `description`, `location`, `imagePublicId` and `meta` rows (`icon`, `label`, `value`, translated) so the detail panel is as complete as an event's, and `parent` for an entry that hangs from another one (see [Calendar sources](./calendar.md)) |
| `registerCalendarAttendanceSources()` | `class-string<CalendarAttendanceSourceInterface>[]` | Which public calendar entries each person is confirmed in or runs, for their personal calendar; core ≥ 3.38 (see [Calendar sources](./calendar.md#the-personal-calendar)) |
| `registerSearchSources()` | `class-string<IndexedSearchSourceInterface>[]` | Indexed sources of the site search; types prefixed with the module (see [Search sources](./search-sources.md)) |
| `registerMediaSources()` | `class-string<MediaUsageSourceInterface>[]` | Sources of the panel media library: which records use stored files and which folders the module claims; types prefixed with the module (see [Media sources](./media-sources.md)) |
| `registerEditorTextSources()` | `class-string<EditorTextSourceInterface>[]` | Texts written with a rich editor, whose old local images the core moves to the media storage; types prefixed with the module (see [Editor images](./editor-images.md)) |
| `registerRealtimeChannels()` | `class-string<RealtimeChannelInterface>[]` | Private real-time channels; names start with the module, every subscription is checked on the server and fails closed (see [Real time](./realtime.md)) |
| `registerUsageEvents()` | `UsageEventDefinitionDTO[]` | Usage events the module sends to analytics; names `<module>.<thing>.<verb>`, properties of closed values, counts or yes/no, nothing undeclared leaves (see [Usage events](./usage-events.md)) |
| `publicMiddleware()` | `class-string[]` | Middleware of the module's own namespace that never refuse a guest (a banner pushed to the `web` group, say), so pages behind them can still carry a heatmap; empty by default, anything else is ignored with a warning (see [Analytics](../analytics.md#heatmaps)) |
| `registerSiteBlocks()` | `class-string<SiteBlockInterface>[]` | Blocks the administration places in the footer and inside popups; keys start with the module, settings only flat fields, drawing fails closed (see [Site blocks](./site-blocks.md)) |
| `registerProfileSections()` | `class-string<ProfileSectionInterface>[]` | Sections of the members' public profiles (main or aside column); keys start with the module, decided for the person viewing, drawing fails closed (see [Profile sections](./profile-sections.md)) |
| `registerProfileStats()` | `class-string<ProfileStatInterface>[]` | Counters of the public profiles, apart from the sections; counted for the person viewing, `null` rather than a misleading 0 (see [Profile sections](./profile-sections.md#stats)) |
| `registerProfileBadgeSources()` | `class-string<ProfileBadgeSourceInterface>[]` | Featured badges of the public profiles (at most three per account), asked once per page for every visible author; badge keys start with the module, each badge checked and failing closed (see [Profile sections](./profile-sections.md#badges)) |
| `registerSurveySubjectSources()` | `class-string<SurveySubjectSourceInterface>[]` | Records the surveys module can survey (tables, tournaments…) |
| `registerActivitySources()` | `class-string<ActivitySourceInterface>[]` | Who took part in the module's things and how, for the achievements module; types start with the module, only what any signed-in member can know exists, read by consumers through a reader that fails closed (see [Activity sources](./activity-sources.md)) |
| `registerPersonalDataSources()` | `class-string<PersonalDataSourceInterface>[]` | What the module keeps about people, to hand it over and erase it; keys start with the module, read by consumers through a reader that fails closed as a whole (see [Personal data sources](./personal-data.md)) |
| `registerPrivacyPolicyPieces()` | `class-string<PrivacyPolicyPiecesInterface>[]` | What the module says in the privacy policy about what it keeps: uses, categories, retention, recipients, transfers, what happens when somebody leaves and the phrases it adds to the core's lists. A single invalid part makes the module unreadable (see [Privacy policy pieces](./privacy-policy-pieces.md)) |
| `keepsNoPersonalData()` | `bool` (`false`) | Return `true` only when the module keeps nothing about people and offers no personal data source; until then it is named as undeclared in every export and erasure (see [Personal data sources](./personal-data.md#failing-closed)) |
| `warningsBeforeRemoval(ModuleRemoval)` | `string[]` | What the module leaves pending or takes with it, said before turning it off or uninstalling it; asked of a module that is off too, only warns (see [Warning before a module stops running](#warning-before-a-module-stops-running)) |
| `registerPaymentSources()` | `class-string<PaymentSourceInterface>[]` | The payments the module received, for the treasury module; types start with the module, a payment never says who paid it, `withdrawn` is the only sign of an annulment, read by consumers through a reader that fails closed (see [Payment sources](./payment-sources.md)) |
| `registerEventParticipantSources()` | `class-string<EventParticipantSourceInterface>[]` | Who takes part in an event through the module (registrations, players and directors of its tables), read by consumers through `EventParticipantsInterface`, which joins every source and fails closed (see [Event participants](./event-participants.md)) |
| `registerPeriodActivitySources()` | `class-string<PeriodActivitySourceInterface>[]` | The activities the association held through the module in a period, asked by date for reports; types start with the module, nothing in draft or cancelled, read by consumers through `PeriodActivitiesInterface`, which fails closed per source; it hands over account ids to work out figures with, and only the figures may be shown or stored (see [Period activities](./period-activities.md)) |
| `registerPeriodTotalsSources()` | `class-string<PeriodTotalsSourceInterface>[]` | How much there was of what the module keeps in a period, for reports: a key, a name and a number, and nothing else. Types start with the module, an empty period gives zeros, what cannot be worked out is an exception. Read by consumers through `PeriodTotalsInterface`, which fails closed per source (see [Period totals](./period-totals.md)) |
| `registerAnnouncedContentSources()` | `class-string<AnnouncedContentSourceInterface>[]` | Whether something the module announced can still be announced; types start with the module and go in the event that announces it, asked by senders through `AnnouncedContentInterface`, which fails closed (see [Announced content](./announced-content.md)) |
| `registerMailSubjectTitleSources()` | `class-string<MailSubjectTitleSourceInterface>[]` | What the things the module tells people about are called now, for the list of what each person muted; one per type of its mail subjects, only the titles the account may read (see [Mail categories](./mail-categories.md#saying-what-a-muted-thing-is-called-now)) |
| `registerNamedPeopleSources()` | `class-string<NamedPeopleSourceInterface>[]` | Which records of the module still are somebody, one per type its notices name (`PersonReference::of()`), so a notice stored while the person is being erased does not keep their name; optional (see [Site notifications](./site-notifications.md#notices-that-name-people)) |
| `registerFeeScheduleProvider()` | `class-string<FeeScheduleProviderInterface>\|null` | The fees in force, for the transparency portal and other consumers; one module at most (with two, neither counts), read through `FeeScheduleInterface`, which fails closed (see [Fee schedule](./fee-schedule.md)) |
| `registerReceivedGrantsProvider()` | `class-string<ReceivedGrantsProviderInterface>\|null` | The grants the association has been awarded, for the transparency portal and other consumers; one module at most (with two, neither counts), read through `ReceivedGrantsInterface`, which fails closed, and never published without a person deciding it (see [Received grants](./received-grants.md)) |
| `registerAssociationMemberCountProvider()` | `class-string<AssociationMemberCountProviderInterface>\|null` | How many members the module's members register holds now, with or without an account; one module at most, read by consumers through `AssociationMemberCountInterface`, which counts the association member role's holders when no module offers it and fails closed when the provider does (see [Association member count](./association-member-count.md)) |
| `registerAssociationMemberHistoryProvider()` | `class-string<AssociationMemberHistoryProviderInterface>\|null` | Which accounts the module's members register held as members on a day, and who joined and left in a period; offered with the count above, one module at most, read by consumers through `AssociationMemberHistoryInterface`, which checks the answer and fails closed (see [Association member history](./association-member-history.md)) |
| `registerBots()` | `class-string<BotInterface>[]` | Accounts that are not people and act for the site; keys start with the module, hidden from every account query, asked for with `BotsInterface::id()` (see [Bots](./bots.md)) |
| `registerConversationContexts()` | `class-string<ConversationContextInterface>[]` | Things people may talk about privately («a request to join a campaign»); types start with the module, one conversation per thing kept and drawn by the core (see [Private messaging](./messaging.md)) |
| `registerConversationParties()` | `class-string<ConversationPartyInterface>[]` | Groups of accounts that take part in those conversations as one, members read at each moment (see [Private messaging](./messaging.md)) |
| `registerPublicationSources()` | `class-string<PublicationSourceInterface>[]` | Published records other modules may announce elsewhere (see [Publication sources](./publications.md)) |
| `registerLinkableRecordSources()` | `class-string<LinkableRecordSourceInterface>[]` | Records other modules may link their data to, as each viewer may see them; `find()` returns `null` for what the viewer may not see (see [Linkable records](./linkable-records.md)) |
| `registerEventProposalRequests()` | `class-string<EventProposalRequestInterface>[]` | Requests added to event proposals made from the web; keys prefixed with the module, values checked by the core and applied on approval (see [Event proposal requests](./proposal-requests.md)) |
| `registerRegistrationFields()` | `class-string<RegistrationFieldInterface>[]` | Optional checkboxes added to the registration form, always unticked; keys prefixed with the module, values checked by the core and announced with `RegistrationFieldsSubmitted` once the account exists (see [Registration fields](./registration-fields.md)) |
| `registerKnowledgeCapabilities()` | `class-string<KnowledgeCapabilityInterface>[]` | Capabilities that guide conditions can ask about (see [Writing knowledge guides](./knowledge-guides.md)) |
| `registerMailCategories()` | `MailCategoryDTO[]` | Categories of the module's mail, which people turn off in their profile when optional; keys prefixed with the module (see [Mail categories](./mail-categories.md)) |
| `registerEditableMails()` | `class-string<EditableMailInterface>[]` | Mails whose subject, text, sign-off and buttons the association may change from the panel; keys prefixed with the module (see [Editable mails](./editable-mails.md)) |
| `registerPolicies()` | `array<class-string, class-string>` | Model to policy mappings |
| `registerFilamentPages()` | `class-string<Page>[]` | Filament pages |
| `registerFilamentWidgets()` | `class-string<Widget>[]` | Dashboard widgets (optional method, not declared on the base class) |
| `getSettingsPage()` | `class-string<Page>\|null` | The module's settings page in the «Configuración» cluster (see [Where settings are edited](#where-settings-are-edited-core--the-release-with-666)) |
| `getSettingsSchema()` | `Filament\Schemas\Components\Component[]` | Form schema of the generic module settings page, ignored once `getSettingsPage()` declares a page |
| `onEnable()`, `onDisable()` | `void` | Declared, but never called by the core |
