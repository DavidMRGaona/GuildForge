# Search sources

The site search (`/buscar` and the suggestions panel in the header) finds events, articles, galleries, public profiles, help guides and whatever the enabled modules offer. This page explains how a module makes its records searchable. For the rest of the module SDK, see the [module development guide](./README.md).

## How it works

- Modules only register **indexed sources**. The core copies each record a source offers into a search document (table of stored documents, mirrored to Meilisearch when it is configured) and searches those documents.
- The help guides are searched by the core itself, filtered by what the signed-in user may see. A module never needs to care about them.
- The core sources (`EventSearchSource`, `ArticleSearchSource`, `GallerySearchSource` and `ProfileSearchSource` in `app/Infrastructure/Search/Sources/`) follow exactly the rules below and are the best examples.
- `PageSearchSource` (type `pages`, core ≥ the release with #985) covers the fixed pages edited in the panel settings: «Sobre nosotros» (id `about`, `/nosotros`) and each published legal page (id = its slug, `/{slug}`). They are settings rows, not records, so the document is read from `AboutPageServiceInterface` and `LegalPageServiceInterface` (what is found is what the page shows, placeholders filled, HTML turned into plain text) and `RefreshPageSearchDocumentsObserver` refreshes it when one of the settings that feed it is saved or deleted (about texts, `legal_<page>_content|published`, `legal_entity_*` for every legal page). An unpublished legal page has no document, so the refresh takes it out. Every page is public. On an existing site run `php artisan search:sync --type=pages` once after deploying.
- A search never answers 500 because of the engine or of one source: a failing source is logged and skipped, and Meilisearch falls back to the database engine.

Requirement: set `requires.core` in `module.json` to the core release that introduces search sources (3.36.0), for instance `^3.36`. An older core does not know `registerSearchSources()` and the module would silently not be searchable.

## The contract

A source implements `App\Application\Search\Contracts\IndexedSearchSourceInterface`:

| Method | Returns |
|--------|---------|
| `type()` | Stable identifier of the kind of record, prefixed with the module (`<module>.<things>`, such as `gametables.tables`) and unique across every source. Stored with each document: never rename it |
| `label()` | Plural, user-facing name of the group («Partidas»), translated |
| `itemLabel()` | Singular name of one record («Partida»), translated |
| `pastLabel()` | Tag for records that are over («Pasada»), or `null` when the type has no such notion |
| `document(string $id)` | The `SearchDocumentDTO` of one record, or `null` when it must not be searchable |
| `documents()` | Every searchable record, as an `iterable<SearchDocumentDTO>` |

Prefix the type with the module: the registry keeps the first source registered for a type and skips (and logs) any later one, and modules register before the core. A module type called `events` would take the place of the core events, and two modules using `tables` would hide one another. The prefix also keeps the type readable in `search:sync --type` and in the logs.

`SearchDocumentDTO` carries `id` (the record's key, a string of at most 100 characters: a longer one throws), `title` and `url` (both required: an empty one throws), `body` (plain text), and optionally `keywords`, `meta` (a short line such as the venue), `imagePublicId`, `startsAt`, `endsAt`, `publishedAt`, `finished`, `audience` and `locale`.

- Dates are `DateTimeImmutable` instants. A result is past when its `endsAt` (its `startsAt` when it has no end) is before the moment of the search: this is worked out when searching, not when indexing, so a record becomes past without being reindexed. Give the dates and let them do the work.
- Set `finished` only for records that are over by status rather than by date, such as a completed campaign or a closed tournament whose dates are still ahead. Never set it from a date comparison: the document would keep the value it had when it was indexed.
- Upcoming results have an advantage, not a barrier: at the same relevance they come before past ones (with Meilisearch, past results weigh half), but a past result that matches much better can still come first.
- Turn rich text into plain text before it goes into `body` (`App\Infrastructure\Search\Support\PlainText::from()` is available to code inside the core; a module strips tags itself).
- `audience` is `SearchAudience::Public` (default), `Authenticated` (any signed-in user) or `Members` (association members). The core filters by the visitor's audiences; a visitor never receives a document above their level.

## Visibility rules

1. **Copy the visibility rule of the public listing, not of the detail page.** A document exists only if the record shows up in the public listing for the audience you give it. A detail page that opens by direct link (an unlisted or finished record) is not a reason to index it.
2. **Cancelled and draft content returns `null` from `document()`** and is left out of `documents()`. A cancelled record must never be searchable, even for its owner.
3. **Ids that are not valid for the source return `null`.** `document()` receives whatever the indexer queued; with PostgreSQL a malformed uuid in a query throws, so check the shape first (the core sources use `Str::isUuid()`).
4. **`documents()` must chunk.** It runs on every full rebuild: use `lazyById()` or `chunkById()` and `yield` one document at a time, and eager-load what `toDocument()` reads to avoid N+1 queries.
5. Build the URL with `route()` so it is the one a visitor would use, and keep it relative (`route($name, $parameters, false)`): the stored document must not depend on the host that indexed it (a queue worker or a console command may not know the site's address).

## Keeping the index up to date

A document is rewritten only when someone asks for it. Inject `App\Application\Search\Services\SearchIndexerInterface` (or `resolve()` it in an observer) and call:

- `refresh($type, $id)` after a record is created or updated;
- `forget($type, $id)` after it is deleted.

Both queue the work for when the current transaction commits and never throw, so they are safe inside a save. `refresh()` is also the right call when the record becomes hidden (unpublished, cancelled): the document is removed if `document()` returns `null`.

Use an Eloquent observer or call the indexer explicitly from your service. Also refresh after changes that do not touch the record's own row but feed its document: tag syncs, pivot changes and child rows (the core refreshes a gallery when one of its photos changes).

To rebuild by hand:

```bash
php artisan search:sync               # every type
php artisan search:sync --type=mymodule.tables # one type
```

`search:sync` also runs when a module is enabled, disabled, updated or uninstalled, so a module's documents appear and disappear with it. The stored query counters are pruned daily by `search:prune-metrics`.

## Checking results when they are read

The stored documents are rewritten by a queued job, so between a write and that job a record that has just become hidden (unpublished, hidden by moderation, moved somewhere more private) can still show up with its stored text. A source closes that gap by also implementing `App\Application\Search\Contracts\ChecksSearchHits` (optional, core ≥ the release with #533; the core sources do):

```php
/**
 * @param  non-empty-list<string>  $ids  ids given by document() and documents(), of this source's type
 * @return list<string>  the ids the person may still see
 */
public function visibleSearchHits(array $ids, ?object $user): array;
```

- **When it is called.** Every time results are read, by both engines (Meilisearch and the database one it falls back to), so `/buscar`, the header panel and any module that uses `SiteSearchInterface` get it. It is called once per page and type, with every id of that type on the page and the person searching (`null` for a guest).
- **One query.** Answer with a single query over all the ids (`whereKey($ids)` plus the rule of `document()`), never one per id: it runs on every search.
- **It only takes away.** Ids you did not receive are ignored; return the subset that is still visible. Ids that are not valid for the source (a malformed uuid) are simply left out, without querying.
- **It fails closed.** If it throws, or answers with something that is not a list, no result of the type is shown on that page and the core logs an error. Make it as reliable as `document()`.
- **Pages and counts.** Only the rows of the page are checked: the engine's offsets stay as they are, so a page may come back shorter, and the counts of the type and the total lose just the rows taken away. The next page carries on where the engine left off, without repeating or skipping results. When every row of a `/buscar` page is taken away, the results page goes on to the next ones (at most three) and shows the first that has rows.
- **The audience decides the counts.** The counts per type, the totals and the suggestions' total come from the engine, which filters by audience alone; the check only sees the rows of the page shown. So a document's `audience` must match exactly who may find it, never something wider: `ChecksSearchHits` only covers the lag of the index. A per-person rule narrower than the audience would still be counted in other tabs, in «Todo» past its first page and in the suggestions, and would tell the person that such a result exists.
- **Keep refreshing.** This does not replace `refresh()`/`forget()`: the check hides a stale row, the refresh rewrites it (and the counts are exact again once it has run).

Use the same rule as `document()`, ideally the same query (the core sources share one `searchable()` query between `document()`, `documents()` and the check). If it depends on things that can change outside the record (a category becoming more private, a module that is no longer enabled), the check is also what keeps the results right until the queued refresh runs.

```php
use App\Application\Search\Contracts\ChecksSearchHits;

final class TableSearchSource implements ChecksSearchHits, IndexedSearchSourceInterface
{
    // ...

    public function visibleSearchHits(array $ids, ?object $user): array
    {
        $uuids = array_values(array_filter($ids, Str::isUuid(...)));
        if ($uuids === []) {
            return [];
        }

        return $this->listed()->whereKey($uuids)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
    }
}
```

## Withholding a stale snippet

Sometimes a result must stay visible while part of its stored text must not: a forum topic whose opening post moderation has just hidden is still listed, but until the queued refresh rewrites its document, the stored body (and the snippet built from it) still holds the hidden text. A source covers that by implementing `App\Application\Search\Contracts\WithholdsSearchSnippets` (optional, core ≥ the release with #550, independent from `ChecksSearchHits`):

```php
/**
 * @param  non-empty-list<string>  $ids  ids given by document() and documents(), of this source's type
 * @return list<string>  the ids whose stored text must not be shown
 */
public function staleSearchSnippets(array $ids, ?object $user): array;
```

- **What it changes.** Those results keep their title, link, meta, image and dates, and come with an empty snippet (`/buscar` and the header panel then show the title alone). Counts, totals and paging do not change. The meta line is still shown: keep anything that can be hidden out of `meta`.
- **When it is called.** By both engines, once per page and type, with the ids of that type still on the page (after `visibleSearchHits()`, when the source has it too: a result already taken away is not asked about). One query over all the ids, as for the visibility check.
- **It only takes away.** Ids you did not receive are ignored.
- **It fails closed.** If it throws, or answers with something that is not a list, every result of the type on that page comes without a snippet and the core logs an error. The results themselves stay.
- **A match on the hidden text.** A result that only matched through the stale text still shows, with its title only, until the refresh runs. If that would already reveal too much, take the result away with `visibleSearchHits()` instead.

```php
use App\Application\Search\Contracts\WithholdsSearchSnippets;

final class TopicSearchSource implements ChecksSearchHits, IndexedSearchSourceInterface, WithholdsSearchSnippets
{
    // ...

    public function staleSearchSnippets(array $ids, ?object $user): array
    {
        $uuids = array_values(array_filter($ids, Str::isUuid(...)));
        if ($uuids === []) {
            return [];
        }

        // Topics whose opening post is hidden: the stored body no longer matches document()
        return $this->listed()->whereKey($uuids)->whereHas('openingPost', fn ($post) => $post->hidden())
            ->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
    }
}
```

## Public profiles

The core's `ProfileSearchSource` (type `profiles`, core ≥ the release with #984) makes public profiles (`/miembros/{handle}`) searchable with the profile page's own rule:

- **What is stored.** The public name (`display_name`) as the title and the address as the keywords, nothing else: never the account name, the email, «Sobre mí», the avatar or the banner. The body is empty, so a snippet only ever shows the address.
- **Which profiles.** Only a profile row whose account has a public name, is neither deactivated nor anonymized, and whose visibility is not `hidden`. Bots have no profile.
- **Audience.** Exactly the profile page's rule, so counts and totals never reveal a profile: `public` → `SearchAudience::Public`; `members` → `SearchAudience::Authenticated` (signed in, no email left to verify); `association` → `SearchAudience::Members` (the same, and an association member). Every result is still checked again when it is read.
- **Check.** `visibleSearchHits()` reads the rows and their accounts in two queries whatever the number of ids, and keeps what `ProfileAccessRule::visibleAmong()` lets the person searching see. A viewer check that throws hides the profiles that need it (fails closed); an `association` profile is only found by association members, as on the page. The person's own profile comes out as any other one: a hidden own profile is never found, not even by its owner, and neither is an own `association` profile by an owner who is not an association member.
- **Refresh.** Creating or deleting the profile row, or a new visibility or address, refreshes it (the bio, banner and layout are not in the document, so saving them queues nothing); so does the account when its public name changes, when it is anonymized, deactivated, restored or deleted for good (`ProfileAccountSearchObserver`). The association membership of the person searching is never stored: the audiences and the check read it when searching, so somebody who stops being an association member stops finding `association` profiles at once.

## Example

```php
<?php

declare(strict_types=1);

namespace Modules\MyModule\Search;

use App\Application\Search\Contracts\IndexedSearchSourceInterface;
use App\Application\Search\DTOs\SearchDocumentDTO;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\MyModule\Models\TableModel;

final class TableSearchSource implements IndexedSearchSourceInterface
{
    public function type(): string
    {
        return 'mymodule.tables';
    }

    public function label(): string
    {
        return __('my-module::search.label');
    }

    public function itemLabel(): string
    {
        return __('my-module::search.item');
    }

    public function pastLabel(): ?string
    {
        return __('my-module::search.past');
    }

    public function document(string $id): ?SearchDocumentDTO
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $table = $this->listed()->whereKey($id)->first();

        return $table instanceof TableModel ? $this->toDocument($table) : null;
    }

    public function documents(): iterable
    {
        foreach ($this->listed()->lazyById(200) as $table) {
            yield $this->toDocument($table);
        }
    }

    // The same conditions as the public listing (open and closed tables); cancelled and draft tables are not in it
    private function listed(): Builder
    {
        return TableModel::query()->whereIn('status', ['published', 'closed']);
    }

    private function toDocument(TableModel $table): SearchDocumentDTO
    {
        return new SearchDocumentDTO(
            id: (string) $table->getKey(),
            title: $table->title,
            body: strip_tags($table->description),
            url: route('my-module.tables.show', $table->slug, false),
            startsAt: $table->starts_at->toImmutable(),
            endsAt: $table->ends_at->toImmutable(),
            // Over by status (a table closed early); being over by date comes from the dates above
            finished: $table->status === 'closed',
        );
    }
}
```

Register it in the module's service provider; the core registers it when the module loads:

```php
public function registerSearchSources(): array
{
    return [TableSearchSource::class];
}
```

Keep it current from the provider's `boot()`:

```php
use App\Application\Search\Services\SearchIndexerInterface;

TableModel::saved(fn (TableModel $table) => resolve(SearchIndexerInterface::class)->refresh('mymodule.tables', (string) $table->getKey()));
TableModel::deleted(fn (TableModel $table) => resolve(SearchIndexerInterface::class)->forget('mymodule.tables', (string) $table->getKey()));
```
