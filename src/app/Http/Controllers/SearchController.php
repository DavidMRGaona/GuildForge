<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\Search\DTOs\SiteSearchResultDTO;
use App\Application\Search\Services\SearchMetricsServiceInterface;
use App\Application\Seo\DTOs\SeoPageDTO;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Http\Requests\SearchRequest;
use App\Http\Resources\SiteSearchHitResource;
use App\Http\Search\SiteSearchRunner;
use App\Infrastructure\Analytics\AnalyticsSearchTerm;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class SearchController extends Controller
{
    public const int PER_PAGE = 20;

    /** Empty pages gone past in one request before answering with an empty one (and "show more"). */
    public const int MAX_EMPTY_PAGES_SKIPPED = 3;

    public function __construct(
        private readonly SiteSearchRunner $search,
        private readonly SearchMetricsServiceInterface $metrics,
        private readonly SeoMetadataFactoryInterface $seo,
    ) {}

    public function __invoke(SearchRequest $request): Response
    {
        $query = $request->searchQuery();
        $page = $request->page();

        if ($query === '' || $request->isQueryTooShort()) {
            return $this->render($query, $page, error: $request->isQueryTooShort() ? 'minChars' : null);
        }

        $firstPage = $page === 1;
        $outcome = $this->search->run($query, $request->user(), $request->tab(), ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        // Only a real search of every tab counts: not a later page, not a tab, not a failure
        if ($outcome->result->total === 0 && $page === 1 && $outcome->type === null && ! $outcome->failed) {
            $this->metrics->recordMiss($query);
        }

        // A page whose rows the sources all took away (stale documents) would end the list with more to come:
        // go on to the next ones, and answer with the page actually shown so "show more" carries on from it
        for ($skipped = 0; $skipped < self::MAX_EMPTY_PAGES_SKIPPED && $outcome->result->hits === [] && $this->hasMore($page, $outcome->result); $skipped++) {
            $page++;
            $outcome = $this->search->run($query, $request->user(), $request->tab(), ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        }

        $result = $outcome->result;

        return $this->render(
            $query,
            $page,
            type: $outcome->type,
            tabs: $outcome->tabs((string) __('search.tabs.all')),
            results: SiteSearchHitResource::rows($result->hits, $outcome->labels),
            total: $result->total,
            hasMore: $this->hasMore($page, $result),
            usage: $firstPage && ! $outcome->failed && ! $this->isReload($request) ? $this->usage($query, $outcome->type) : null,
        );
    }

    /**
     * What usage analytics may say about this search (core#944): the tab searched (`all` or the type's
     * key, never anything typed) and the term only when it passes the rule of the searches without
     * results. The browser adds the size of the answer and of the query.
     *
     * `id` is new for every answer, so the browser counts a search once: Back and Forward restore the
     * page with the same one.
     *
     * @return array{id: string, scope: string, term: string|null}
     */
    private function usage(string $query, ?string $type): array
    {
        return ['id' => Str::random(16), 'scope' => $type ?? 'all', 'term' => AnalyticsSearchTerm::from($query)];
    }

    /**
     * Whether the browser is reloading the page it already shows (F5 sends `Cache-Control: max-age=0`
     * or `no-cache` with the document request; a link or a visit of Inertia never does). A reload is
     * not a new search.
     */
    private function isReload(SearchRequest $request): bool
    {
        if ($request->header('X-Inertia') !== null) {
            return false;
        }

        $control = strtolower((string) $request->header('Cache-Control'));

        return str_contains($control, 'max-age=0') || str_contains($control, 'no-cache');
    }

    /**
     * Whether a later page has results; the engine pages no further than the last page the request accepts.
     */
    private function hasMore(int $page, SiteSearchResultDTO $result): bool
    {
        return $page < SearchRequest::MAX_PAGE && ($page - 1) * self::PER_PAGE + count($result->hits) < $result->total;
    }

    /**
     * @param  list<array{key: string|null, label: string, count: int}>  $tabs
     * @param  list<array<string, mixed>>  $results
     * @param  array{id: string, scope: string, term: string|null}|null  $usage
     */
    private function render(
        string $query,
        int $page,
        ?string $type = null,
        array $tabs = [],
        array $results = [],
        int $total = 0,
        bool $hasMore = false,
        ?string $error = null,
        ?array $usage = null,
    ): Response {
        return Inertia::render('Search/Index', [
            'query' => $query,
            'type' => $type,
            'tabs' => $tabs,
            // The next page is appended to what the page already shows; a new query or tab resets it
            // Matched on the URL, so a row the next page repeats (the index changed in between) replaces
            // the one already shown instead of appearing twice
            'results' => Inertia::merge($results)->matchOn('url'),
            'total' => $total,
            'page' => $page,
            'hasMore' => $hasMore,
            'error' => $error,
            // For usage analytics only (core#944): null for a later page, a failure or no search
            'usage' => $usage,
            // Internal search results are not worth indexing
            'seo' => $this->seo->forPage(new SeoPageDTO(
                title: (string) __('seo.titles.search'),
                noindex: true,
            ))->toArray(),
        ]);
    }
}
