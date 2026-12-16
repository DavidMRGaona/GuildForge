<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * What the search page tells usage analytics (core#944): the tab and a term that passes the rule of
 * the searches without results; never the query as typed.
 */
final class SearchUsageTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_search_carries_its_scope_and_a_normalized_term(): void
    {
        $this->get('/buscar?q='.rawurlencode('  Torneo   DE Dragones '))->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('usage', ['scope' => 'all', 'term' => 'torneo de dragones']),
        );
    }

    public function test_the_scope_is_the_tab_searched(): void
    {
        $this->get('/buscar?q=dragones&tipo=articles')->assertInertia(
            fn (Assert $page) => $page->where('usage.scope', 'articles'),
        );
    }

    public function test_a_term_with_an_at_sign_is_never_sent(): void
    {
        $this->get('/buscar?q='.rawurlencode('ana@example.org'))->assertInertia(
            fn (Assert $page) => $page->where('usage', ['scope' => 'all', 'term' => null]),
        );
    }

    public function test_a_term_with_many_digits_is_never_sent(): void
    {
        $this->get('/buscar?q='.rawurlencode('600123456'))->assertInertia(
            fn (Assert $page) => $page->where('usage.term', null)->where('usage.scope', 'all'),
        );
    }

    public function test_a_long_term_is_cut(): void
    {
        $this->get('/buscar?q='.rawurlencode(str_repeat('dragon ', 12)))->assertInertia(
            fn (Assert $page) => $page->where('usage.term', fn ($term): bool => is_string($term) && mb_strlen($term) <= 50),
        );
    }

    public function test_nothing_without_a_query_or_with_one_too_short(): void
    {
        $this->get('/buscar')->assertInertia(fn (Assert $page) => $page->where('usage', null));
        $this->get('/buscar?q=a')->assertInertia(fn (Assert $page) => $page->where('usage', null));
    }

    public function test_a_later_page_is_not_a_new_search(): void
    {
        $this->get('/buscar?q=dragones&pagina=2')->assertInertia(fn (Assert $page) => $page->where('usage', null));
    }
}
