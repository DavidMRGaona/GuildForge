<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Application\Footer\Services\FooterLayoutServiceInterface;
use App\Application\Navigation\Services\MenuServiceInterface;
use App\Domain\Footer\ValueObjects\FooterBlock;
use App\Domain\Footer\ValueObjects\FooterColumn;
use App\Domain\Footer\ValueObjects\FooterLayout;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Repositories\MenuItemRepositoryInterface;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use Database\Seeders\MenuItemSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * The fixed footer puts links of its own only on a site that keeps none for it: never instead of links the
 * administration has turned off or that cannot be drawn now (core#1397).
 */
final class DefaultFooterLinksTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_site_that_keeps_no_footer_link_has_no_menu_of_its_own(): void
    {
        MenuItemModel::factory()->create(['location' => MenuLocation::Header, 'url' => '/eventos']);

        $this->assertFooter(links: 0, ownMenu: false);
    }

    public function test_a_new_site_keeps_its_links_though_none_can_be_drawn_yet(): void
    {
        $this->seed(MenuItemSeeder::class);

        $this->assertFooter(links: 0, ownMenu: true);
    }

    public function test_a_link_turned_off_is_still_a_menu(): void
    {
        MenuItemModel::factory()->create(['location' => MenuLocation::Footer, 'url' => '/eventos', 'is_active' => false]);

        $this->assertFooter(links: 0, ownMenu: true);
    }

    public function test_a_link_that_is_drawn_is_a_menu(): void
    {
        MenuItemModel::factory()->create(['location' => MenuLocation::Footer, 'url' => '/eventos']);

        $this->assertFooter(links: 1, ownMenu: true);
    }

    public function test_the_configurable_footer_never_asks_for_them(): void
    {
        app(FooterLayoutServiceInterface::class)->save(FooterLayout::of([
            new FooterColumn([new FooterBlock('core.text', null, ['content' => '<p>Hola</p>'])]),
        ]));

        $this->assertFooter(links: 0, ownMenu: true);
    }

    public function test_a_menu_that_cannot_be_read_is_not_taken_for_none(): void
    {
        $menus = Mockery::mock(MenuServiceInterface::class);
        $menus->allows('getHeaderMenu')->andThrow(new RuntimeException('down'));
        $this->app->instance(MenuServiceInterface::class, $menus);

        $this->assertFooter(links: 0, ownMenu: true);
    }

    /**
     * Only that question fails: the header, read already, is not lost with it
     */
    public function test_not_knowing_whether_there_are_footer_links_costs_neither_the_header_nor_adds_links(): void
    {
        MenuItemModel::factory()->create(['location' => MenuLocation::Header, 'label' => 'Eventos', 'url' => '/eventos']);
        $stored = app(MenuItemRepositoryInterface::class);
        $menus = Mockery::mock(MenuItemRepositoryInterface::class);
        $menus->allows('findActiveByLocationWithChildren')->andReturnUsing($stored->findActiveByLocationWithChildren(...));
        $menus->allows('findByLocation')->andThrow(new RuntimeException('down'));
        $this->app->instance(MenuItemRepositoryInterface::class, $menus);

        $this->assertFooter(links: 0, ownMenu: true);
        $this->get('/')->assertInertia(fn (Assert $page): Assert => $page
            ->has('navigation.header', 1)
            ->where('navigation.header.0.label', 'Eventos'));
    }

    private function assertFooter(int $links, bool $ownMenu): void
    {
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->has('navigation.footer', $links)
            ->where('navigation.hasOwnFooterMenu', $ownMenu));
    }
}
