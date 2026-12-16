<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Application\Analytics\DTOs\UsageFilterDTO;
use App\Application\Analytics\Services\UsageFilterRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\TestCase;

/**
 * The filters a page declares reach the browser inside its `analytics` prop (core#944): only that
 * page's, only while it is measured.
 */
final class UsageFiltersPropTest extends TestCase
{
    use EnablesAnalytics;
    use LazilyRefreshDatabase;

    public function test_the_events_page_carries_the_slugs_of_its_tags(): void
    {
        $this->enableAnalytics();
        TagModel::factory()->forEvents()->create(['name' => 'Torneo', 'slug' => 'torneo']);
        TagModel::factory()->forEvents()->create(['name' => 'Campaña', 'slug' => 'campana']);
        TagModel::factory()->forArticles()->create(['name' => 'Noticias', 'slug' => 'noticias']);

        $this->get('/eventos')->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->component('Events/Index')
                ->has('analytics.filters.tag', 2)
                ->where('analytics.filters.tag', static fn (Collection $slugs): bool => $slugs->sort()->values()->all() === ['campana', 'torneo'])
                ->has('analytics.filters', 1),
        );
    }

    public function test_each_core_page_declares_its_own_filters(): void
    {
        $this->enableAnalytics();
        TagModel::factory()->forArticles()->create(['name' => 'Noticias', 'slug' => 'noticias']);
        TagModel::factory()->forGalleries()->create(['name' => 'Torneos', 'slug' => 'torneos']);

        $this->get('/articulos')->assertInertia(fn (Assert $page) => $page->where('analytics.filters', ['tag' => ['noticias']]));
        $this->get('/galeria')->assertInertia(fn (Assert $page) => $page->where('analytics.filters', ['tag' => ['torneos']]));
        $this->get('/calendario')->assertInertia(fn (Assert $page) => $page->where('analytics.filters', ['only_mine' => ['on']]));
    }

    public function test_a_page_without_declared_filters_carries_none(): void
    {
        $this->enableAnalytics();

        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('analytics')->missing('analytics.filters'));
    }

    public function test_an_inertia_visit_carries_them_too(): void
    {
        $this->enableAnalytics();
        TagModel::factory()->forEvents()->create(['name' => 'Torneo', 'slug' => 'torneo']);

        $response = $this->get('/eventos', ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']);

        $this->assertSame(['tag' => ['torneo']], $response->json('props.analytics.filters'));
    }

    public function test_nothing_is_added_when_the_page_is_not_measured(): void
    {
        $this->enableAnalytics();
        TagModel::factory()->forEvents()->create(['name' => 'Torneo', 'slug' => 'torneo']);

        $this->get('/eventos', ['DNT' => '1'])->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_nothing_is_added_while_analytics_is_off(): void
    {
        $this->installAnalytics();
        $this->switchAnalytics(false);

        $this->get('/eventos')->assertInertia(fn (Assert $page) => $page->where('analytics', null));
    }

    public function test_a_filter_whose_data_cannot_be_read_is_left_out(): void
    {
        $this->enableAnalytics();
        app(UsageFilterRegistryInterface::class)->registerMany([
            UsageFilterDTO::fromData('year', 'Calendar/Index', static fn (): array => throw new \RuntimeException('down')),
        ], 'example');

        $this->get('/calendario')->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('analytics.filters', ['only_mine' => ['on']]),
        );
    }
}
