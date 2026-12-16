# Usage events

Modules take part in the site's usage analytics ([docs/analytics.md](../analytics.md)) from the browser with `trackUsage()` and `trackFilter()` (`@/utils/analytics`, public API). Nothing here is sent while analytics is off, the page is excluded, the person asks not to be tracked or someone is impersonating.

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
